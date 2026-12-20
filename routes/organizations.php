<?php

declare(strict_types=1);

use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DeploymentLogController;
use App\Http\Controllers\EnvironmentController;
use App\Http\Controllers\EnvironmentVariableController;
use App\Http\Controllers\GitHubIntegrationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationTransferController;
use App\Http\Controllers\RepositoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::get('/organizations', [OrganizationController::class, 'index'])
        ->name('organizations.index');

    Route::post('/organizations', [OrganizationController::class, 'store'])
        ->name('organizations.store');

    Route::get('/organizations/{organization:slug}', [OrganizationController::class, 'show'])
        ->middleware('ensure.role:view_organization')
        ->name('organizations.show');

    Route::patch('/organizations/{organization:slug}', [OrganizationController::class, 'update'])
        ->middleware('ensure.role:update_organization')
        ->name('organizations.update');

    Route::delete('/organizations/{organization:slug}', [OrganizationController::class, 'destroy'])
        ->middleware('ensure.role:archive_organization')
        ->name('organizations.destroy');

    Route::post('/organizations/{organization:slug}/transfer', [OrganizationTransferController::class, 'store'])
        ->middleware('ensure.role:transfer_ownership')
        ->name('organizations.transfer');

    Route::get('/organizations/{organization:slug}/members', [MemberController::class, 'index'])
        ->middleware('ensure.role:view_organization')
        ->name('members.index');

    Route::patch('/organizations/{organization:slug}/members/{member}', [MemberController::class, 'update'])
        ->middleware('ensure.role:manage_members')
        ->name('members.update');

    Route::delete('/organizations/{organization:slug}/members/{member}', [MemberController::class, 'destroy'])
        ->middleware('ensure.role:manage_members')
        ->name('members.destroy');

    Route::post('/organizations/{organization:slug}/invitations', [InvitationController::class, 'store'])
        ->middleware('ensure.role:invite_members')
        ->name('invitations.store');

    Route::delete('/organizations/{organization:slug}/invitations/{invitation}', [InvitationController::class, 'destroy'])
        ->middleware('ensure.role:revoke_invitation')
        ->name('invitations.destroy');

    // Repository management (DF-011). Policies are re-checked in the controller.
    Route::get('/organizations/{organization:slug}/repositories', [RepositoryController::class, 'index'])
        ->name('repositories.index');

    Route::post('/organizations/{organization:slug}/repositories/sync', [RepositoryController::class, 'sync'])
        ->name('repositories.sync');

    // Applications (DF-012).
    Route::get('/organizations/{organization:slug}/applications', [ApplicationController::class, 'index'])
        ->name('applications.index');

    Route::post('/organizations/{organization:slug}/applications', [ApplicationController::class, 'store'])
        ->name('applications.store');

    // GitHub App install (DF-009).
    Route::get('/organizations/{organization:slug}/integrations/github/install', [GitHubIntegrationController::class, 'install'])
        ->middleware('ensure.role:update_organization')
        ->name('integrations.github.install');
});

Route::middleware(['auth'])->group(function (): void {
    Route::get('/applications/{application}', [ApplicationController::class, 'show'])
        ->name('applications.show');

    Route::patch('/applications/{application}', [ApplicationController::class, 'update'])
        ->name('applications.update');

    Route::delete('/applications/{application}', [ApplicationController::class, 'archive'])
        ->name('applications.archive');

    Route::post('/applications/{application}/restore', [ApplicationController::class, 'restore'])
        ->name('applications.restore');

    // Environments (DF-013). Policies are re-checked in the controller.
    Route::get('/applications/{application}/environments', [EnvironmentController::class, 'index'])
        ->name('environments.index');

    Route::post('/applications/{application}/environments', [EnvironmentController::class, 'store'])
        ->name('environments.store');

    Route::get('/environments/{environment}/variables', [EnvironmentVariableController::class, 'index'])
        ->name('variables.index');

    Route::put('/environments/{environment}/variables', [EnvironmentVariableController::class, 'upsert'])
        ->name('variables.upsert');

    Route::delete('/environments/{environment}/variables/{key}', [EnvironmentVariableController::class, 'destroy'])
        ->name('variables.destroy');

    Route::get('/environments/{environment}', [EnvironmentController::class, 'show'])
        ->name('environments.show');

    Route::patch('/environments/{environment}', [EnvironmentController::class, 'update'])
        ->name('environments.update');

    // Deployment history + lifecycle (DF-026, docs/API.md §5). Policies are
    // re-checked in the controller; tenant-scoped bindings 404 cross-tenant.
    Route::get('/applications/{application}/deployments', [DeploymentController::class, 'index'])
        ->name('deployments.index');

    Route::post('/environments/{environment}/deployments', [DeploymentController::class, 'store'])
        ->middleware('throttle:deployment-create')
        ->name('deployments.store');

    Route::get('/deployments/{deployment}', [DeploymentController::class, 'show'])
        ->name('deployments.show');

    Route::post('/deployments/{deployment}/cancel', [DeploymentController::class, 'cancel'])
        ->middleware('throttle:deployment-cancel')
        ->name('deployments.cancel');

    Route::post('/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])
        ->middleware('throttle:deployment-cancel')
        ->name('deployments.rollback');

    // Deployment log read (DF-020, docs/API.md §5). Tenant-scoped binding
    // (DeploymentRouteBinding) resolves {deployment} inside the caller's
    // memberships; other-tenant ids are 404.
    Route::get('/deployments/{deployment}/logs', [DeploymentLogController::class, 'index'])
        ->middleware('throttle:log-reads')
        ->name('deployments.logs');

    // Same-origin chunk content for the log viewer (DF-027); the signed
    // URLs above remain the primary API. Own throttle bucket (600/min):
    // a viewer page costs 1 list + N content requests, so content must
    // not share the list endpoint's 120/min log-reads budget (H1).
    Route::get('/deployments/{deployment}/logs/content', [DeploymentLogController::class, 'content'])
        ->middleware('throttle:log-content')
        ->name('deployments.logs.content');

    // In-app notifications (DF-029): per-user inbox across the caller's
    // organizations; ownership is enforced by the controller's
    // user-pinned query (another user's id is a 404).
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])
        ->name('notifications.read-all');

    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])
        ->name('notifications.read');
});

Route::get('/invitations/{token}', [InvitationController::class, 'accept'])
    ->middleware('auth')
    ->name('invitations.accept');
