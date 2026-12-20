<?php

declare(strict_types=1);

use App\Domain\Workers\Enums\WorkerFailureCode;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;
use Tests\TestCase;

uses(TestCase::class);

/**
 * DF-015 contract harness: validates workers/contracts/*.schema.json against
 * the manifest fixtures, cross-checks failure codes against
 * docs/ERROR-CODES.md, and pins step vocabulary/order (TESTING.md §8).
 *
 * Cross-file $refs use the https://deployflow.internal/contracts/ URIs from
 * each schema's $id; registerProtocolDir maps them to the local workers/
 * directory so validation works fully offline.
 */
function contractResolver(): SchemaResolver
{
    $resolver = new SchemaResolver;
    $resolver->registerProtocolDir('https', 'deployflow.internal', base_path('workers'));

    return $resolver;
}

function contractValidator(): Validator
{
    return new Validator(new SchemaLoader(new SchemaParser, contractResolver()));
}

function decodeContractJson(string $path): mixed
{
    $raw = file_get_contents($path);

    if ($raw === false) {
        throw new UnexpectedValueException("Contract file not readable: {$path}");
    }

    $decoded = json_decode($raw, false);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new UnexpectedValueException("Invalid JSON in {$path}: ".json_last_error_msg());
    }

    return $decoded;
}

function contractSchemaObject(string $file): stdClass
{
    $decoded = decodeContractJson(base_path('workers/contracts/'.$file));

    if (! $decoded instanceof stdClass) {
        throw new UnexpectedValueException("Schema {$file} is not a JSON object.");
    }

    return $decoded;
}

/**
 * @return array<string, mixed>
 */
function decodeContractJsonArray(string $path): array
{
    $raw = file_get_contents($path);

    if ($raw === false) {
        throw new UnexpectedValueException("Contract file not readable: {$path}");
    }

    $decoded = json_decode($raw, true);

    if (! is_array($decoded)) {
        throw new UnexpectedValueException("Expected a JSON array/object in {$path}.");
    }

    /** @var array<string, mixed> $decoded */
    return $decoded;
}

/**
 * @param  array<string, mixed>  $data
 */
function contractFixtureArray(string $fixture): array
{
    return decodeContractJsonArray(base_path('workers/contracts/fixtures/'.$fixture));
}

/**
 * @param  array<string, mixed>  $data
 */
function contractGet(array $data, string ...$keys): mixed
{
    $current = $data;

    foreach ($keys as $key) {
        if (! is_array($current) || ! array_key_exists($key, $current)) {
            throw new UnexpectedValueException('Missing key path: '.implode('.', $keys));
        }

        $current = $current[$key];
    }

    return $current;
}

/**
 * Manifest cases as a Pest dataset: [fixture, schema, valid, stage|null].
 *
 * @return array<string, array{0: string, 1: string, 2: bool, 3: string|null}>
 */
function workerContractCases(): array
{
    // Dataset callables run at discovery time, before the app boots, so this
    // path must not use base_path().
    $manifest = decodeContractJsonArray(dirname(__DIR__, 3).'/workers/contracts/fixtures/manifest.json');
    $cases = $manifest['cases'] ?? null;

    if (! is_array($cases)) {
        throw new UnexpectedValueException('Fixture manifest has no cases array.');
    }

    $dataset = [];

    foreach ($cases as $index => $case) {
        if (! is_array($case)) {
            throw new UnexpectedValueException("Manifest case {$index} is not an object.");
        }

        $fixture = $case['fixture'] ?? null;
        $schema = $case['schema'] ?? null;
        $valid = $case['valid'] ?? null;
        $stage = $case['stage'] ?? null;

        if (! is_string($fixture) || ! is_string($schema) || ! is_bool($valid) || ($stage !== null && ! is_string($stage))) {
            throw new UnexpectedValueException("Manifest case {$index} is malformed.");
        }

        $dataset["{$fixture} vs {$schema}"] = [$fixture, $schema, $valid, $stage];
    }

    return $dataset;
}

it('ships well-formed draft 2020-12 schemas', function (string $file): void {
    $schema = contractSchemaObject($file);
    $properties = get_object_vars($schema);

    expect($properties['$schema'] ?? null)->toBe('https://json-schema.org/draft/2020-12/schema')
        ->and($properties['$id'] ?? null)->toBe('https://deployflow.internal/contracts/'.$file)
        ->and($properties['title'] ?? null)->toBeString()->not->toBeEmpty();

    // Loading through the parser rejects malformed keyword values.
    (new SchemaLoader(new SchemaParser, contractResolver()))->loadObjectSchema($schema);
})->with([
    'common.schema.json',
    'registration-request.schema.json',
    'registration-response.schema.json',
    'claim-request.schema.json',
    'claim-response.schema.json',
    'build-job.schema.json',
    'deploy-job.schema.json',
    'rollback-job.schema.json',
    'build-complete.schema.json',
    'deploy-complete.schema.json',
    'step-report.schema.json',
    'log-chunk.schema.json',
    'heartbeat-request.schema.json',
    'heartbeat-response.schema.json',
    'fail.schema.json',
    'config-response.schema.json',
    'worker-heartbeat-request.schema.json',
    'worker-heartbeat-response.schema.json',
]);

it('validates manifest fixtures against their schemas', function (string $fixture, string $schemaFile, bool $valid, ?string $stage): void {
    $data = decodeContractJson(base_path('workers/contracts/fixtures/'.$fixture));
    $result = contractValidator()->validate($data, contractSchemaObject($schemaFile));

    // error_codes cases pass shape validation but must fail the code check.
    $expectedPass = $valid || $stage === 'error_codes';

    expect($result->isValid())->toBe($expectedPass);

    if ($stage === 'error_codes' && $data instanceof stdClass) {
        $code = $data->code ?? null;

        expect($code)->toBeString()
            ->and(WorkerFailureCode::tryFrom((string) $code))->toBeNull();
    }

    if ($valid && $data instanceof stdClass && isset($data->code, $data->step) && is_string($data->code) && is_string($data->step)) {
        $failureCode = WorkerFailureCode::tryFrom($data->code);

        expect($failureCode)->not->toBeNull()
            ->and($failureCode?->isAllowedForStep($data->step))->toBeTrue();
    }
})->with(static fn (): array => workerContractCases());

it('keeps failure codes in sync with ERROR-CODES.md', function (): void {
    /** @var string $doc */
    $doc = file_get_contents(base_path('docs/ERROR-CODES.md'));

    // §2 Source table: | `CODE` | stage | retryable | ...
    preg_match_all('/^\|\s*`([A-Z][A-Z0-9_]*)`\s*\|\s*([a-z_]+)\s*\|\s*([^|]+)\|/m', $doc, $sourceMatches, PREG_SET_ORDER);

    /** @var array<string, string> $stageByCode */
    $stageByCode = [];

    /** @var array<string, bool|null> $retryableByCode */
    $retryableByCode = [];

    foreach ($sourceMatches as $match) {
        $stageByCode[$match[1]] = $match[2];

        $rawRetryable = trim($match[3]);
        $retryableByCode[$match[1]] = str_starts_with($rawRetryable, 'yes')
            ? true
            : ($rawRetryable === 'no' ? false : null);
    }

    // No duplicate Source rows may collapse silently into the map above.
    expect(count($sourceMatches))->toBe(count($stageByCode));

    $enumCodes = array_map(static fn (WorkerFailureCode $code): string => $code->value, WorkerFailureCode::cases());
    $docCodes = array_keys($stageByCode);
    sort($enumCodes);
    sort($docCodes);

    expect($enumCodes)->toBe($docCodes);

    foreach (WorkerFailureCode::cases() as $code) {
        expect($code->stage())->toBe($stageByCode[$code->value])
            ->and($code->isRetryable())->toBe($retryableByCode[$code->value]);
    }

    // §2 Step mapping table: | `step` | `CODE`, ... | must equal the mapping
    // derived from the enum — omissions and duplicates fail here.
    preg_match_all('/^\|\s*`([a-z_]+)`\s*\|\s*([^\|]+)\|/m', $doc, $mappingMatches, PREG_SET_ORDER);

    /** @var array<string, array<int, string>> $parsedMapping */
    $parsedMapping = [];

    foreach ($mappingMatches as $match) {
        preg_match_all('/`([A-Z][A-Z0-9_]*)`/', $match[2], $codeMatches);
        $codes = $codeMatches[1];
        sort($codes);
        $parsedMapping[$match[1]] = $codes;
    }

    /** @var array<string, array<int, string>> $expectedMapping */
    $expectedMapping = [];

    foreach (WorkerFailureCode::cases() as $code) {
        $expectedMapping[$code->stage()][] = $code->value;
    }

    foreach ($expectedMapping as $step => $codes) {
        sort($codes);
        $expectedMapping[$step] = $codes;
    }

    ksort($parsedMapping);
    ksort($expectedMapping);

    expect($parsedMapping)->toBe($expectedMapping);

    /** @var array<string, mixed> $common */
    $common = decodeContractJsonArray(base_path('workers/contracts/common.schema.json'));
    $stepNames = contractGet($common, '$defs', 'stepName', 'enum');

    expect($stepNames)->toBeArray();

    foreach (array_keys($parsedMapping) as $step) {
        if ($step !== 'rollback' && $step !== 'any') {
            expect($stepNames)->toContain($step);
        }
    }
});

it('covers every schema and fixture file on disk', function (): void {
    // Keep this list in sync with the well-formedness dataset above.
    $expectedSchemas = [
        'build-complete.schema.json',
        'build-job.schema.json',
        'claim-request.schema.json',
        'claim-response.schema.json',
        'common.schema.json',
        'config-response.schema.json',
        'deploy-complete.schema.json',
        'deploy-job.schema.json',
        'fail.schema.json',
        'heartbeat-request.schema.json',
        'heartbeat-response.schema.json',
        'log-chunk.schema.json',
        'registration-request.schema.json',
        'registration-response.schema.json',
        'rollback-job.schema.json',
        'step-report.schema.json',
        'worker-heartbeat-request.schema.json',
        'worker-heartbeat-response.schema.json',
    ];

    $onDisk = array_map('basename', glob(base_path('workers/contracts/*.schema.json')) ?: []);
    sort($onDisk);

    expect($onDisk)->toBe($expectedSchemas);

    $manifest = decodeContractJsonArray(base_path('workers/contracts/fixtures/manifest.json'));
    $cases = $manifest['cases'] ?? null;

    expect($cases)->toBeArray()->not->toBeEmpty();

    $pairs = [];

    foreach (is_array($cases) ? $cases : [] as $case) {
        expect($case)->toBeArray();

        $fixture = is_array($case) ? ($case['fixture'] ?? null) : null;
        $schema = is_array($case) ? ($case['schema'] ?? null) : null;

        expect($fixture)->toBeString()
            ->and($schema)->toBeString()
            ->and(is_string($fixture) && file_exists(base_path('workers/contracts/fixtures/'.$fixture)))->toBeTrue()
            ->and(is_string($schema) && file_exists(base_path('workers/contracts/'.$schema)))->toBeTrue();

        $pairs[] = "{$fixture}|{$schema}";
    }

    expect(count($pairs))->toBe(count(array_unique($pairs)));
});

it('pins the worker step vocabulary and per-job step order', function (): void {
    /** @var array<string, mixed> $common */
    $common = decodeContractJsonArray(base_path('workers/contracts/common.schema.json'));
    $stepNames = contractGet($common, '$defs', 'stepName', 'enum');

    expect($stepNames)->toBe(['clone', 'build', 'push', 'pull', 'deploy', 'health_check', 'activate']);

    $sequences = [
        'build' => ['clone', 'build', 'push'],
        'deploy' => ['pull', 'deploy', 'health_check', 'activate'],
        'rollback' => ['pull', 'deploy', 'health_check', 'activate'],
    ];

    foreach ($sequences as $jobType => $sequence) {
        $lastIndex = -1;

        foreach ($sequence as $step) {
            $index = array_search($step, $stepNames, true);

            expect($index)->toBeInt()->toBeGreaterThan($lastIndex);

            $lastIndex = $index;
        }
    }

    /** @var array<string, mixed> $buildComplete */
    $buildComplete = decodeContractJsonArray(base_path('workers/contracts/build-complete.schema.json'));
    $completeSteps = contractGet($buildComplete, 'properties', 'steps', 'items', 'properties', 'name', 'enum');

    expect($completeSteps)->toBe($sequences['build']);
});

it('keeps image uri and digest in agreement beyond shape', function (): void {
    foreach (['valid/claim-deploy.json', 'valid/claim-rollback.json'] as $fixture) {
        $data = contractFixtureArray($fixture);
        $uri = contractGet($data, 'data', 'image', 'uri');
        $digest = contractGet($data, 'data', 'image', 'digest');

        expect($uri)->toBeString()->and($digest)->toBeString();

        $at = strrpos((string) $uri, '@');

        expect($at)->toBeInt()
            ->and(substr((string) $uri, $at + 1))->toBe($digest);
    }

    $complete = contractFixtureArray('valid/build-complete.json');
    $uri = contractGet($complete, 'image_uri');
    $at = is_string($uri) ? strrpos($uri, '@') : false;

    expect($at)->toBeInt()
        ->and(is_string($uri) ? substr($uri, $at + 1) : null)->toBe(contractGet($complete, 'image_digest'));
});

it('keeps runtime secrets out of job payloads', function (): void {
    $containsKey = static function (mixed $value, string $needle) use (&$containsKey): bool {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if ($key === $needle || $containsKey($item, $needle)) {
                return true;
            }
        }

        return false;
    };

    $buildData = contractGet(contractFixtureArray('valid/claim-build.json'), 'data');

    expect($containsKey($buildData, 'env'))->toBeFalse()
        ->and($containsKey($buildData, 'env_keys'))->toBeFalse()
        ->and($containsKey($buildData, 'value'))->toBeFalse();

    $deploy = contractFixtureArray('valid/claim-deploy.json');
    $deployData = contractGet($deploy, 'data');

    expect($containsKey($deployData, 'env'))->toBeFalse();

    $envKeys = contractGet($deploy, 'data', 'runtime', 'env_keys');

    expect($envKeys)->toBeArray()->not->toBeEmpty();

    $config = contractFixtureArray('valid/config-response.json');
    $configEnv = contractGet($config, 'data', 'env');

    expect($configEnv)->toBeArray();

    foreach (array_keys(is_array($configEnv) ? $configEnv : []) as $key) {
        expect($envKeys)->toContain($key);
    }
});

it('enforces the log chunk content boundary', function (): void {
    $schema = contractSchemaObject('log-chunk.schema.json');
    $validator = contractValidator();

    $atMax = decodeContractJson(base_path('workers/contracts/fixtures/valid/log-chunk.json'));
    $overMax = decodeContractJson(base_path('workers/contracts/fixtures/valid/log-chunk.json'));

    expect($atMax)->toBeInstanceOf(stdClass::class)->and($overMax)->toBeInstanceOf(stdClass::class);

    if ($atMax instanceof stdClass && $overMax instanceof stdClass) {
        $atMax->content = str_repeat('x', 65536);
        $overMax->content = str_repeat('x', 65537);
    }

    expect($validator->validate($atMax, $schema)->isValid())->toBeTrue()
        ->and($validator->validate($overMax, $schema)->isValid())->toBeFalse();
});
