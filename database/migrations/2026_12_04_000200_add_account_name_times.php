<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $t): void {
            // The time an account's login and email hash are as of, so that an older event, census,
            // or roster processed late does not set them back.
            $t->timestamp('user_login_as_of', 6)->nullable();
            $t->timestamp('email_hash_as_of', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $t) => $t->dropColumn(['user_login_as_of', 'email_hash_as_of']));
    }
};
