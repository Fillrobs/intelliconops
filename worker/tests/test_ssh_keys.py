import os
import stat
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

from intelliconops_worker.ssh_keys import (
    automation_ssh_key_status,
    azure_admin_public_key,
    ensure_automation_ssh_key,
)


class AutomationSshKeyTest(unittest.TestCase):
    def test_generates_persistent_ed25519_pair_and_reports_only_fingerprint(self):
        with TemporaryDirectory() as directory:
            private_key = Path(directory) / "id_ed25519"
            public_key = Path(directory) / "id_ed25519.pub"
            with patch.dict(os.environ, {
                "ANSIBLE_PRIVATE_KEY_FILE": str(private_key),
                "AZURE_ADMIN_SSH_PUBLIC_KEY_FILE": str(public_key),
            }, clear=True):
                status = ensure_automation_ssh_key()

                self.assertTrue(status["configured"])
                self.assertTrue(status["fingerprint"].startswith("SHA256:"))
                self.assertNotIn("private", status)
                self.assertEqual(stat.S_IMODE(private_key.stat().st_mode), 0o600)
                self.assertTrue(azure_admin_public_key().startswith("ssh-ed25519 "))

    @patch.dict(os.environ, {}, clear=True)
    def test_status_is_safe_when_key_path_is_not_configured(self):
        status = automation_ssh_key_status()

        self.assertFalse(status["configured"])
        self.assertIsNone(status["fingerprint"])


if __name__ == "__main__":
    unittest.main()
