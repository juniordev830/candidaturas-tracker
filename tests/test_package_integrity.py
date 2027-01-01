"""Packaging checks independent of PHP, using synthetic disposable checkouts."""
import os
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = runpy.run_path(str(ROOT / "scripts/package_cli.py"))
LIMIT = 2_000_000


class IntegrityTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.folder = Path(self.tmp.name)
        self.checkout = self.folder / "checkout"
        for name in PACKAGE["FILES"]:
            path = self.checkout / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes((ROOT / name).read_bytes())
        self.output = self.folder / "package.zip"

    def test_oversize_rejected(self):
        (self.checkout / "main.php").write_bytes(b"x" * (LIMIT + 1))
        with self.assertRaises(ValueError):
            PACKAGE["package"](self.checkout, self.output)
        self.assertFalse(self.output.exists())

    def test_exact_limit_accepted(self):
        (self.checkout / "main.php").write_bytes(b"x" * LIMIT)
        PACKAGE["package"](self.checkout, self.output)
        with zipfile.ZipFile(self.output) as archive:
            self.assertIsNone(archive.testzip())
            self.assertEqual(len(archive.read("main.php")), LIMIT)

    def test_change_to_previously_read_source_rejected(self):
        first = self.checkout / PACKAGE["FILES"][0]
        old_open = os.open
        def intercept(path, *args, **kwargs):
            if path == self.checkout / PACKAGE["FILES"][1]:
                first.write_bytes(b"changed while packaging")
            return old_open(path, *args, **kwargs)
        with patch.object(os, "open", side_effect=intercept):
            with self.assertRaises(ValueError):
                PACKAGE["package"](self.checkout, self.output)
        self.assertFalse(self.output.exists())
        self.assertFalse(list(self.folder.glob(".tracker-cli-*")))

    def test_reproducible_and_existing_destination_preserved(self):
        other = self.folder / "other.zip"
        PACKAGE["package"](self.checkout, self.output)
        PACKAGE["package"](self.checkout, other)
        before = self.output.read_bytes()
        self.assertEqual(before, other.read_bytes())
        with self.assertRaises(FileExistsError):
            PACKAGE["package"](self.checkout, self.output)
        self.assertEqual(self.output.read_bytes(), before)
        self.assertFalse(list(self.folder.glob(".tracker-cli-*")))


if __name__ == "__main__":
    unittest.main()
