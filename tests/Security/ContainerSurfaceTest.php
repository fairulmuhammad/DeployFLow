<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * I-1 (DF-033): the control plane never holds a Docker socket.
 *
 * Line-based compose inspection (no YAML dependency): service blocks
 * are two-space-indented keys under `services:`; the shared
 * `x-app-service` anchor block is checked separately because
 * app/queue/horizon/scheduler inherit its volumes via YAML merges.
 * The deployment-agent is the single allow-listed socket holder
 * (docs/SECURITY.md §3) — asserted positively so a parser regression
 * cannot pass vacuously.
 */

/**
 * @return array<string, string> service name => block text
 */
function df033ComposeServiceBlocks(string $path): array
{
    $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
    $blocks = [];
    $current = null;
    $inServices = false;

    foreach ($lines as $line) {
        if (preg_match('/^services:\s*$/', $line) === 1) {
            $inServices = true;
            $current = null;

            continue;
        }

        if ($inServices && preg_match('/^\S/', $line) === 1) {
            $inServices = false;
        }

        if (! $inServices) {
            continue;
        }

        if (preg_match('/^  ([a-z0-9_-]+):\s*$/', $line, $matches) === 1) {
            $current = $matches[1];
            $blocks[$current] = '';

            continue;
        }

        if ($current !== null) {
            $blocks[$current] .= $line."\n";
        }
    }

    return $blocks;
}

/**
 * Top-level `x-…:` anchor block text (e.g. x-app-service).
 */
function df033ComposeAnchorBlock(string $path, string $anchor): string
{
    $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
    $inside = false;
    $block = '';

    foreach ($lines as $line) {
        if (preg_match('/^'.preg_quote($anchor, '/').':(?:\s.*)?$/', $line) === 1) {
            $inside = true;

            continue;
        }

        if ($inside && preg_match('/^\S/', $line) === 1) {
            break;
        }

        if ($inside) {
            $block .= $line."\n";
        }
    }

    return $block;
}

it('keeps docker.sock out of every service except the deployment agent (I-1, SEC surface)', function (): void {
    $path = base_path('docker-compose.yml');
    $blocks = df033ComposeServiceBlocks($path);

    // Sanity: the parser sees the real services (guards vacuity).
    expect($blocks)->toHaveKeys(['app', 'queue', 'horizon', 'scheduler', 'migrate', 'deployment-agent', 'build-worker', 'postgres', 'redis']);

    $socketHolders = [];

    foreach ($blocks as $service => $block) {
        if (str_contains($block, 'docker.sock')) {
            $socketHolders[] = $service;
        }

        expect($block)->not->toContain('privileged: true');
    }

    // The single allow-listed socket holder (SECURITY §3): any future
    // service gaining a socket fails here, not just the named few.
    expect($socketHolders)->toBe(['deployment-agent']);

    // Inherited volumes live in the shared anchor — it must be clean too.
    $anchor = df033ComposeAnchorBlock($path, 'x-app-service');

    expect($anchor)->not->toBe('')
        ->not->toContain('docker.sock')
        ->not->toContain('privileged: true');

    // The auto-loaded local override file gets the same treatment.
    $overridePath = base_path('docker-compose.override.yml');

    if (file_exists($overridePath)) {
        $overrideBlocks = df033ComposeServiceBlocks($overridePath);

        foreach ($overrideBlocks as $service => $block) {
            if ($service === 'deployment-agent') {
                continue;
            }

            expect($block)
                ->not->toContain('docker.sock')
                ->not->toContain('privileged: true');
        }
    }
});

it('keeps the monitoring override socket-free', function (): void {
    $blocks = df033ComposeServiceBlocks(base_path('docker-compose.monitoring.yml'));

    expect($blocks)->toHaveKeys(['prometheus', 'grafana']);

    foreach ($blocks as $block) {
        expect($block)
            ->not->toContain('docker.sock')
            ->not->toContain('privileged: true');
    }
});
