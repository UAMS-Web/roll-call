<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            // The Entra ID object ID bound at the first single sign-on. Later sign-ins must match it,
            // so a different directory account that later takes the same email cannot sign in as this user.
            $t->string('entra_object_id', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->dropUnique(['entra_object_id']);
            $t->dropColumn('entra_object_id');
        });
    }
};
