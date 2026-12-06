<?php

namespace Tarandaly\DataApi\Changes;

use Illuminate\Database\Eloquent\Model;

/**
 * One row of the change feed: a record of a published table was created or changed (`upsert`) or
 * deleted (`delete`). `pruned` marks the oldest position still kept (see `ChangeFeed::prune`).
 *
 * @property int $id
 * @property string $table_name
 * @property string $record_key
 * @property string $op
 * @property string|null $tenant
 * @property string $created_at
 */
class Change extends Model
{
    public const UPSERT = 'upsert';

    public const DELETE = 'delete';

    public const PRUNED = 'pruned';

    public $timestamps = false;

    protected $guarded = ['id'];

    public function getConnectionName(): ?string
    {
        return config('tarandaly-data-api.connection') ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return config('tarandaly-data-api.tables.changes', 'tarandaly_changes');
    }
}
