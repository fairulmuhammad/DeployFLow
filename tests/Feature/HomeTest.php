<?php

it('renders the overview page', function () {
    $this->withoutVite()
        ->get('/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Home'));
});

it('shows the current milestone and recent progress', function () {
    $this->withoutVite()
        ->get('/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Home')
            ->has('laravelVersion')
            ->has('phpVersion')
            ->where('milestone.id', 'M5')
            ->where('milestone.name', 'Deployment engine')
            ->where('milestone.status', 'in_progress')
            ->has('milestones', 6)
            ->where('milestones.4.id', 'M4')
            ->where('milestones.4.status', 'done')
            ->where('milestones.5.status', 'in_progress')
            ->has('tasks', 6)
            ->where('tasks.0.id', 'DF-015')
            ->where('tasks.0.status', 'done')
            ->where('tasks.0.note', 'Merged #14')
            ->where('tasks.1.id', 'DF-016')
            ->where('tasks.1.status', 'done')
            ->where('tasks.1.note', 'Merged #20')
            ->where('tasks.2.id', 'DF-017')
            ->where('tasks.2.status', 'done')
            ->where('tasks.2.note', 'Merged #20')
            ->where('tasks.3.id', 'DF-018')
            ->where('tasks.3.status', 'done')
            ->where('tasks.3.note', 'Merged #20')
            ->where('tasks.4.id', 'DF-019')
            ->where('tasks.4.status', 'done')
            ->where('tasks.4.note', 'Merged #20/#21')
            ->where('tasks.5.id', 'DF-020')
            ->where('tasks.5.status', 'done')
            ->where('tasks.5.note', 'Merged #23')
            ->has('nextSteps'));
});
