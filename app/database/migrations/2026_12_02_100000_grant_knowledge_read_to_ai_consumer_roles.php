<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Permissions that already let a role reach an AI feature grounded in
     * Automation Knowledge: AI Day-2 (VM management) and Blueprint Studio.
     */
    private const CONSUMER_PERMISSIONS = ['virtual_machines.manage', 'blueprints.author'];

    /**
     * ADR 0006 introduced knowledge.read as an explicit retrieval permission.
     * Roles that could already use a knowledge-grounded AI feature keep their
     * global knowledge so the permission does not silently unground them.
     */
    public function up(): void
    {
        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];

            if (in_array('*', $permissions, true)
                || in_array('knowledge.read', $permissions, true)
                || array_intersect(self::CONSUMER_PERMISSIONS, $permissions) === []) {
                continue;
            }

            $permissions[] = 'knowledge.read';
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($permissions)),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Not reversible: a grant made here cannot be told apart from one an
        // administrator made deliberately afterwards.
    }
};
