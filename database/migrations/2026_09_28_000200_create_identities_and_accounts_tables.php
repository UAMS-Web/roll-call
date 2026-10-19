<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per person. Accounts on different installs link here by email hash.
        Schema::create('identities', function (Blueprint $table): void {
            $table->id();
            $table->char('email_hash', 64)->nullable()->unique();
            // The only place an address may live. Encrypted, filled by an operator, never by the agent.
            $table->text('email')->nullable();
            $table->string('display_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // One row per WordPress user per install.
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('wp_user_id');
            $table->foreignId('identity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_login', 60)->nullable();
            $table->char('email_hash', 64)->nullable()->index();
            $table->jsonb('roles_by_blog')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->timestamp('first_seen_at', 6)->nullable();
            $table->timestamp('last_login_at', 6)->nullable();
            $table->timestamp('last_seen_at', 6)->nullable();
            $table->timestamp('deleted_in_wp_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['install_id', 'wp_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('identities');
    }
};
