<?php

declare(strict_types=1);

use App\Domain\Secrets\Models\EnvironmentVariable;
use Tests\TestCase;

uses(TestCase::class);

it('decrypts a stored value for server-side consumers', function (): void {
    $variable = new EnvironmentVariable;
    $variable->encrypted_value = 'plain-secret';

    expect($variable->plainValue())->toBe('plain-secret');
});

it('fails closed when the value was not selected', function (): void {
    $variable = new EnvironmentVariable;
    $variable->setRawAttributes(['key' => 'APP_ENV', 'is_secret' => true]);

    // A projection without encrypted_value must not yield an empty secret.
    expect(fn (): string => $variable->plainValue())->toThrow(LogicException::class);
});
