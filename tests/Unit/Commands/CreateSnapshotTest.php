<?php

use Weslinkde\PostgresTools\Commands\CreateSnapshot;
use Weslinkde\PostgresTools\Exceptions\CannotStoreSnapshot;
use Weslinkde\PostgresTools\SnapshotFactory;

it('has exclude-table-data option in signature', function () {
    $command = new CreateSnapshot;

    $definition = $command->getDefinition();

    expect($definition->hasOption('exclude-table-data'))->toBeTrue();
    expect($definition->getOption('exclude-table-data')->isArray())->toBeTrue();
});

it('has exclude option in signature', function () {
    $command = new CreateSnapshot;

    $definition = $command->getDefinition();

    expect($definition->hasOption('exclude'))->toBeTrue();
    expect($definition->getOption('exclude')->isArray())->toBeTrue();
});

it('has table option in signature', function () {
    $command = new CreateSnapshot;

    $definition = $command->getDefinition();

    expect($definition->hasOption('table'))->toBeTrue();
    expect($definition->getOption('table')->isArray())->toBeTrue();
});

it('exits with failure when the snapshot cannot be stored', function () {
    $factory = Mockery::mock(SnapshotFactory::class);
    $factory->shouldReceive('create')->once()->andThrow(CannotStoreSnapshot::sizeMismatch('nightly.sql', 19, 7, false));
    $this->app->instance(SnapshotFactory::class, $factory);

    $this->artisan('weslink:snapshot:create', ['name' => 'nightly'])
        ->expectsOutputToContain('stored incompletely')
        ->assertExitCode(1);
});
