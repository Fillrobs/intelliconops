<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_elevation_approver')->default(false)->after('can_use_break_glass');
        });

        $administratorRoleIds = DB::table('roles')->where('name', 'administrator')->pluck('id');
        DB::table('users')->whereIn('role_id', $administratorRoleIds)->update(['is_elevation_approver' => true]);

        Schema::create('permission_elevations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requested_role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->default('pending');
            $table->text('justification');
            $table->unsignedSmallInteger('duration_minutes');
            $table->jsonb('permissions_snapshot');
            $table->text('decision_note')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['requester_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_elevations');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_elevation_approver');
        });
    }
};
