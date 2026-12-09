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
        if (! $schema->hasTable($table) || $schema->hasColumn($table, 'push_id')) {
            return;
        }
        $schema->table($table, function (Blueprint $t) {
            $t->string('push_id', 40)->nullable()->index();
        });
    }

    public function down(): void
    {
        $table = config('bughub.push_log.table', 'bughub_push_log');
        $schema = Schema::connection(config('bughub.push_log.connection'));
        if ($schema->hasColumn($table, 'push_id')) {
            $schema->table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table . '_push_id_index');
                $t->dropColumn('push_id');
            });
        }
    }
};
