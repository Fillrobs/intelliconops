<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('oidc_id')->nullable()->unique()->after('email');
            $table->string('oidc_provider')->nullable()->after('oidc_id');
            $table->jsonb('oidc_groups')->nullable()->after('oidc_provider');
            $table->timestamp('oidc_last_login_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['oidc_id', 'oidc_provider', 'oidc_groups', 'oidc_last_login_at']);
        });
    }
};
