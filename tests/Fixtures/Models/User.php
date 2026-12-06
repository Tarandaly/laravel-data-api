<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property bool $is_admin
 * @property int|null $team_id
 */
class User extends Authenticatable
{
    protected $guarded = [];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['is_admin' => 'boolean'];
    }
}
