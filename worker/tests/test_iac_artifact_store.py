import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.artifact_store import ArtifactStore


class ArtifactStoreTest(unittest.TestCase):
    def test_artifact_is_encrypted_and_bound_to_reference(self) -> None:
        with TemporaryDirectory() as directory:
            destination = Path(directory) / "tfplan.enc"
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            reference = "iac-artifact://tenant/deployment/runs/run/tfplan.enc"

            store.encrypt(b"sensitive-plan-content", destination, reference)

            self.assertNotIn(b"sensitive-plan-content", destination.read_bytes())
            self.assertEqual(b"sensitive-plan-content", store.decrypt(destination, reference))
            with self.assertRaises(Exception):
                store.decrypt(destination, reference + "-tampered")


if __name__ == "__main__":
    unittest.main()
