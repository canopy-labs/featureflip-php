<?php

declare(strict_types=1);

/**
 * In-process flag-evaluation microbenchmark (not part of the phpunit suite or CI).
 *
 * Measures ONLY Evaluator::evaluate() for one flag against one context: no
 * network, no store lookup, no event queue. The five `bench-*` flag vectors
 * from tests/golden/vectors.json are parsed the same way GoldenVectorTest does,
 * checked against `expected`, warmed up, then timed one call at a time with
 * hrtime(true). One compact JSON line per scenario goes to stdout.
 *
 * Run (from packages/php-sdk, after `composer install`):
 *   php benchmarks/evaluation.php
 * Overrides: FEATUREFLIP_BENCH_WARMUP (default 100000), FEATUREFLIP_BENCH_ITERATIONS (default 200000).
 * Runs under the default CLI config (OPcache and JIT off).
 */

require __DIR__ . '/../vendor/autoload.php';

use Featureflip\Evaluation\Evaluator;
use Featureflip\Model\Flag;
use Featureflip\Model\Segment;

$envInt = static function (string $name, int $default): int {
    $v = getenv($name);
    return ($v !== false && $v !== '' && (int) $v > 0) ? (int) $v : $default;
};
$warmup = $envInt('FEATUREFLIP_BENCH_WARMUP', 100000);
$iterations = $envInt('FEATUREFLIP_BENCH_ITERATIONS', 200000);

$reasonMap = [
    'FLAG_DISABLED' => 'FlagDisabled',
    'RULE_MATCH' => 'RuleMatch',
    'FALLTHROUGH' => 'Fallthrough',
    'PREREQUISITE_FAILED' => 'PrerequisiteFailed',
    'FLAG_NOT_FOUND' => 'FlagNotFound',
    'ERROR' => 'Error',
];

$path = __DIR__ . '/../tests/golden/vectors.json';
$json = file_get_contents($path);
if ($json === false) {
    fwrite(STDERR, "Unable to read {$path}\n");
    exit(1);
}
/** @var array<string, mixed> $vectors */
$vectors = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

$opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
$jit = (is_array($opcache) && !empty($opcache['jit']['on'])) ? 'JIT on' : 'JIT off';
$runtime = sprintf(
    'PHP %s (OPcache %s, %s)',
    PHP_VERSION,
    (is_array($opcache) && !empty($opcache['opcache_enabled'])) ? 'on' : 'off',
    $jit,
);
$runtime = str_replace('OPcache off, JIT off', 'OPcache JIT off', $runtime);

$ev = new Evaluator();
$found = 0;

foreach ($vectors['flagVectors'] as $v) {
    if (!str_starts_with((string) $v['id'], 'bench-')) {
        continue;
    }
    $found++;

    $allFlags = [];
    foreach ($v['flags'] as $f) {
        $allFlags[$f['key']] = Flag::fromArray($f);
    }
    $segments = [];
    foreach ($v['segments'] ?? [] as $s) {
        $seg = Segment::fromArray($s);
        $segments[$seg->key] = $seg;
    }
    if (array_key_exists('wireContext', $v)) {
        $ctx = $v['wireContext'];
    } else {
        $ctx = array_merge(
            ['userId' => $v['context']['userId'] ?? null],
            $v['context']['attributes'] ?? [],
        );
    }
    $flag = $allFlags[$v['flagKey']];

    // Correctness gate.
    $detail = $ev->evaluate($flag, $ctx, $segments, $allFlags);
    $exp = $v['expected'];
    $kind = $reasonMap[$detail->reason] ?? $detail->reason;
    $ok = $detail->variationKey === $exp['variation'] && $kind === $exp['reason']['kind'];
    if ($ok && isset($exp['reason']['ruleId'])) {
        $ok = $detail->ruleId === $exp['reason']['ruleId'];
    }
    if (!$ok) {
        fwrite(STDERR, sprintf(
            "MISMATCH %s: expected variation=%s reason=%s, got variation=%s reason=%s ruleId=%s\n",
            $v['id'],
            (string) $exp['variation'],
            json_encode($exp['reason']),
            (string) $detail->variationKey,
            $kind,
            (string) $detail->ruleId,
        ));
        exit(1);
    }

    $sink = 0;
    for ($i = 0; $i < $warmup; $i++) {
        $d = $ev->evaluate($flag, $ctx, $segments, $allFlags);
        $sink ^= strlen((string) $d->variationKey);
    }

    $durations = array_fill(0, $iterations, 0);
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $d = $ev->evaluate($flag, $ctx, $segments, $allFlags);
        $durations[$i] = hrtime(true) - $t0;
        $sink ^= strlen((string) $d->variationKey);
    }

    sort($durations);
    $n = $iterations;
    echo json_encode([
        'featureflipBench' => 1,
        'sdk' => 'php',
        'scenario' => $v['id'],
        'warmup' => $warmup,
        'iterations' => $n,
        'p50Ns' => $durations[(int) ceil(0.50 * $n) - 1],
        'p99Ns' => $durations[(int) ceil(0.99 * $n) - 1],
        'meanNs' => (int) round(array_sum($durations) / $n),
        'runtime' => $runtime,
    ], JSON_THROW_ON_ERROR), "\n";
    fwrite(STDERR, "sink={$sink}\n");
}

if ($found !== 5) {
    fwrite(STDERR, "expected 5 bench- vectors, found {$found}\n");
    exit(1);
}
