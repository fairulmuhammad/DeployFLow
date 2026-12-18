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
            'id' => 'M4',
            'name' => 'Build pipeline',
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
                'detail' => 'Worker contracts, registration, job leasing and isolated builds.',
                'status' => 'in_progress',
            ],
            [
                'id' => 'M5',
                'name' => 'Deployment engine',
                'detail' => 'State machine, deployment agent, health gate and blue-green switch.',
                'status' => 'planned',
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
                'note' => 'PR #14 open',
            ],
            [
                'id' => 'DF-016',
                'title' => 'Worker registration, HMAC auth + heartbeat',
                'status' => 'done',
                'note' => 'PR #15 open',
            ],
            [
                'id' => 'DF-017',
                'title' => 'Job leasing + expired-lease reaper',
                'status' => 'done',
                'note' => 'PR #16 open',
            ],
            [
                'id' => 'DF-018',
                'title' => 'Isolated build worker',
                'status' => 'in_progress',
                'note' => 'Workspace, safe clone at commit SHA, rootless BuildKit, limits and step reporting',
            ],
            [
                'id' => 'DF-019',
                'title' => 'Registry push + digest capture',
                'status' => 'planned',
                'note' => null,
            ],
            [
                'id' => 'DF-020',
                'title' => 'Build log capture + redaction',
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
            'Review and merge the open DF-015, DF-016 and DF-017 pull requests.',
            'Finish DF-018: isolated build worker with safe checkout at the commit SHA and rootless BuildKit.',
            'Then push to the registry and capture the image digest (DF-019) and capture redacted build logs (DF-020).',
            'Start M5 — deployment engine: state machine, deployment agent, health gate and blue-green switch.',
        ];
    }
}
