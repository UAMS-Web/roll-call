<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $t): void {
            // When a batch that was not processed was last put back on the queue.
            $t->timestamp('requeued_at', 6)->nullable();
        });

        // Every page looks for these, and almost no batch is one.
        DB::statement('create index batches_unprocessed on batches (received_at) where payload is not null');
    }

    public function down(): void
    {
        DB::statement('drop index batches_unprocessed');
        Schema::table('batches', fn (Blueprint $t) => $t->dropColumn('requeued_at'));
    }
};
