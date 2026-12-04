<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $t): void {
            // The time an account's roles and super admin flag are as of, so that an event processed
            // late does not set them back. A census or roster speaks for every site; an event for one.
            $t->timestamp('roles_as_of', 6)->nullable();
            $t->json('site_roles_as_of')->nullable();
            $t->timestamp('super_admin_as_of', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $t) => $t->dropColumn(['roles_as_of', 'site_roles_as_of', 'super_admin_as_of']));
    }
};
