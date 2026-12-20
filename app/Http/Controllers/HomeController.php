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
            'id' => 'M6',
            'name' => 'Visibility & recovery',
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
                'id' => 'DF-021',
                'title' => 'Deployment state machine + events + outbox',
                'status' => 'done',
                'note' => 'Merged #24',
            ],
            [
                'id' => 'DF-022',
                'title' => 'Deployment-agent auth + runtime config',
                'status' => 'done',
                'note' => 'Merged #25',
            ],
            [
                'id' => 'DF-023',
                'title' => 'Deployment agent (pull by digest, container create)',
                'status' => 'done',
                'note' => 'Merged #26',
            ],
            [
                'id' => 'DF-024',
                'title' => 'HTTP health gate',
                'status' => 'done',
                'note' => 'Merged #27',
            ],
            [
                'id' => 'DF-025',
                'title' => 'Blue-green activation (releases, Traefik switch)',
                'status' => 'done',
                'note' => 'Merged #28',
            ],
            [
                'id' => 'DF-026',
                'title' => 'Deployment history + timeline',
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
            'DF-026: deployment history + timeline API/UI.',
            'Then DF-028: rollback deployments (creation currently rejected since DF-021), DF-027 log viewer.',
        ];
    }
}
