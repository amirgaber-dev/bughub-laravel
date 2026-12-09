<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('bughub.request_log.table', 'bughub_requests');
        $schema = Schema::connection(config('bughub.request_log.connection'));
        if ($schema->hasTable($table)) {
            return;
        }
        $schema->create($table, function (Blueprint $t) {
            $t->id();
            $t->string('trace_id', 80)->nullable()->index();
            $t->string('account_type', 40)->nullable();
            $t->string('account_id', 40)->nullable();
            $t->string('method', 10);
            $t->string('path', 1000);
            $t->unsignedSmallInteger('status')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->text('request_body')->nullable();
            $t->text('response_body')->nullable();
            $t->json('queries')->nullable();
            $t->json('exceptions')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['account_type', 'account_id', 'id']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection(config('bughub.request_log.connection'))->dropIfExists(config('bughub.request_log.table', 'bughub_requests'));
    }
};
