<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('bughub.push_log.table', 'bughub_push_log');
        $schema = Schema::connection(config('bughub.push_log.connection'));
        if ($schema->hasTable($table)) {
            return;
        }
        $schema->create($table, function (Blueprint $t) {
            $t->id();
            $t->string('account_type', 40);
            $t->string('account_id', 40);
            $t->string('type', 80)->nullable();
            $t->string('platform', 20)->nullable();
            $t->string('result', 20);          // sent | failed | dead_token | no_device | muted
            $t->unsignedSmallInteger('http_code')->nullable();
            $t->string('error', 190)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['account_type', 'account_id', 'id']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection(config('bughub.push_log.connection'))->dropIfExists(config('bughub.push_log.table', 'bughub_push_log'));
    }
};
