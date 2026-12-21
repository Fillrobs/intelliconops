<?php

namespace Database\Seeders;

use App\Models\ProviderType;
use Illuminate\Database\Seeder;

class ProviderTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [
                'key' => 'hyperv',
                'name' => 'Microsoft Hyper-V',
                'category' => 'virtualisation',
                'description' => 'Windows Hyper-V via the IntelliconOps Hyper-V Agent.',
                'icon' => 'bi-windows',
                'driver' => 'hyperv',
                'status' => 'beta',
                'sort_order' => 10,
                'capabilities' => [
                    'virtual_machines' => true,
                    'networks' => true,
                    'storage' => true,
                    'images' => true,
                    'snapshots' => true,
                    'containers' => false,
                    'public_ip' => false,
                    'native_rest_api' => false,
                    'agent_required' => true,
                ],
            ],
            [
                'key' => 'proxmox',
                'name' => 'Proxmox VE',
                'category' => 'virtualisation',
                'description' => 'Proxmox Virtual Environment REST API — VMs and LXC containers.',
                'icon' => 'bi-hdd-rack',
                'driver' => 'proxmox',
                'status' => 'planned',
                'sort_order' => 20,
                'capabilities' => [
                    'virtual_machines' => true,
                    'networks' => true,
                    'storage' => true,
                    'images' => true,
                    'snapshots' => true,
                    'containers' => true,
                    'public_ip' => false,
                    'native_rest_api' => true,
                    'agent_required' => false,
                ],
            ],
            [
                'key' => 'vmware',
                'name' => 'VMware vSphere',
                'category' => 'virtualisation',
                'description' => 'VMware vCenter and ESXi via the vSphere API.',
                'icon' => 'bi-cpu',
                'driver' => 'vmware',
                'status' => 'planned',
                'sort_order' => 30,
                'capabilities' => [
                    'virtual_machines' => true,
                    'networks' => true,
                    'storage' => true,
                    'images' => true,
                    'snapshots' => true,
                    'containers' => false,
                    'public_ip' => false,
                    'native_rest_api' => true,
                    'agent_required' => false,
                ],
            ],
            [
                'key' => 'nutanix',
                'name' => 'Nutanix AHV',
                'category' => 'virtualisation',
                'description' => 'Nutanix Acropolis Hypervisor via Prism Central.',
                'icon' => 'bi-hdd-network',
                'driver' => 'nutanix',
                'status' => 'planned',
                'sort_order' => 40,
                'capabilities' => [
                    'virtual_machines' => true,
                    'networks' => true,
                    'storage' => true,
                    'images' => true,
                    'snapshots' => true,
                    'containers' => false,
                    'public_ip' => false,
                    'native_rest_api' => true,
                    'agent_required' => false,
                ],
            ],
            [
                'key' => 'openstack',
                'name' => 'OpenStack',
                'category' => 'private_cloud',
                'description' => 'OpenStack Nova, Neutron, Glance, Cinder and Keystone.',
                'icon' => 'bi-stack',
                'driver' => 'openstack',
                'status' => 'planned',
                'sort_order' => 50,
                'capabilities' => [
                    'virtual_machines' => true,
                    'networks' => true,
                    'storage' => true,
                    'images' => true,
                    'snapshots' => true,
                    'containers' => false,
                    'public_ip' => true,
                    'native_rest_api' => true,
                    'agent_required' => false,
                ],
            ],
        ];

        foreach ($types as $type) {
            ProviderType::updateOrCreate(['key' => $type['key']], $type);
        }
    }
}
