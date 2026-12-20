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
            ->where('milestone.id', 'M7')
            ->where('milestone.name', 'Security & reliability')
            ->where('milestone.status', 'in_progress')
            ->has('milestones', 8)
            ->where('milestones.4.id', 'M4')
            ->where('milestones.4.status', 'done')
            ->where('milestones.5.id', 'M5')
            ->where('milestones.5.status', 'done')
            ->where('milestones.6.id', 'M6')
            ->where('milestones.6.status', 'done')
            ->where('milestones.7.id', 'M7')
            ->where('milestones.7.status', 'in_progress')
            ->has('tasks', 6)
            ->where('tasks.0.id', 'DF-026')
            ->where('tasks.0.status', 'done')
            ->where('tasks.0.note', 'Merged #30')
            ->where('tasks.1.id', 'DF-027')
            ->where('tasks.1.status', 'done')
            ->where('tasks.1.note', 'Merged #31')
            ->where('tasks.2.id', 'DF-028')
            ->where('tasks.2.status', 'done')
            ->where('tasks.2.note', 'Merged #32')
            ->where('tasks.3.id', 'DF-029')
            ->where('tasks.3.status', 'done')
            ->where('tasks.3.note', 'Merged #33')
            ->where('tasks.4.id', 'DF-030')
            ->where('tasks.4.status', 'planned')
            ->where('tasks.4.note', null)
            ->where('tasks.5.id', 'DF-031')
            ->where('tasks.5.status', 'planned')
            ->where('tasks.5.note', null)
            ->has('nextSteps'));
});
