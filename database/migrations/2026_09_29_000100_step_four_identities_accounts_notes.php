<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An identity can own several email hashes once people are merged, so hashes move to their own table.
        Schema::create('identity_email_hashes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('identity_id')->constrained()->cascadeOnDelete();
            $table->char('email_hash', 64)->unique();
            $table->timestamps();
        });

        DB::table('identities')->whereNotNull('email_hash')->orderBy('id')->each(function ($row): void {
            DB::table('identity_email_hashes')->insert([
                'identity_id' => $row->id,
                'email_hash' => $row->email_hash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::table('identities', function (Blueprint $table): void {
            $table->dropUnique(['email_hash']);
            $table->dropColumn('email_hash');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->string('display_name', 250)->nullable()->after('user_login');
            $table->timestamp('registered_at', 6)->nullable();
            $table->unsignedInteger('app_password_count')->default(0);
            $table->timestamp('app_password_last_used_at', 6)->nullable();
            $table->jsonb('unfiltered_html_blogs')->nullable();
            $table->uuid('last_roster_id')->nullable();
            $table->timestamp('roster_seen_at', 6)->nullable();
            // Set when an operator moves the account by hand; ingest then leaves its identity alone.
            $table->boolean('identity_locked')->default(false);
        });

        Schema::table('installs', function (Blueprint $table): void {
            $table->uuid('last_roster_id')->nullable();
            $table->timestamp('last_roster_at', 6)->nullable();
        });

        Schema::table('batches', function (Blueprint $table): void {
            $table->uuid('roster_id')->nullable();
            $table->unsignedInteger('roster_page')->nullable();
            $table->unsignedInteger('roster_pages')->nullable();
            $table->index(['install_id', 'roster_id']);
        });

        Schema::create('identity_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('identity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('created_at', 6);
            $table->index(['identity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_notes');

        Schema::table('batches', function (Blueprint $table): void {
            $table->dropIndex(['install_id', 'roster_id']);
            $table->dropColumn(['roster_id', 'roster_page', 'roster_pages']);
        });

        Schema::table('installs', function (Blueprint $table): void {
            $table->dropColumn(['last_roster_id', 'last_roster_at']);
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn([
                'display_name', 'registered_at', 'app_password_count', 'app_password_last_used_at',
                'unfiltered_html_blogs', 'last_roster_id', 'roster_seen_at', 'identity_locked',
            ]);
        });

        Schema::table('identities', function (Blueprint $table): void {
            $table->char('email_hash', 64)->nullable()->unique();
        });

        DB::table('identity_email_hashes')->orderBy('id')->each(function ($row): void {
            DB::table('identities')->where('id', $row->identity_id)->whereNull('email_hash')->update(['email_hash' => $row->email_hash]);
        });

        Schema::dropIfExists('identity_email_hashes');
    }
};
