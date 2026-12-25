"""Build/extract the offline CLI and exercise a disposable JSON catalog."""
import fcntl
import hashlib
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP", "php")
EXPECTED = {"VERSION.txt", "SHA256SUMS", "CHANGELOG.md", "docs/INSTALACAO-CLI.md",
            "docs/FORMATO-DO-CATALOGO.md", "cli/tracker.php", "src/Applications.php",
            "src/Storage.php", "src/CsvExporter.php", "README.md", "main.php"}

class PackageTests(unittest.TestCase):
    def test_release_and_recovery(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            def package(target):
                return subprocess.run([sys.executable, str(ROOT / "scripts/package_cli.py"), str(target)],
                                      capture_output=True)
            one, two = folder / "one.zip", folder / "two.zip"
            self.assertEqual(package(one).returncode, 0)
            self.assertEqual(package(two).returncode, 0)
            self.assertEqual(one.read_bytes(), two.read_bytes())
            before = one.read_bytes()
            self.assertNotEqual(package(one).returncode, 0)
            self.assertEqual(one.read_bytes(), before)
            app = folder / "app"
            with zipfile.ZipFile(one) as z:
                self.assertIsNone(z.testzip())
                self.assertEqual(set(z.namelist()), EXPECTED)
                z.extractall(app)
            self.assertEqual((app / "VERSION.txt").read_text(), "1.0.2\n")
            self.assertEqual((app / "README.md").read_bytes(), (app / "docs/INSTALACAO-CLI.md").read_bytes())
            for line in (app / "SHA256SUMS").read_text().splitlines():
                digest, name = line.split("  ", 1)
                self.assertEqual(hashlib.sha256((app / name).read_bytes()).hexdigest(), digest)
            data = folder / "data"
            data.mkdir(mode=0o700)
            catalog, backup, restored = [data / name for name in ("catalog.json", "backup.json", "restored.json")]
            def cli(path, *args, ok=True):
                result = subprocess.run([PHP, str(app / "cli/tracker.php"), "--file", str(path), *args],
                                        cwd=folder, capture_output=True, text=True)
                self.assertEqual(result.returncode == 0, ok, result.stderr)
                return result
            cli(catalog, "add", "fixture", "Empresa Fictícia", "Cargo Teste", "2026-12-01",
                "--resume-version", "portfolio-v2")
            cli(catalog, "advance", "fixture", "triagem", "2026-12-02")
            snapshot = catalog.read_bytes()
            result = cli(catalog, "backup", str(backup))
            self.assertNotIn("portfolio-v2", result.stdout + result.stderr)
            self.assertEqual(backup.read_bytes(), snapshot)
            self.assertEqual(backup.stat().st_mode & 0o777, 0o600)
            cli(catalog, "backup", str(catalog), ok=False)
            self.assertEqual(catalog.read_bytes(), snapshot)
            cli(catalog, "backup", str(backup), ok=False)
            self.assertEqual(backup.read_bytes(), snapshot)
            # A concurrent writer holding the shared protocol's exclusive lock
            # must finish before a backup reads its committed replacement.
            waited = data / "waited.json"
            lock = (data / "catalog.json.lock").open("a")
            fcntl.flock(lock, fcntl.LOCK_EX)
            process = subprocess.Popen([PHP, str(app / "cli/tracker.php"), "--file",
                                        str(catalog), "backup", str(waited)],
                                       stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                with self.assertRaises(subprocess.TimeoutExpired):
                    process.wait(timeout=0.15)
                self.assertFalse(waited.exists())
            finally:
                fcntl.flock(lock, fcntl.LOCK_UN)
                lock.close()
                out, err = process.communicate(timeout=10)
            self.assertEqual(process.returncode, 0, err.decode())
            self.assertEqual(waited.read_bytes(), snapshot)
            cli(catalog, "advance", "fixture", "entrevista", "2026-12-03")
            cli(backup, "backup", str(restored))
            self.assertEqual(restored.read_bytes(), snapshot)
            self.assertIn("triagem", cli(restored, "list").stdout)
            self.assertIn("entrevista", cli(catalog, "list").stdout)
            invalid = data / "invalid.json"
            invalid.write_text('{"version":1,"version":1,"applications":[]}')
            rejected = data / "rejected.json"
            cli(invalid, "backup", str(rejected), ok=False)
            self.assertFalse(rejected.exists())
            cli(data / "missing.json", "backup", str(rejected), ok=False)
            self.assertFalse(rejected.exists())
            dangling = data / "dangling.json"
            dangling.symlink_to(rejected)
            cli(backup, "backup", str(dangling), ok=False)
            self.assertTrue(dangling.is_symlink())
            self.assertFalse(rejected.exists())
            self.assertEqual(set(p.relative_to(app).as_posix() for p in app.rglob("*") if p.is_file()), EXPECTED)

if __name__ == "__main__":
    unittest.main()
