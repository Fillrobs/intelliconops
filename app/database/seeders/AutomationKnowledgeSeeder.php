<?php

namespace Database\Seeders;

use App\Models\AutomationKnowledgeSource;
use App\Models\User;
use Illuminate\Database\Seeder;

class AutomationKnowledgeSeeder extends Seeder
{
    public function run(): void
    {
        $administrator = User::where('email', 'admin@intelliconops.test')->first();
        if (! $administrator) {
            return;
        }

        $sources = [
            [
                'slug' => 'linux-web-service-standard',
                'title' => 'Linux web service standard',
                'category' => 'Ansible standard',
                'provider' => 'azure',
                'os_family' => 'linux',
                'tags' => ['nginx', 'apache', 'web', 'http', 'ubuntu'],
                'content' => <<<'TEXT'
Use ansible.builtin.package for package installation and ansible.builtin.service with enabled: true and state: started. Publish application content with ansible.builtin.template or ansible.builtin.copy. Prefer handlers when configuration changes require a restart. Wait for cloud-init before package operations. Validate the deployed service with an HTTP health check against the provisioned VM. Do not open inbound connectivity from the playbook; network access must come from policy-approved blueprint inputs and cloud controls.
TEXT,
            ],
            [
                'slug' => 'ansible-authoring-safety',
                'title' => 'Ansible authoring safety rules',
                'category' => 'Security policy',
                'provider' => null,
                'os_family' => null,
                'tags' => ['ansible', 'security', 'secrets', 'idempotency'],
                'content' => <<<'TEXT'
Use fully-qualified collection names and idempotent modules instead of shell commands. General modules use ansible.builtin. Never embed passwords, API tokens, private keys, vault passwords, or cloud credentials. Reference runtime secrets using vault://SECRET_NAME. Never use connection: local, delegate_to: localhost, or tasks that mutate the IntelliconOps worker. Bound retries and timeouts. Add an explicit validation step for the delivered service and mark commands that are genuinely read-only with changed_when: false.
TEXT,
            ],
            [
                'slug' => 'linux-day2-diagnostics',
                'title' => 'Linux Day-2 diagnostic standard',
                'category' => 'Diagnostic standard',
                'provider' => null,
                'os_family' => 'linux',
                'tags' => ['cpu', 'memory', 'disk', 'logs', 'services', 'performance', 'diagnostics'],
                'content' => <<<'TEXT'
Diagnostics are read-only. Prefer the controlled diagnostic_bundle action, which captures uptime/load, memory, filesystem capacity and inodes, socket summary, failed systemd units, and recent warning-or-higher journal entries. Do not remediate during diagnosis. Present evidence first, then generate a separate change operation requiring approval.
TEXT,
            ],
            [
                'slug' => 'ubuntu-patching-standard',
                'title' => 'Ubuntu patching standard',
                'category' => 'Ansible standard',
                'provider' => null,
                'os_family' => 'linux',
                'tags' => ['ubuntu', 'apt', 'patch', 'upgrade', 'packages'],
                'content' => <<<'TEXT'
Use apt_upgrade with safe mode by default. Treat full or dist upgrades as medium risk, never reboot automatically, and add package/service verification when the requested outcome names a component. Any required reboot must be proposed as a separate explicitly approved operation.
TEXT,
            ],
            [
                'slug' => 'linux-configuration-rollback',
                'title' => 'Linux configuration and rollback standard',
                'category' => 'Execution policy',
                'provider' => null,
                'os_family' => 'linux',
                'tags' => ['configuration', 'file', 'rollback', 'service'],
                'content' => <<<'TEXT'
Use create_file for complete managed files and line_in_file for one bounded setting. Always request backup creation. A rollback is a separately validated and approved revision. Never claim an exact automatic rollback when the previous state is not known; retain Ansible backup evidence for operator-directed recovery.
TEXT,
            ],
            [
                'slug' => 'cloud-ingress-day2-policy',
                'title' => 'Cloud ingress Day-2 policy',
                'category' => 'Security policy',
                'provider' => null,
                'os_family' => null,
                'tags' => ['aws', 'azure', 'security group', 'nsg', 'firewall', 'network', 'port'],
                'content' => <<<'TEXT'
Cloud security rules are infrastructure changes and use network_security_change with the OpenTofu engine. They must enter the catalog-backed saved-plan workflow and cannot be applied as raw generated HCL. Exposing SSH or RDP to the Internet is high risk and requires a different administrator to approve it.
TEXT,
            ],
            [
                'slug' => 'azure-opentofu-workload-golden-path',
                'title' => 'Azure OpenTofu workload golden path',
                'category' => 'OpenTofu standard',
                'provider' => 'azure',
                'os_family' => 'linux',
                'tags' => ['opentofu', 'terraform', 'azure', 'vm', 'ubuntu', 'naming', 'tags', 'public ip', 'production', 'cost centre'],
                'content' => <<<'TEXT'
When authoring an Azure Linux workload Blueprint, select only azure/linux_vm@1.0.0 from the approved module catalogue. Use Ubuntu 24.04 and default to Standard_B2s with a 32 GiB OS disk. Public IP addresses default to false; public exposure requires an explicit reviewed plan and must not be enabled merely as a shortcut. Require the environment, service, owner, and cost-centre metadata and use the naming convention <environment>-<service>-<instance>, for example prod-payments-api-01. Apply environment, service, owner, cost-centre, managed-by=intelliconops, and provisioned-with=opentofu tags. Never put credentials, private keys, tokens, or secret values in HCL, inputs, outputs, or tags. Use the platform-managed state, locking, saved-plan, human-approval, and audit workflow. Expose only stable non-sensitive outputs such as resource ID, hostname, private IP, and optional public IP.
TEXT,
            ],
            [
                'slug' => 'docker-day2-standard',
                'title' => 'Docker Day-2 deployment standard',
                'category' => 'Ansible standard',
                'provider' => null,
                'os_family' => 'linux',
                'tags' => ['docker', 'container', 'deploy', 'port'],
                'content' => <<<'TEXT'
Install docker.io using the package action, start and enable docker, then use docker_container with a pinned image tag, an explicit container name, bounded published ports, and unless-stopped restart policy. Add HTTP, port, or service verification appropriate to the workload.
TEXT,
            ],
            [
                'slug' => 'vm-facts-private-artifact-standard',
                'title' => 'VM facts private artifact standard',
                'category' => 'Execution policy',
                'provider' => null,
                'os_family' => 'linux',
                'tags' => ['vm', 'facts', 'inventory', 'cpu', 'vcpu', 'ram', 'memory', 'network', 'ip', 'disk', 'json', 'artifact'],
                'content' => <<<'TEXT'
When a user asks to extract, export, report, save, or create a JSON file containing VM hostname, operating system, IP address, vCPU, RAM, disk, interface, filesystem, or virtualization details, use the controlled collect_vm_stats action. If no safe JSON filename is supplied, use vm_stats.json. The result is a private IntelliconOps operation artifact associated with the selected VM and requesting user; never select a remote /tmp path, worker path, public webroot path, storage key, or visibility. Collect only the platform-approved VM facts projection. Never collect credentials, environment variables, arbitrary files, complete hostvars, command history, or user home contents. Require artifact metadata and SHA-256 verification. Do not claim the file was delivered unless IntelliconOps confirms private artifact persistence.
TEXT,
            ],
            [
                'slug' => 'composition-plan-role-grouping',
                'title' => 'Composition plan role grouping standard',
                'category' => 'Composition standard',
                'provider' => null,
                'os_family' => null,
                'tags' => ['workflow', 'composition', 'plan', 'role', 'topology', 'target_role', 'sequence', 'fan_out', 'join', 'aggregate', 'diagram', 'flow'],
                'content' => <<<'TEXT'
Every step in a multi-node composition plan must declare a target_role matching a key in the plan's target_roles. This is what groups steps into per-role columns (Database, Web, Redis, Load balancer, and so on) in the plan flow diagram and keeps the plan reviewable. Number steps with a 0-based contiguous sequence so they read in execution order. Mark steps that run once per node with fan_out: true; join downstream steps to their upstream fan-out steps with join_on; and wire cross-step arrays with aggregate_inputs using {{ steps.<fanout_key>.outputs[*].<field> }}. Omit target_role only for verification steps that run on the run-selected VM, which render under the Verification group. Complete role assignment is required for every topology step; do not leave steps unassigned.
TEXT,
            ],
        ];

        foreach ($sources as $source) {
            $checksum = hash('sha256', $source['content']);
            $existing = AutomationKnowledgeSource::withTrashed()->where('slug', $source['slug'])->first();
            // Preserve original approval provenance for unchanged content so
            // re-seeding does not rewrite approved_at or create revision churn.
            $approvedAt = ($existing && $existing->checksum === $checksum && $existing->approved_at)
                ? $existing->approved_at
                : now();

            AutomationKnowledgeSource::updateOrCreate(['slug' => $source['slug']], [
                ...$source,
                'checksum' => $checksum,
                'is_approved' => true,
                'created_by' => $administrator->id,
                'approved_by' => $administrator->id,
                'approved_at' => $approvedAt,
            ]);
        }
    }
}
