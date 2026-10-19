<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The failed-login block list. Rows are never deleted: removal is recorded, so the list's history stays auditable.
        Schema::create('blocked_addresses', function (Blueprint $t): void {
            $t->id();
            $t->string('cidr', 49);
            // Null means every install.
            $t->foreignId('install_id')->nullable()->constrained()->cascadeOnDelete();
            $t->text('reason');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at', 6);
            $t->timestamp('expires_at', 6);
            $t->timestamp('removed_at', 6)->nullable();
            $t->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['removed_at', 'expires_at']);
        });

        Schema::table('installs', function (Blueprint $t): void {
            // The block list version the agent reported in its last health ping.
            $t->string('blocklist_version', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('installs', fn (Blueprint $t) => $t->dropColumn('blocklist_version'));
        Schema::dropIfExists('blocked_addresses');
    }
};
