<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signals', function (Blueprint $t): void {
            // Raised by a backfill, which decides by itself whether to send it.
            $t->boolean('backfill')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('signals', fn (Blueprint $t) => $t->dropColumn('backfill'));
    }
};
