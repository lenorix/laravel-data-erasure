<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class TestUser extends Model
{
    protected $table = 'users';

    public $timestamps = false;

    protected $guarded = [];
}
