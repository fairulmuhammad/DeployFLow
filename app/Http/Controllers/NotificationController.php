<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\Notification;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * In-app notification inbox (DF-029, session auth).
 *
 * The inbox is per-user across every organization the user belongs to,
 * so every query goes through Notification::scopeForUser() pinned to
 * the authenticated user's id — another user's row (including another
 * tenant's) is indistinguishable from a missing one (404). Writes
 * follow the page-action pattern (Inertia POST + redirect back), with
 * idempotent marking: an already-read row keeps its original read_at.
 */
final class NotificationController extends Controller
{
    public const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $paginator = Notification::query()
            ->forUser((string) $user->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $data = [];

        foreach ($paginator->getCollection() as $notification) {
            $data[] = $this->summary($notification);
        }

        return Inertia::render('Notifications/Index', [
            'notifications' => [
                'data' => $data,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'unreadCount' => Notification::query()
                ->forUser((string) $user->getKey())
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    public function markRead(Request $request, string $notification): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // 404 for another user's row (scoped findOrFail), then a
        // conditional update so concurrent mark-reads keep the first
        // read_at instead of overwriting it.
        Notification::query()
            ->forUser((string) $user->getKey())
            ->findOrFail($notification);

        Notification::query()
            ->forUser((string) $user->getKey())
            ->whereKey($notification)
            ->whereNull('read_at')
            ->update(['read_at' => CarbonImmutable::now()]);

        return back();
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        Notification::query()
            ->forUser((string) $user->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => CarbonImmutable::now()]);

        return back();
    }

    /**
     * @return array{id: string, type: string, data: array<string, mixed>, read_at: string|null, created_at: string|null}
     */
    private function summary(Notification $notification): array
    {
        return [
            'id' => (string) $notification->getKey(),
            'type' => $notification->type,
            'data' => $notification->data,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
