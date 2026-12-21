import unittest
from unittest.mock import patch

from intelliconops_worker.main import automation_private_key_path, execute_automation
from intelliconops_worker.models import AutomationRunRequest, AutomationStep


class MockAutomationTests(unittest.TestCase):
    def test_aws_automation_uses_worker_owned_workload_key(self):
        with patch.dict("os.environ", {
            "ANSIBLE_PRIVATE_KEY_FILE": "/workspace/ssh/automation_ed25519",
            "AWS_WORKLOAD_SSH_PRIVATE_KEY_FILE": "/workspace/aws/intelliconops-key.pem",
        }):
            self.assertEqual(
                "/workspace/aws/intelliconops-key.pem",
                automation_private_key_path("aws"),
            )
            self.assertEqual(
                "/workspace/ssh/automation_ed25519",
                automation_private_key_path("azure"),
            )

    def test_mock_ansible_returns_declared_demonstration_outputs(self):
        response = execute_automation(AutomationRunRequest(
            provider="mock",
            host="192.0.2.80",
            remote_user="intelliconops",
            step=AutomationStep(
                key="gather_linux_facts",
                name="Gather Linux facts",
                type="ansible",
                timeout_seconds=60,
                config={
                    "mock_declared_outputs": {
                        "operating_system": "Linux",
                        "package_manager": "apt",
                    },
                },
            ),
        ))

        self.assertEqual("apt", response.declared_outputs["package_manager"])
        self.assertTrue(response.changed)

    def test_mock_health_check_returns_http_and_content_evidence(self):
        response = execute_automation(AutomationRunRequest(
            provider="mock",
            host="192.0.2.80",
            remote_user="intelliconops",
            step=AutomationStep(
                key="verify_website",
                name="Verify website",
                type="health_check",
                timeout_seconds=60,
                config={
                    "path": "/",
                    "port": 80,
                    "expected_status": 200,
                    "expected_content": "Hello World confirmed",
                },
            ),
        ))

        self.assertEqual(200, response.details["http_status"])
        self.assertTrue(response.details["content_confirmed"])
        self.assertEqual("http://192.0.2.80:80/", response.details["url"])


if __name__ == "__main__":
    unittest.main()
