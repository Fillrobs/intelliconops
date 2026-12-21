import json
import stat
import unittest
from pathlib import Path
from unittest.mock import patch

from intelliconops_worker.iac.credential_adapter import CloudCredentialAdapter


class IacCredentialAdapterTest(unittest.TestCase):
    def setUp(self) -> None:
        self.adapter = CloudCredentialAdapter()

    def test_azure_credentials_are_mapped_to_provider_environment(self) -> None:
        credentials = self.adapter.environment_for("azure", {
            "tenant_id": "tenant",
            "subscription_id": "subscription",
            "client_id": "client",
            "client_secret": "very-secret",
        })

        self.assertEqual("tenant", credentials.environment["ARM_TENANT_ID"])
        self.assertEqual("subscription", credentials.environment["ARM_SUBSCRIPTION_ID"])
        self.assertEqual("client", credentials.environment["ARM_CLIENT_ID"])
        self.assertEqual("very-secret", credentials.environment["ARM_CLIENT_SECRET"])
        self.assertEqual(("very-secret",), credentials.sensitive_values)

    def test_gcp_key_is_temporary_private_and_removed_after_use(self) -> None:
        key = json.dumps({
            "type": "service_account",
            "project_id": "example-project",
            "private_key": "private-key-value",
            "client_email": "worker@example-project.iam.gserviceaccount.com",
        })

        with self.adapter.environment_for("gcp", {
            "gcp_project_id": "example-project",
            "gcp_service_account_key": key,
        }) as credentials:
            path = credentials.temporary_files[0]
            self.assertTrue(path.exists())
            self.assertEqual(0o600, stat.S_IMODE(path.stat().st_mode))
            self.assertEqual(str(path), credentials.environment["GOOGLE_APPLICATION_CREDENTIALS"])
            self.assertEqual("example-project", credentials.environment["GOOGLE_PROJECT"])
            self.assertIn("private-key-value", credentials.sensitive_values)

        self.assertFalse(path.exists())

    def test_aws_uses_existing_intelliconops_profile_without_static_keys(self) -> None:
        credentials = self.adapter.environment_for("aws", {"aws_default_region": "eu-west-2"})

        self.assertEqual("intelliconops", credentials.environment["AWS_PROFILE"])
        self.assertEqual("eu-west-2", credentials.environment["AWS_REGION"])
        self.assertNotIn("AWS_SECRET_ACCESS_KEY", credentials.environment)

    @patch("pathlib.Path.is_file", return_value=True)
    def test_aws_uses_isolated_account_roles_anywhere_profile(self, _is_file) -> None:
        role = "arn:aws:iam::123456789012:role/build"
        with self.adapter.environment_for("aws", {
            "aws_role_arn": role,
            "aws_trust_anchor_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
            "aws_profile_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
            "aws_access_key_id": "unrelated-key",
            "aws_secret_access_key": "unrelated-secret",
        }) as credentials:
            config = Path(credentials.environment["AWS_CONFIG_FILE"])
            self.assertIn(role, config.read_text())
            self.assertEqual(0o600, stat.S_IMODE(config.stat().st_mode))
            self.assertEqual("intelliconops", credentials.environment["AWS_PROFILE"])
            self.assertEqual("/dev/null", credentials.environment["AWS_SHARED_CREDENTIALS_FILE"])
            self.assertEqual("true", credentials.environment["AWS_EC2_METADATA_DISABLED"])
            self.assertNotIn("AWS_ACCESS_KEY_ID", credentials.environment)
            self.assertNotIn("AWS_SECRET_ACCESS_KEY", credentials.environment)

        self.assertFalse(config.exists())

    def test_aws_incomplete_roles_anywhere_credentials_do_not_fall_back_to_host_profile(self) -> None:
        with self.assertRaisesRegex(ValueError, "role, trust-anchor, and Roles Anywhere profile"):
            self.adapter.environment_for("aws", {
                "aws_role_arn": "arn:aws:iam::123456789012:role/build",
            })


if __name__ == "__main__":
    unittest.main()
