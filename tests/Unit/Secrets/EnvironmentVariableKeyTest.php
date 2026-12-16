<?php

declare(strict_types=1);

use App\Domain\Secrets\ValueObjects\EnvironmentVariableKey;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

it('accepts uppercase shell identifiers', function (string $key): void {
    expect(EnvironmentVariableKey::validate($key))->toBe($key);
})->with([
    'simple' => ['APP_ENV'],
    'leading underscore' => ['_PRIVATE_VALUE'],
    'digits after first character' => ['DATABASE_URL_2'],
    'single letter' => ['A'],
    'maximum length' => [str_repeat('A', 255)],
]);

it('rejects invalid keys without echoing the key', function (string $key): void {
    try {
        EnvironmentVariableKey::validate($key);
        $this->fail('Expected a validation exception.');
    } catch (ValidationException $exception) {
        $messages = $exception->errors()['key'][0] ?? '';

        expect($messages)->not->toBe('');

        if ($key !== '') {
            expect($messages)->not->toContain($key);
        }
    }
})->with([
    'empty' => [''],
    'lowercase' => ['app_env'],
    'mixed case' => ['App_Env'],
    'starts with digit' => ['1APP_ENV'],
    'contains dash' => ['APP-ENV'],
    'contains dot' => ['APP.ENV'],
    'contains space' => ['APP ENV'],
    'trailing newline' => ["APP_ENV\n"],
    'too long' => [str_repeat('A', 256)],
]);

it('rejects reserved runtime keys and linker prefixes', function (string $key): void {
    expect(fn () => EnvironmentVariableKey::validate($key))
        ->toThrow(ValidationException::class);
})->with([
    'path' => ['PATH'],
    'port' => ['PORT'],
    'home' => ['HOME'],
    'hostname' => ['HOSTNAME'],
    'ld preload' => ['LD_PRELOAD'],
    'ld library path' => ['LD_LIBRARY_PATH'],
    'dyld insert libraries' => ['DYLD_INSERT_LIBRARIES'],
    'dyld library path' => ['DYLD_LIBRARY_PATH'],
]);

it('recognizes reserved keys', function (): void {
    expect(EnvironmentVariableKey::isReserved('PATH'))->toBeTrue()
        ->and(EnvironmentVariableKey::isReserved('LD_PRELOAD'))->toBeTrue()
        ->and(EnvironmentVariableKey::isReserved('DYLD_FALLBACK_LIBRARY_PATH'))->toBeTrue()
        ->and(EnvironmentVariableKey::isReserved('APP_ENV'))->toBeFalse()
        ->and(EnvironmentVariableKey::isReserved('LDFLAGS'))->toBeFalse();
});
