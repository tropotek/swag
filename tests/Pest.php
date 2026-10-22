<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Tests that can't run inside a transaction (e.g. SQLite VACUUM INTO) migrate a fresh database instead.
pest()->extend(TestCase::class)
    ->use(DatabaseMigrations::class)
    ->in('Isolated');
