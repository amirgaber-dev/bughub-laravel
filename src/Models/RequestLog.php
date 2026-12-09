<?php

namespace AmirGaberDev\BugHub\Models;

use Illuminate\Database\Eloquent\Model;

/** A request the app served, kept for a few days as evidence in the bug reports. */
class RequestLog extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime', 'queries' => 'array', 'exceptions' => 'array'];

    public function getTable()
    {
        return config('bughub.request_log.table', 'bughub_requests');
    }

    public function getConnectionName()
    {
        return config('bughub.request_log.connection');
    }
}
