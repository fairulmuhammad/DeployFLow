<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

final class HomeController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Home', [
            'laravelVersion' => app()->version(),
            'phpVersion' => PHP_VERSION,
            'milestone' => self::currentMilestone(),
            'milestones' => self::milestones(),
            'tasks' => self::currentTasks(),
            'nextSteps' => self::nextSteps(),
        ]);
    }

    /**
     * @return array{id: string, name: string, status: string}
     */
    private static function currentMilestone(): array
    {
        return [
            'id' => 'M8',
            'name' => 'Release',
            'status' => 'in_progress',
        ];
    }

    /**
     * Presentation copy only; status lives in docs/ROADMAP.md and docs/TASKS.md.
     *
     * @return list<array{id: string, name: string, detail: string, status: string}>
     */
    private static function milestones(): array
    {
        return [
            [
                'id' => 'M0',
                'name' => 'Foundation',
                'detail' => 'Laravel 13, Inertia 3, React 19, Tailwind 4, compose stack and CI.',
                'status' => 'done',
            ],
            [
                'id' => 'M1',
                'name' => 'Identity & tenancy',
                'detail' => 'Authentication, organizations, roles and tenant isolation.',
                'status' => 'done',
            ],
            [
                'id' => 'M2',
                'name' => 'GitHub integration',
                'detail' => 'GitHub App, verified webhooks and repository management.',
                'status' => 'done',
            ],
            [
                'id' => 'M3',
                'name' => 'Applications',
                'detail' => 'Applications, environments and encrypted environment variables.',
                'status' => 'done',
            ],
            [
                'id' => 'M4',
                'name' => 'Build pipeline',
                'detail' => 'Worker contracts, registration, job leasing, isolated builds, registry push and build logs.',
                'status' => 'done',
            ],
            [
                'id' => 'M5',
                'name' => 'Deployment engine',
                'detail' => 'State machine, deployment agent, health gate and blue-green switch.',
                'status' => 'done',
            ],
            [
                'id' => 'M6',
                'name' => 'Visibility & recovery',
                'detail' => 'Deployment history, log viewer, rollback and notifications.',
                'status' => 'done',
            ],
            [
                'id' => 'M7',
                'name' => 'Security & reliability',
                'detail' => 'Idempotency and failure-injection suites, observability, security review.',
                'status' => 'done',
            ],
            [
                'id' => 'M8',
                'name' => 'Release',
                'detail' => 'Control-plane release, staging/prod deploy, smoke tests and release notes.',
                'status' => 'in_progress',
            ],
        ];
    }

    /**
     * @return list<array{id: string, title: string, status: string, note: string|null}>
     */
    private static function currentTasks(): array
    {
        return [
            [
                'id' => 'DF-026',
                'title' => 'Deployment history + timeline',
                'status' => 'done',
                'note' => 'Merged #30',
            ],
            [
                'id' => 'DF-027',
                'title' => 'Log viewer (polling)',
                'status' => 'done',
                'note' => 'Merged #31',
            ],
            [
                'id' => 'DF-028',
                'title' => 'Rollback via new deployment',
                'status' => 'done',
                'note' => 'Merged #32',
            ],
            [
                'id' => 'DF-029',
                'title' => 'In-app failure notifications',
                'status' => 'done',
                'note' => 'Merged #33',
            ],
            [
                'id' => 'DF-030',
                'title' => 'End-to-end idempotency suite',
                'status' => 'done',
                'note' => 'Local stack',
            ],
            [
                'id' => 'DF-031',
                'title' => 'Failure-injection suite (FT-01…20)',
                'status' => 'done',
                'note' => 'Local stack',
            ],
            [
                'id' => 'DF-032',
                'title' => 'Observability (logs, metrics, alerts)',
                'status' => 'done',
                'note' => 'Local stack',
            ],
            [
                'id' => 'DF-033',
                'title' => 'Security review (SEC-01…20)',
                'status' => 'done',
                'note' => 'Local stack',
            ],
            [
                'id' => 'DF-034',
                'title' => 'Release',
                'status' => 'planned',
                'note' => null,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function nextSteps(): array
    {
        return [
            'Push the stacked DF-030…DF-033 branches and open the M7 PR stack (connectivity pending).',
            'DF-034: staging + production deploy, smoke tests, release notes.',
        ];
    }
}
