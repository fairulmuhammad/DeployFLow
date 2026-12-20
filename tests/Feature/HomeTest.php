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
            ->where('milestone.id', 'M6')
            ->where('milestone.name', 'Visibility & recovery')
            ->where('milestone.status', 'in_progress')
            ->has('milestones', 7)
            ->where('milestones.4.id', 'M4')
            ->where('milestones.4.status', 'done')
            ->where('milestones.5.id', 'M5')
            ->where('milestones.5.status', 'done')
            ->where('milestones.6.id', 'M6')
            ->where('milestones.6.status', 'in_progress')
            ->has('tasks', 6)
            ->where('tasks.0.id', 'DF-021')
            ->where('tasks.0.status', 'done')
            ->where('tasks.0.note', 'Merged #24')
            ->where('tasks.1.id', 'DF-022')
            ->where('tasks.1.status', 'done')
            ->where('tasks.1.note', 'Merged #25')
            ->where('tasks.2.id', 'DF-023')
            ->where('tasks.2.status', 'done')
            ->where('tasks.2.note', 'Merged #26')
            ->where('tasks.3.id', 'DF-024')
            ->where('tasks.3.status', 'done')
            ->where('tasks.3.note', 'Merged #27')
            ->where('tasks.4.id', 'DF-025')
            ->where('tasks.4.status', 'done')
            ->where('tasks.4.note', 'Merged #28')
            ->where('tasks.5.id', 'DF-026')
            ->where('tasks.5.status', 'planned')
            ->where('tasks.5.note', null)
            ->has('nextSteps'));
});
