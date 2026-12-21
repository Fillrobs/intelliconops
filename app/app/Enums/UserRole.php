<?php

namespace App\Enums;

enum UserRole: string
{
    case Administrator = 'administrator';
    case VmOwner = 'vm_owner';
    case VmGroupMember = 'vm_group_member';
    case VmViewer = 'vm_viewer';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::VmOwner => 'VM owner',
            self::VmGroupMember => 'VM group member',
            self::VmViewer => 'VM viewer',
        };
    }

    public function canRequestBuilds(): bool
    {
        return $this !== self::VmViewer;
    }

    /**
     * Granular permissions granted to this role.
     *
     * Each string is a dot-separated capability path (resource.action).
     * The special '*' permission grants everything (administrator).
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrator => ['*'],

            self::VmOwner => [
                'virtual_machines.view_any',
                'virtual_machines.view',
                'virtual_machines.create',
                'virtual_machines.manage',
                'virtual_machines.delete',
                'vm_groups.view_any',
                'vm_groups.view',
                'vm_groups.update',
                'vm_groups.manage_members',
                'jobs.view_any',
                'jobs.view',
                'jobs.approve',
                'jobs.reject',
                'discovery.view',
                'discovery.run',
                'discovery.import',
                'orphans.view',
                'orphans.cleanup',
                'console.use',
                'health.view',
                'costs.view',
                'costs.import',
            ],

            self::VmGroupMember => [
                'virtual_machines.view_any',
                'virtual_machines.view',
                'virtual_machines.create',
                'vm_groups.view_any',
                'vm_groups.view',
                'jobs.view_any',
                'jobs.view',
                'discovery.view',
                'orphans.view',
                'costs.view',
            ],

            self::VmViewer => [
                'virtual_machines.view_any',
                'virtual_machines.view',
                'vm_groups.view_any',
                'vm_groups.view',
                'jobs.view_any',
                'jobs.view',
                'discovery.view',
                'costs.view',
                'orphans.view',
            ],
        };
    }
}
