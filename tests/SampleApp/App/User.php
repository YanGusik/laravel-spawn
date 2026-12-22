<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $guarded = [];

    protected $casts = ['password' => 'hashed'];
}
