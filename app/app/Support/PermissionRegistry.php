<?php

namespace App\Support;

class PermissionRegistry
{
    /**
     * Permissions available to role templates, grouped for the admin UI.
     *
     * @return array<string, array<string, string>>
     */
    public static function categories(): array
    {
        return [
            'Platform' => [
                '*' => 'Full platform access (administrator)',
                'health.view' => 'View platform health',
                'catalogue.promote' => 'Import reviewed, signed product catalogue definitions',
            ],
            'Virtual Machines' => [
                'virtual_machines.view_any' => 'List VMs',
                'virtual_machines.view' => 'View VM detail',
                'virtual_machines.create' => 'Create VMs',
                'virtual_machines.manage' => 'Start / stop / restart VMs',
                'virtual_machines.delete' => 'Delete VMs',
            ],
            'VM Groups' => [
                'vm_groups.view_any' => 'List groups',
                'vm_groups.view' => 'View group detail',
                'vm_groups.update' => 'Update group settings',
                'vm_groups.manage_members' => 'Add / remove group members',
            ],
            'Jobs' => [
                'jobs.view_any' => 'List jobs',
                'jobs.view' => 'View job detail',
                'jobs.approve' => 'Approve pending jobs',
                'jobs.reject' => 'Reject pending jobs',
            ],
            'Blueprints' => [
                'blueprints.view_any' => 'List blueprints',
                'blueprints.view' => 'View blueprint detail',
                'blueprints.author' => 'Author Blueprints and inspect their AI generation requests',
                'blueprints.validate' => 'Validate Blueprint drafts for publication',
                'blueprints.submit' => 'Submit and withdraw Blueprint change proposals',
                'blueprints.review' => 'Inspect Blueprint change reviews',
                'blueprints.approve' => 'Approve independently reviewed Blueprint changes',
                'blueprints.reject' => 'Decline Blueprint change proposals',
                'blueprints.revoke' => 'Revoke approval of an independently reviewed Blueprint version',
                'blueprints.execute' => 'Release governed Blueprint executions',
                'governance.evidence.view' => 'Inspect retained Blueprint execution observations',
                'governance.evidence.export' => 'Export scoped Blueprint execution evidence',
                'blueprints.publish' => 'Publish validated Blueprint drafts',
            ],
            'Automation Knowledge' => [
                'knowledge.read' => 'Retrieve approved knowledge within caller scope',
                'knowledge.manage' => 'Create and edit unapproved knowledge sources and revisions',
                'knowledge.approve' => 'Approve or withdraw knowledge revisions',
                'knowledge.ontology.manage' => 'Manage controlled ontology concepts and relationship proposals',
                'knowledge.evaluate' => 'Run sanitised knowledge search and evaluation tools',
            ],
            'Cloud Accounts' => [
                'cloud_accounts.view_any' => 'Manage cloud accounts',
            ],
            'Infrastructure as Code' => [
                'iac.view' => 'View OpenTofu deployments and runs',
                'iac.plan' => 'Create and validate OpenTofu deployments',
                'iac.apply' => 'Apply approved OpenTofu plans',
                'iac.destroy' => 'Destroy OpenTofu-managed infrastructure',
                'iac.import' => 'Import existing infrastructure into OpenTofu state',
                'iac.admin' => 'Administer OpenTofu execution and state',
            ],
            'Discovery' => [
                'discovery.view' => 'View discovery results',
                'discovery.run' => 'Run discovery scan',
                'discovery.import' => 'Import discovered resources',
            ],
            'Orphans' => [
                'orphans.view' => 'View orphaned resources',
                'orphans.cleanup' => 'Clean up orphaned resources',
            ],
            'Console' => [
                'console.use' => 'Use remote console (Bastion / Run Command)',
            ],
            'Costs' => [
                'costs.view' => 'View cost dashboard',
                'costs.import' => 'Import cost data from Azure',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function all(bool $includeWildcard = true): array
    {
        $permissions = [];

        foreach (self::categories() as $category) {
            $permissions += $category;
        }

        if (! $includeWildcard) {
            unset($permissions['*']);
        }

        return $permissions;
    }
}
