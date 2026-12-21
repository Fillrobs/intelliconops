<?php

namespace Database\Seeders;

use App\Models\CommandTemplate;
use Illuminate\Database\Seeder;

class CommandTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            [
                'name' => 'system_info',
                'label' => 'System information',
                'category' => 'Diagnostics',
                'description' => 'Show OS release, kernel version and uptime.',
                'command' => 'cat /etc/os-release; echo "---"; uname -a; echo "---"; uptime',
                'is_approved' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'disk_usage',
                'label' => 'Disk usage',
                'category' => 'Diagnostics',
                'description' => 'Show filesystem disk space usage.',
                'command' => 'df -h',
                'is_approved' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'memory_usage',
                'label' => 'Memory usage',
                'category' => 'Diagnostics',
                'description' => 'Show available and used memory.',
                'command' => 'free -h',
                'is_approved' => true,
                'sort_order' => 3,
            ],
            [
                'name' => 'top_processes',
                'label' => 'Top processes by memory',
                'category' => 'Diagnostics',
                'description' => 'List the top 20 processes sorted by memory usage.',
                'command' => 'ps aux --sort=-%mem | head -20',
                'is_approved' => true,
                'sort_order' => 4,
            ],
            [
                'name' => 'network_info',
                'label' => 'Network configuration',
                'category' => 'Diagnostics',
                'description' => 'Show IP addresses and routing table.',
                'command' => 'ip addr show; echo "---"; ip route show',
                'is_approved' => true,
                'sort_order' => 5,
            ],
            [
                'name' => 'listening_ports',
                'label' => 'Listening ports',
                'category' => 'Diagnostics',
                'description' => 'Show TCP and UDP listening sockets.',
                'command' => 'ss -tulnp',
                'is_approved' => true,
                'sort_order' => 6,
            ],
            [
                'name' => 'apt_updates',
                'label' => 'Available APT updates',
                'category' => 'Updates',
                'description' => 'List available package updates (Debian/Ubuntu).',
                'command' => 'apt list --upgradable 2>/dev/null | head -20',
                'is_approved' => true,
                'sort_order' => 7,
            ],
            [
                'name' => 'yum_updates',
                'label' => 'Available YUM updates',
                'category' => 'Updates',
                'description' => 'List available package updates (RHEL/CentOS).',
                'command' => 'yum check-update 2>/dev/null | head -20',
                'is_approved' => true,
                'sort_order' => 8,
            ],
            [
                'name' => 'service_status',
                'label' => 'Service status',
                'category' => 'Services',
                'description' => 'Check the status of a systemd service.',
                'command' => 'systemctl status {service_name} --no-pager -n 30',
                'parameters' => [
                    'service_name' => [
                        'label' => 'Service name',
                        'type' => 'string',
                        'placeholder' => 'nginx',
                        'required' => true,
                        'pattern' => '^[a-zA-Z][a-zA-Z0-9_.@-]{0,127}$',
                    ],
                ],
                'is_approved' => true,
                'sort_order' => 9,
            ],
            [
                'name' => 'service_logs',
                'label' => 'Recent service logs',
                'category' => 'Services',
                'description' => 'Show the last 50 journal lines for a service.',
                'command' => 'journalctl -u {service_name} --no-pager -n 50',
                'parameters' => [
                    'service_name' => [
                        'label' => 'Service name',
                        'type' => 'string',
                        'placeholder' => 'nginx',
                        'required' => true,
                        'pattern' => '^[a-zA-Z][a-zA-Z0-9_.@-]{0,127}$',
                    ],
                ],
                'is_approved' => true,
                'sort_order' => 10,
            ],
            [
                'name' => 'docker_containers',
                'label' => 'Docker containers',
                'category' => 'Services',
                'description' => 'List all Docker containers and their status.',
                'command' => 'docker ps -a --format "table {{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}"',
                'is_approved' => true,
                'sort_order' => 11,
            ],
            [
                'name' => 'last_logins',
                'label' => 'Recent logins',
                'category' => 'Security',
                'description' => 'Show the last 10 user logins.',
                'command' => 'last -n 10',
                'is_approved' => true,
                'sort_order' => 12,
            ],
            [
                'name' => 'auth_log_tail',
                'label' => 'Recent authentication log',
                'category' => 'Security',
                'description' => 'Show the last 30 lines of the auth log.',
                'command' => 'tail -n 30 /var/log/auth.log 2>/dev/null || tail -n 30 /var/log/secure 2>/dev/null',
                'is_approved' => true,
                'sort_order' => 13,
            ],
            [
                'name' => 'kernel_log_tail',
                'label' => 'Recent kernel messages',
                'category' => 'Diagnostics',
                'description' => 'Show the last 50 kernel ring buffer messages.',
                'command' => 'dmesg -T | tail -n 50',
                'is_approved' => true,
                'sort_order' => 14,
            ],
            [
                'name' => 'cpu_info',
                'label' => 'CPU information',
                'category' => 'Diagnostics',
                'description' => 'Show CPU model and core count.',
                'command' => 'lscpu | grep -E "Model name|CPU\(s\)|Thread|Socket"',
                'is_approved' => true,
                'sort_order' => 15,
            ],
            [
                'name' => 'reboot_vm',
                'label' => 'Reboot VM',
                'category' => 'Actions',
                'description' => 'Schedule an immediate VM reboot.',
                'command' => 'shutdown -r now "Reboot requested via IntelliconOps console"',
                'is_approved' => true,
                'requires_confirmation' => true,
                'sort_order' => 16,
            ],
        ];

        foreach ($templates as $template) {
            CommandTemplate::updateOrCreate(
                ['name' => $template['name']],
                $template
            );
        }
    }
}
