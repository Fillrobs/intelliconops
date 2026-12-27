import unittest
import hashlib
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.module_catalog import ModuleCatalog, ModuleCatalogError, source_manifest


class ModuleCatalogTest(unittest.TestCase):
    def test_reads_only_configuration_from_controlled_module(self) -> None:
        with TemporaryDirectory() as directory:
            module = Path(directory) / "core" / "validation" / "1.0.0"
            module.mkdir(parents=True)
            (module / "main.tf").write_text("terraform {}\n", encoding="utf-8")
            (module / "notes.txt").write_text("not executable", encoding="utf-8")

            files = ModuleCatalog(directory).files("core/validation", "1.0.0")

            self.assertEqual({"main.tf": "terraform {}\n"}, files)

    def test_rejects_path_traversal_and_unknown_modules(self) -> None:
        with TemporaryDirectory() as directory:
            catalog = ModuleCatalog(directory)
            with self.assertRaises(ModuleCatalogError):
                catalog.files("../private", "1.0.0")
            with self.assertRaises(ModuleCatalogError):
                catalog.files("core/missing", "1.0.0")

    def test_attestation_includes_exact_bytes_order_and_dependency_lock(self) -> None:
        with TemporaryDirectory() as directory:
            module = Path(directory) / "aws" / "linux_vm" / "1.0.0"
            module.mkdir(parents=True)
            (module / "main.tf").write_bytes(b"terraform {}\r\n")
            (module / ".terraform.lock.hcl").write_bytes(b"# pinned dependency\n")
            (module / "local.tfstate").write_text("unretained state")
            catalog = ModuleCatalog(directory)
            files = catalog.files("aws/linux_vm", "1.0.0")
            manifest = source_manifest(files)
            expected = hashlib.sha256(b".terraform.lock.hcl\0" + hashlib.sha256(b"# pinned dependency\n").hexdigest().encode() + b"\nmain.tf\0" + hashlib.sha256(b"terraform {}\r\n").hexdigest().encode() + b"\n").hexdigest()
            self.assertEqual(expected, manifest["checksum"])
            self.assertEqual([".terraform.lock.hcl", "main.tf"], [entry["path"] for entry in manifest["files"]])
            self.assertEqual(files, catalog.files("aws/linux_vm", "1.0.0", expected))
            (module / "main.tf").write_bytes(b"terraform {}\n")
            with self.assertRaisesRegex(ModuleCatalogError, "differs from the reviewed checksum"):
                catalog.files("aws/linux_vm", "1.0.0", expected)


if __name__ == "__main__":
    unittest.main()
