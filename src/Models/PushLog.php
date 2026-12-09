<?php

namespace AmirGaberDev\BugHub\Models;

use Illuminate\Database\Eloquent\Model;

/** A push sent to an account, kept for a few days as evidence in the bug reports. */
class PushLog extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];

    public function getTable()
    {
        return config('bughub.push_log.table', 'bughub_push_log');
    }

    public function getConnectionName()
    {
        return config('bughub.push_log.connection');
    }
}
