<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Enums\DeploymentStrategy;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\Environments\ValueObjects\PublicHost;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Local-only fixtures for clicking through the UI end to end.
 *
 * Creates one verified owner, one organization, one (fake) GitHub installation
 * and repository, one application, and three environments. It never calls
 * GitHub: the installation exists so the repository and application pages have
 * something to render, and "Sync repositories" is expected to answer with
 * `INTEGRATION_NOT_CONFIGURED` until real App credentials are mounted.
 *
 * Idempotent, so it can be re-run at any time. Never run it against data you
 * care about: the credentials below are public.
 */
final class DemoSeeder extends Seeder
{
    public const EMAIL = 'demo@deployflow.test';

    public const PASSWORD = 'DemoPassword123!';

    public const ORGANIZATION_SLUG = 'acme';

    public const APPLICATION_SLUG = 'acme-api';

    public function run(): void
    {
        $user = $this->demoUser();
        $organization = $this->organization($user);

        $application = app(TenantContext::class)->run(
            (string) $organization->getKey(),
            fn (): Application => $this->tenantFixtures($organization, $user),
        );

        $this->report($organization, $application);
    }

    private function demoUser(): User
    {
        $user = User::query()->where('email', self::EMAIL)->first();

        if (! $user instanceof User) {
            $user = new User([
                'name' => 'Demo User',
                'email' => self::EMAIL,
                'password' => self::PASSWORD,
            ]);
            $user->save();
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    private function organization(User $user): Organization
    {
        $organization = Organization::query()->where('slug', self::ORGANIZATION_SLUG)->first();

        if ($organization instanceof Organization) {
            return $organization;
        }

        return Organization::create([
            'name' => 'Acme',
            'slug' => self::ORGANIZATION_SLUG,
            'owner_id' => (string) $user->getKey(),
            'settings' => [],
        ]);
    }

    private function tenantFixtures(Organization $organization, User $user): Application
    {
        $this->addOwner($organization, $user);

        $repository = $this->repository($organization);
        $application = $this->application($organization, $repository, $user);

        $this->environments($organization, $application);

        return $application;
    }

    private function addOwner(Organization $organization, User $user): void
    {
        if ($organization->members()->where('user_id', $user->getKey())->exists()) {
            return;
        }

        $organization->members()->create([
            'user_id' => $user->getKey(),
            'role' => 'owner',
        ]);
    }

    private function repository(Organization $organization): Repository
    {
        $installation = GitHubInstallation::query()->firstOrCreate(
            ['installation_id' => 424242],
            [
                'organization_id' => $organization->getKey(),
                'account_login' => 'acme-demo',
                'account_type' => 'Organization',
                'status' => 'active',
            ],
        );

        return Repository::query()->firstOrCreate(
            ['github_installation_id' => $installation->getKey(), 'external_id' => 9001],
            [
                'organization_id' => $organization->getKey(),
                'full_name' => 'acme/api',
                'default_branch' => 'main',
                'is_private' => true,
                'is_archived' => false,
            ],
        );
    }

    private function application(Organization $organization, Repository $repository, User $user): Application
    {
        return Application::query()->firstOrCreate(
            ['organization_id' => $organization->getKey(), 'slug' => self::APPLICATION_SLUG],
            [
                'repository_id' => $repository->getKey(),
                'name' => 'Acme API',
                'description' => 'Demo application for local testing.',
                'framework' => 'Laravel',
                'build_configuration' => [
                    'dockerfile_path' => 'Dockerfile',
                    'context' => '.',
                    'container_port' => 8080,
                ],
                'health_check_path' => '/health',
                'health_check_port' => 8080,
                'created_by' => $user->getKey(),
            ],
        );
    }

    private function environments(Organization $organization, Application $application): void
    {
        foreach ($this->environmentDefinitions() as $name => $definition) {
            Environment::query()->firstOrCreate(
                ['application_id' => $application->getKey(), 'name' => $name],
                [
                    'organization_id' => $organization->getKey(),
                    'branch' => $definition['branch'],
                    'is_auto_deploy' => $definition['auto_deploy'],
                    'status' => $definition['status'],
                    'deployment_strategy' => DeploymentStrategy::BlueGreen,
                    'public_host' => PublicHost::suggest($application, $name),
                ],
            );
        }
    }

    /**
     * @return array<string, array{branch: string, auto_deploy: bool, status: EnvironmentStatus}>
     */
    private function environmentDefinitions(): array
    {
        return [
            'staging' => ['branch' => 'main', 'auto_deploy' => true, 'status' => EnvironmentStatus::Active],
            'production' => ['branch' => 'main', 'auto_deploy' => false, 'status' => EnvironmentStatus::Active],
            'preview' => ['branch' => 'develop', 'auto_deploy' => false, 'status' => EnvironmentStatus::Disabled],
        ];
    }

    private function report(Organization $organization, Application $application): void
    {
        if ($this->command === null) {
            return;
        }

        $this->command->getOutput()->writeln([
            '',
            'Demo data ready (local only):',
            '  Email:    '.self::EMAIL,
            '  Password: '.self::PASSWORD,
            '  Org:      /organizations/'.$organization->slug,
            '  App:      /applications/'.$application->getKey(),
            '  Envs:     staging (active), production (active), preview (disabled)',
        ]);
    }
}
