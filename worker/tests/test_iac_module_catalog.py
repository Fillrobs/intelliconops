import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.module_catalog import ModuleCatalog, ModuleCatalogError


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


if __name__ == "__main__":
    unittest.main()
