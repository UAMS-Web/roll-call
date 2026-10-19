<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installs', function (Blueprint $t): void {
            // Event classes a network administrator switched off on the agent (0.6.0 and later), from the
            // latest health ping. Null means the agent does not report it; an empty list means all are on.
            $t->json('disabled_classes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('installs', fn (Blueprint $t) => $t->dropColumn('disabled_classes'));
    }
};
