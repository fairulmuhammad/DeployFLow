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
            'id' => 'M5',
            'name' => 'Deployment engine',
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
                'id' => 'DF-015',
                'title' => 'Worker contracts + schemas',
                'status' => 'done',
                'note' => 'Merged #14',
            ],
            [
                'id' => 'DF-016',
                'title' => 'Worker registration, HMAC auth + heartbeat',
                'status' => 'done',
                'note' => 'Merged #20',
            ],
            [
                'id' => 'DF-017',
                'title' => 'Job leasing + expired-lease reaper',
                'status' => 'done',
                'note' => 'Merged #20',
            ],
            [
                'id' => 'DF-018',
                'title' => 'Isolated build worker',
                'status' => 'done',
                'note' => 'Merged #20',
            ],
            [
                'id' => 'DF-019',
                'title' => 'Registry push + digest capture',
                'status' => 'done',
                'note' => 'Merged #20/#21',
            ],
            [
                'id' => 'DF-020',
                'title' => 'Build log capture + redaction',
                'status' => 'done',
                'note' => 'Merged #23',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function nextSteps(): array
    {
        return [
            'DF-021: complete the deployment state machine with events and outbox (I-7).',
            'Then DF-022/023: deployment agent auth + container deployment (then health gate DF-024, blue-green DF-025).',
        ];
    }
}
