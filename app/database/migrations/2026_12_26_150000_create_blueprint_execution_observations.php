<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_execution_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->restrictOnDelete();
            $table->foreignId('blueprint_execution_decision_id')->constrained()->restrictOnDelete();
            $table->string('phase', 16);
            $table->string('verification_status', 24);
            $table->jsonb('payload');
            $table->string('payload_checksum', 64);
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->unique(['provisioning_job_id', 'phase']);
        });

        DB::table('roles')->insertOrIgnore([
            'name' => 'blueprint_auditor', 'label' => 'Blueprint Auditor',
            'permissions' => json_encode(['blueprints.view_any', 'blueprints.view', 'blueprints.review', 'jobs.view_any', 'jobs.view', 'virtual_machines.view_any', 'virtual_machines.view', 'governance.evidence.view', 'governance.evidence.export'], JSON_THROW_ON_ERROR),
            'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (DB::table('roles')->whereIn('name', ['blueprint_operator', 'blueprint_operational_approver'])->get() as $role) {
            $permissions = json_decode($role->permissions, true, 512, JSON_THROW_ON_ERROR);
            $permissions = array_values(array_unique([...$permissions, 'governance.evidence.view']));
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions, JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_execution_observations');
    }
};
