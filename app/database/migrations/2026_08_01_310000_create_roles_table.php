<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();        // machine name: administrator, vm_owner, finops_viewer
            $table->string('label');                  // human label: "Administrator", "FinOps Viewer"
            $table->text('description')->nullable();
            $table->jsonb('permissions');             // ["*"] or ["virtual_machines.view_any", ...]
            $table->boolean('is_system')->default(false); // system roles cannot be deleted
            $table->timestamps();
        });

        // Seed the four system roles
        $now = now();
        DB::table('roles')->insert([
            ['name' => 'administrator', 'label' => 'Administrator', 'description' => 'Full platform access. Grants every permission.', 'permissions' => json_encode(['*']), 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'vm_owner', 'label' => 'VM Owner', 'description' => 'Can create, manage, approve, and delete VMs in owned groups.', 'permissions' => json_encode([
                'virtual_machines.view_any', 'virtual_machines.view', 'virtual_machines.create', 'virtual_machines.manage', 'virtual_machines.delete',
                'vm_groups.view_any', 'vm_groups.view', 'vm_groups.update', 'vm_groups.manage_members',
                'jobs.view_any', 'jobs.view', 'jobs.approve', 'jobs.reject',
                'discovery.view', 'discovery.run', 'discovery.import',
                'orphans.view', 'orphans.cleanup',
                'console.use', 'health.view',
                'costs.view', 'costs.import',
            ]), 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'vm_group_member', 'label' => 'VM Group Member', 'description' => 'Can request and view VMs in member groups. Requires owner approval.', 'permissions' => json_encode([
                'virtual_machines.view_any', 'virtual_machines.view', 'virtual_machines.create',
                'vm_groups.view_any', 'vm_groups.view',
                'jobs.view_any', 'jobs.view',
                'discovery.view', 'orphans.view', 'costs.view',
            ]), 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'vm_viewer', 'label' => 'VM Viewer', 'description' => 'Read-only access to VMs, groups, jobs, and costs.', 'permissions' => json_encode([
                'virtual_machines.view_any', 'virtual_machines.view',
                'vm_groups.view_any', 'vm_groups.view',
                'jobs.view_any', 'jobs.view',
                'discovery.view', 'costs.view',
            ]), 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Add role_id to users and migrate existing role strings
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('role')->constrained('roles')->nullOnDelete();
        });

        // Migrate existing users: map old role strings to new role IDs
        $roleMap = DB::table('roles')->pluck('id', 'name');
        DB::table('users')->where('role', 'administrator')->update(['role_id' => $roleMap['administrator']]);
        DB::table('users')->where('role', 'vm_owner')->update(['role_id' => $roleMap['vm_owner']]);
        DB::table('users')->where('role', 'vm_group_member')->update(['role_id' => $roleMap['vm_group_member']]);
        DB::table('users')->where('role', 'vm_viewer')->update(['role_id' => $roleMap['vm_viewer']]);

        // Drop the old enum column
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->nullable()->after('role_id')->index();
        });

        // Restore old role values
        $roleMap = DB::table('roles')->pluck('name', 'id');
        foreach ($roleMap as $id => $name) {
            DB::table('users')->where('role_id', $id)->update(['role' => $name]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn('role_id');
        });

        Schema::dropIfExists('roles');
    }
};
