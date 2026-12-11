<?php

declare(strict_types=1);

use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\Environments\ValueObjects\PublicHost;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\MemberRole;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('seeds a local demo tenant that can be re-seeded safely', function (): void {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $user = User::query()->where('email', DemoSeeder::EMAIL)->sole();
    $organization = Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->sole();

    app(TenantContext::class)->for((string) $organization->getKey());

    expect(User::query()->count())->toBe(1)
        ->and(Organization::query()->count())->toBe(1)
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check(DemoSeeder::PASSWORD, (string) $user->password))->toBeTrue()
        ->and($organization->members()->where('user_id', $user->getKey())->value('role'))->toBe(MemberRole::Owner);

    $application = Application::query()->where('slug', DemoSeeder::APPLICATION_SLUG)->sole();

    expect(Application::query()->count())->toBe(1)
        ->and(Environment::query()->count())->toBe(3)
        ->and(Environment::query()->where('status', EnvironmentStatus::Disabled->value)->pluck('name')->all())
        ->toBe(['preview'])
        ->and(Environment::query()->where('name', 'staging')->value('is_auto_deploy'))->toBeTrue()
        ->and(Environment::query()->where('name', 'staging')->value('public_host'))
        ->toBe(PublicHost::suggest($application, 'staging'))
        ->and(Environment::query()->where('public_host', null)->count())->toBe(0);
});
