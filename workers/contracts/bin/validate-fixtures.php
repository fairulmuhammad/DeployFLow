<?php

declare(strict_types=1);

/*
 * Worker-side contract stub (DF-015).
 *
 * Validates every manifest fixture against its schema using the same
 * workers/contracts/fixtures/manifest.json the control-plane harness
 * (tests/Unit/Workers/WorkerContractTest.php) consumes, so both sides gate
 * on identical expectations in CI. Real workers (DF-016+) validate payloads
 * in their own runtime; this stub proves the schemas are consumable outside
 * Laravel with nothing but the Composer autoloader.
 *
 * Usage: php workers/contracts/bin/validate-fixtures.php
 * Exit code: 0 when every case matches its expectation, 1 otherwise.
 */

require dirname(__DIR__, 3).'/vendor/autoload.php';

use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;

$root = dirname(__DIR__, 3);
$contracts = $root.'/workers/contracts';

$resolver = new SchemaResolver;
$resolver->registerProtocolDir('https', 'deployflow.internal', $root.'/workers');
$validator = new Validator(new SchemaLoader(new SchemaParser, $resolver));

$manifestRaw = file_get_contents($contracts.'/fixtures/manifest.json');

if ($manifestRaw === false) {
    fwrite(STDERR, "Cannot read fixtures/manifest.json\n");
    exit(1);
}

$manifest = json_decode($manifestRaw, true);

if (! is_array($manifest) || ! isset($manifest['cases']) || ! is_array($manifest['cases'])) {
    fwrite(STDERR, "Malformed fixtures/manifest.json\n");
    exit(1);
}

$failures = 0;
$total = 0;

foreach ($manifest['cases'] as $case) {
    $total++;

    if (! is_array($case) || ! isset($case['fixture'], $case['schema'], $case['valid'])
        || ! is_string($case['fixture']) || ! is_string($case['schema']) || ! is_bool($case['valid'])
        || (isset($case['stage']) && ! is_string($case['stage']))) {
        fwrite(STDERR, "MISMATCH manifest case {$total} is malformed\n");
        $failures++;

        continue;
    }

    $stage = $case['stage'] ?? null;
    $expectedPass = $case['valid'] || $stage === 'error_codes';

    $fixtureRaw = file_get_contents($contracts.'/fixtures/'.$case['fixture']);
    $schemaRaw = file_get_contents($contracts.'/'.$case['schema']);

    if ($fixtureRaw === false || $schemaRaw === false) {
        fwrite(STDERR, "MISMATCH {$case['fixture']} (unreadable fixture or schema)\n");
        $failures++;

        continue;
    }

    $fixtureData = json_decode($fixtureRaw, false);
    $fixtureError = json_last_error();
    $schemaData = json_decode($schemaRaw, false);
    $schemaError = json_last_error();

    if ($fixtureError !== JSON_ERROR_NONE || $schemaError !== JSON_ERROR_NONE) {
        fwrite(STDERR, "MISMATCH {$case['fixture']} (malformed JSON)\n");
        $failures++;

        continue;
    }

    $result = $validator->validate($fixtureData, $schemaData);

    if ($result->isValid() === $expectedPass) {
        echo "ok {$case['fixture']}\n";
    } else {
        fwrite(STDERR, "MISMATCH {$case['fixture']} against {$case['schema']}: expected ".($expectedPass ? 'valid' : 'invalid')."\n");
        $failures++;
    }
}

if ($total === 0) {
    fwrite(STDERR, "MISMATCH manifest contains no cases\n");
    $failures++;
}

echo "contract fixtures: {$total} cases, {$failures} mismatches\n";

exit($failures === 0 ? 0 : 1);
