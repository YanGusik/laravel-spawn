<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite;

use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Spawn\Laravel\Testing\RunsAsWorker;
use Spawn\Laravel\Tests\SampleApp\App\User;

abstract class TestCase extends LaravelTestCase
{
    use RunsAsWorker;

    protected function user(string $name): User
    {
        return User::create(['name' => $name, 'email' => "$name@example.com", 'password' => 'secret']);
    }
}
