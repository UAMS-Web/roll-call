<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deleting a hub user blanked user_id on their audit rows. The foreign key's action runs as the table
        // owner, so the app login's missing UPDATE right did not stop it once it set rollcall.retention.
        // A user with audit rows is disabled, never deleted.
        Schema::table('dashboard_audit', function (Blueprint $t): void {
            $t->dropForeign(['user_id']);
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dashboard_audit', function (Blueprint $t): void {
            $t->dropForeign(['user_id']);
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }
};
