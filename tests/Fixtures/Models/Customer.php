<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $status
 * @property string $balance
 * @property bool $archived
 */
class Customer extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret_note'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'active' => 'boolean',
            'archived' => 'boolean',
            'balance' => 'decimal:2',
            'birthday' => 'date',
            'last_visit_at' => 'datetime',
        ];
    }
}
