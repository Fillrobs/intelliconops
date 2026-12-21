import json
import unittest

from intelliconops_worker.iac.state_parser import StateParser


class StateParserTest(unittest.TestCase):
    def test_projects_inventory_and_removes_sensitive_values(self) -> None:
        payload = {
            "values": {
                "root_module": {
                    "resources": [
                        {
                            "address": "terraform_data.phase5",
                            "type": "terraform_data",
                            "provider_name": "terraform.io/builtin/terraform",
                            "values": {
                                "id": "safe-id",
                                "name": "phase5",
                                "input": "must-never-appear",
                                "password": "also-secret",
                            },
                            "sensitive_values": {"password": True},
                        }
                    ]
                }
            }
        }

        resources = StateParser().parse_resources(payload, "mock")

        self.assertEqual("safe-id", resources[0]["external_id"])
        self.assertEqual("terraform", resources[0]["provider_name"])
        self.assertTrue(resources[0]["sensitive_attributes_removed"])
        self.assertNotIn("must-never-appear", json.dumps(resources))
        self.assertNotIn("also-secret", json.dumps(resources))

    def test_outputs_require_safe_name_and_non_sensitive_marker(self) -> None:
        payload = {
            "resource_id": {"sensitive": False, "value": "safe-id"},
            "password": {"sensitive": False, "value": "not-allowed"},
            "public_ip": {"sensitive": True, "value": "192.0.2.10"},
        }

        self.assertEqual({"resource_id": "safe-id"}, StateParser().parse_outputs(payload))

    def test_projects_non_sensitive_aws_inventory_fields(self) -> None:
        payload = {"values": {"root_module": {"resources": [{
            "address": "aws_instance.linux_vm",
            "type": "aws_instance",
            "provider_name": "registry.opentofu.org/hashicorp/aws",
            "values": {
                "id": "i-0123456789abcdef0",
                "ami": "ami-0123456789abcdef0",
                "instance_type": "t4g.micro",
                "subnet_id": "subnet-0123456789abcdef0",
                "vpc_security_group_ids": ["sg-0123456789abcdef0"],
                "private_ip": "10.0.1.20",
                "user_data": "must-never-appear",
            },
            "sensitive_values": {},
        }]}}}

        resource = StateParser().parse_resources(payload, "aws")[0]

        self.assertEqual("i-0123456789abcdef0", resource["external_id"])
        self.assertEqual("t4g.micro", resource["sanitized_attributes"]["instance_type"])
        self.assertNotIn("user_data", resource["sanitized_attributes"])

    def test_excludes_data_source_lookups_from_managed_inventory(self) -> None:
        payload = {"values": {"root_module": {"resources": [{
            "address": "data.aws_subnet.selected", "mode": "data", "type": "aws_subnet",
            "values": {"id": "subnet-0123456789abcdef0"}, "sensitive_values": {},
        }]}}}

        self.assertEqual([], StateParser().parse_resources(payload, "aws"))

    def test_projects_non_sensitive_azure_vm_inventory_fields(self) -> None:
        payload = {"values": {"root_module": {"resources": [{
            "address": "azurerm_linux_virtual_machine.linux_vm", "mode": "managed",
            "type": "azurerm_linux_virtual_machine", "provider_name": "registry.opentofu.org/hashicorp/azurerm",
            "values": {
                "id": "/subscriptions/sub/resourceGroups/rg-production/providers/Microsoft.Compute/virtualMachines/prod-app-01",
                "name": "prod-app-01", "location": "uksouth", "resource_group_name": "rg-production",
                "size": "Standard_B2s", "network_interface_ids": ["/subscriptions/sub/nics/prod-app-01-nic"],
                "admin_password": "must-never-appear",
            },
            "sensitive_values": {"admin_password": True},
        }]}}}

        resource = StateParser().parse_resources(payload, "azure")[0]

        self.assertEqual("Standard_B2s", resource["sanitized_attributes"]["size"])
        self.assertEqual("rg-production", resource["sanitized_attributes"]["resource_group_name"])
        self.assertNotIn("admin_password", resource["sanitized_attributes"])

    def test_projects_non_sensitive_gcp_vm_inventory_fields(self) -> None:
        payload = {"values": {"root_module": {"resources": [{
            "address": "google_compute_instance.linux_vm", "mode": "managed",
            "type": "google_compute_instance", "provider_name": "registry.opentofu.org/hashicorp/google",
            "values": {
                "id": "projects/example-project/zones/europe-west2-a/instances/prod-app-01",
                "name": "prod-app-01", "zone": "europe-west2-a", "project": "example-project",
                "machine_type": "e2-micro", "metadata": {"ssh-keys": "must-never-appear"},
            },
            "sensitive_values": {"metadata": True},
        }]}}}

        resource = StateParser().parse_resources(payload, "gcp")[0]

        self.assertEqual("e2-micro", resource["sanitized_attributes"]["machine_type"])
        self.assertEqual("europe-west2-a", resource["sanitized_attributes"]["zone"])
        self.assertNotIn("metadata", resource["sanitized_attributes"])


if __name__ == "__main__":
    unittest.main()
