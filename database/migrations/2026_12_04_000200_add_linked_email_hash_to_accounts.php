<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            // The first hash the account reported, which is the one that linked it.
            $table->char('linked_email_hash', 64)->nullable();
        });

        // Until now the hash an account reported was the one it was linked or claimed by.
        DB::table('accounts')->update(['linked_email_hash' => DB::raw('email_hash')]);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('linked_email_hash');
        });
    }
};
