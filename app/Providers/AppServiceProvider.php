<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Applications\Models\Application as ApplicationModel;
use App\Domain\Applications\Policies\ApplicationPolicy;
use App\Domain\Audit\Listeners\RecordLoginAudit;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Policies\AuditLogPolicy;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Policies\DeploymentPolicy;
use App\Domain\Environments\Models\Environment;
use App\Domain\Environments\Policies\EnvironmentPolicy;
use App\Domain\GitHub\Models\Repository;
use App\Domain\GitHub\Policies\RepositoryPolicy;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Policies\UserPolicy;
use App\Domain\Observability\Listeners\LogHorizonLongWait;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Models\OrganizationInvitation;
use App\Domain\Organizations\Models\OrganizationMember;
use App\Domain\Organizations\Policies\OrganizationInvitationPolicy;
use App\Domain\Organizations\Policies\OrganizationMemberPolicy;
use App\Domain\Organizations\Policies\OrganizationPolicy;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Secrets\Policies\EnvironmentVariablePolicy;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Models\Worker;
use App\Http\RouteBinding\ApplicationRouteBinding;
use App\Http\RouteBinding\DeploymentRouteBinding;
use App\Http\RouteBinding\EnvironmentRouteBinding;
use App\Http\RouteBinding\OrganizationRouteBinding;
use App\Http\RouteBinding\TenantRouteBinding;
use App\Infrastructure\Audit\AuditRecorder;
use App\Infrastructure\GitHub\GitHubAppClient;
use App\Infrastructure\GitHub\GitHubAppClientAdapter;
use App\Infrastructure\Health\DatabaseProbe;
use App\Infrastructure\Health\HealthChecker;
use App\Infrastructure\Health\Probe;
use App\Infrastructure\Health\RedisProbe;
use App\Infrastructure\Registry\GhcrRegistry;
use App\Infrastructure\Registry\LocalRegistry;
use App\Infrastructure\Registry\RegistryGateway;
use App\Infrastructure\Storage\LogStore;
use App\Infrastructure\Storage\S3LogStore;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Horizon\Events\LongWaitDetected;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->tag([
            DatabaseProbe::class,
            RedisProbe::class,
        ], 'deployflow.health_probes');

        $this->app->bind(HealthChecker::class, function (Application $app): HealthChecker {
            /** @var iterable<Probe> $probes */
            $probes = $app->tagged('deployflow.health_probes');

            return new HealthChecker($probes);
        });

        $this->app->singleton(AuditRecorder::class);

        // Scoped so the active tenant cannot leak between requests (Octane) or
        // queue jobs. See docs/ARCHITECTURE.md §4.
        $this->app->scoped(TenantContext::class);

        $this->app->bind(GitHubAppClient::class, GitHubAppClientAdapter::class);

        // Registry verification driver (deployflow.registry.driver):
        // 'ghcr' selects GHCR; 'local' and any unknown value fail safe
        // to the local registry so a typo never silently targets GHCR.
        $this->app->bind(RegistryGateway::class, function (Application $app): RegistryGateway {
            $driver = (string) config('deployflow.registry.driver', 'local');

            return $driver === 'ghcr' ? new GhcrRegistry : new LocalRegistry;
        });

        // Deployment log chunks (DF-020): object storage behind the
        // configured disk (LOG_DISK, default s3). Tests instance() a
        // FakeLogStore instead.
        $this->app->bind(LogStore::class, function (Application $app): S3LogStore {
            return new S3LogStore((string) config('deployflow.logs.disk', 's3'));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePasswords();
        $this->configureRateLimiting();
        $this->registerPolicies();
        $this->bindRouteParameters();
        $this->registerObservabilityListeners();
    }

    private function registerObservabilityListeners(): void
    {
        // DF-032: structured warning when Horizon detects a long queue wait.
        Event::listen(LongWaitDetected::class, LogHorizonLongWait::class);

        // DF-033: SECURITY §14 login success/failure audit rows.
        Event::listen(Login::class, [RecordLoginAudit::class, 'handleLogin']);
        Event::listen(Failed::class, [RecordLoginAudit::class, 'handleFailed']);
    }

    private function registerPolicies(): void
    {
        /** @var GateContract $gate */
        $gate = $this->app->make(GateContract::class);

        $gate->policy(ApplicationModel::class, ApplicationPolicy::class);
        $gate->policy(Environment::class, EnvironmentPolicy::class);
        $gate->policy(EnvironmentVariable::class, EnvironmentVariablePolicy::class);
        $gate->policy(Deployment::class, DeploymentPolicy::class);
        $gate->policy(Organization::class, OrganizationPolicy::class);
        $gate->policy(OrganizationInvitation::class, OrganizationInvitationPolicy::class);
        $gate->policy(OrganizationMember::class, OrganizationMemberPolicy::class);
        $gate->policy(Repository::class, RepositoryPolicy::class);
        $gate->policy(User::class, UserPolicy::class);
        $gate->policy(AuditLog::class, AuditLogPolicy::class);
    }

    private function bindRouteParameters(): void
    {
        (new ApplicationRouteBinding)->register();
        (new DeploymentRouteBinding)->register();
        (new EnvironmentRouteBinding)->register();
        (new OrganizationRouteBinding)->register();
        (new TenantRouteBinding)->register();
    }

    /**
     * Minimum 12 characters. The breach check is network-bound, so it runs in
     * production only; local and test runs stay offline and deterministic.
     */
    private function configurePasswords(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12);

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Limits from docs/API.md §6.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('register', fn (Request $request): Limit => Limit::perMinute(6)
            ->by((string) $request->ip()));

        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($this->credentialKey($request)));

        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(3)
            ->by($this->credentialKey($request)));

        RateLimiter::for('verification-send', fn (Request $request): Limit => Limit::perMinute(1)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Log reads: 120/min per user (API.md §6).
        RateLimiter::for('log-reads', fn (Request $request): Limit => Limit::perMinute(120)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Log chunk content (DF-027): separate, larger bucket keyed like
        // log-reads. One log-viewer page fans out to 1 list request + N
        // content requests (~101 total), which would starve the shared
        // 120/min log-reads budget; content therefore gets 600/min.
        RateLimiter::for('log-content', fn (Request $request): Limit => Limit::perMinute(600)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Deployment creation: 10/min per environment; cancel/rollback:
        // 10/min per deployment (API.md §6, DF-026).
        RateLimiter::for('deployment-create', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('environment:'.$this->routeKey($request, 'environment')));
        RateLimiter::for('deployment-cancel', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('deployment:'.$this->routeKey($request, 'deployment')));

        // Worker registration: 5/min/IP (WORKER-CONTRACTS §2).
        RateLimiter::for('worker-register', fn (Request $request): Limit => Limit::perMinute(5)
            ->by((string) $request->ip()));

        // Signed worker API: 600/min per authenticated worker (API.md §6),
        // keyed after worker.auth runs so the header cannot be spoofed.
        RateLimiter::for('worker-api', fn (Request $request): Limit => Limit::perMinute(600)
            ->by($this->workerKey($request)));

        // Metrics scrapes (DF-032 review): generous for Prometheus
        // (15s interval = 4/min) while bounding token-guessing cost.
        RateLimiter::for('metrics', fn (Request $request): Limit => Limit::perMinute(60)
            ->by((string) $request->ip()));

        // Log uploads get a separate, larger budget (DF-020 review F1): a
        // chatty build can emit many chunks per minute and must not starve
        // heartbeat/claim/step traffic sharing the 600/min worker-api cap.
        RateLimiter::for('worker-logs', fn (Request $request): Limit => Limit::perMinute(3600)
            ->by($this->workerKey($request)));

        // Failed-auth flood guard (SECURITY §Worker authentication): runs
        // before worker.auth, so bad-signature storms are IP-limited too.
        // `after` counts ONLY 401 responses: without it the bucket is hit
        // on every request and successful calls would cap all internal
        // traffic at 60/min/IP (DF-020 review residual).
        RateLimiter::for('worker-auth-fail', fn (Request $request): Limit => Limit::perMinute(60)
            ->by((string) $request->ip())
            ->after(fn (Response $response): bool => $response->getStatusCode() === 401));
    }

    private function routeKey(Request $request, string $parameter): string
    {
        $value = $request->route($parameter);

        if ($value instanceof Model) {
            return (string) $value->getKey();
        }

        return is_string($value) && $value !== ''
            ? $value
            : (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
    }

    private function workerKey(Request $request): string
    {
        $worker = $request->attributes->get('worker');

        return $worker instanceof Worker
            ? 'worker:'.(string) $worker->getKey()
            : 'ip:'.(string) $request->ip();
    }

    private function credentialKey(Request $request): string
    {
        return Str::transliterate(
            Str::lower((string) $request->input('email')).'|'.$request->ip(),
        );
    }
}
