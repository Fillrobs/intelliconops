<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provisioning_jobs', function (Blueprint $table) {
            $table->string('provider_error_code')->nullable()->index()->after('error');
            $table->string('provider_request_id')->nullable()->index()->after('provider_error_code');
            $table->string('provider_correlation_id')->nullable()->index()->after('provider_request_id');
            $table->json('provider_error')->nullable()->after('provider_correlation_id');
        });
    }

    public function down(): void
    {
        Schema::table('provisioning_jobs', function (Blueprint $table) {
            $table->dropIndex(['provider_error_code']);
            $table->dropIndex(['provider_request_id']);
            $table->dropIndex(['provider_correlation_id']);
            $table->dropColumn([
                'provider_error_code',
                'provider_request_id',
                'provider_correlation_id',
                'provider_error',
            ]);
        });
    }
};
