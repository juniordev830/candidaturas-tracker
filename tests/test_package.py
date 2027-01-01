"""Build/extract the offline CLI and exercise a disposable JSON catalog."""
import fcntl
import hashlib
import json
import os
import runpy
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
    def test_catalog_alias_cannot_diverge(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            catalog = folder / "catalog.json"
            alias = folder / "alias.json"
            backup = folder / "backup.json"
            def cli(path, *args):
                return subprocess.run([PHP, str(ROOT / "cli/tracker.php"), "--file",
                                       str(path), *args], capture_output=True, text=True)
            added = cli(catalog, "add", "sample", "Empresa Fictícia", "Cargo Teste", "2026-12-01")
            self.assertEqual(added.returncode, 0, added.stderr)
            before = catalog.read_bytes()
            os.link(catalog, alias)
            self.assertEqual(cli(alias, "list").returncode, 0)
            self.assertEqual(cli(alias, "verify").returncode, 0)
            strict = cli(alias, "verify", "--strict-schema")
            self.assertEqual(strict.returncode, 2)
            self.assertEqual(strict.stdout, "")
            self.assertIn("links físicos", strict.stderr)
            self.assertEqual(cli(alias, "backup", str(backup)).returncode, 0)
            self.assertEqual(backup.read_bytes(), before)
            self.assertFalse(backup.samefile(alias))
            for path in (catalog, alias):
                result = cli(path, "remove", "sample", "--simular")
                self.assertEqual(result.returncode, 2, result.stdout)
                self.assertIn("links físicos", result.stderr)
                result = cli(path, "remove", "sample")
                self.assertEqual(result.returncode, 2, result.stdout)
                self.assertEqual(result.stdout, "")
                self.assertNotIn(str(folder), result.stderr)
                self.assertTrue(catalog.samefile(alias))
                self.assertEqual(catalog.read_bytes(), before)
                self.assertEqual(alias.read_bytes(), before)
            self.assertEqual(cli(backup, "remove", "sample").returncode, 0)
            self.assertEqual(catalog.read_bytes(), before)

    def test_catalog_alias_created_during_mutation(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            catalog = folder / "catalog.json"
            alias = folder / "alias.json"
            before = b'{"version":1,"applications":[]}'
            catalog.write_bytes(before)
            result = subprocess.run([PHP, "-r", r"""
require $argv[1];
try {
    GX\Applications\Storage::update(function ($records) use ($argv) {
        if (!link($argv[2], $argv[3])) throw new LogicException('fixture');
        return $records;
    }, $argv[2]);
    exit(0);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage());
    exit(2);
}
""", str(ROOT / "src/Storage.php"), str(catalog), str(alias)],
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
            self.assertIn("links físicos", result.stderr)
            self.assertEqual(catalog.read_bytes(), before)
            self.assertEqual(alias.read_bytes(), before)
            self.assertTrue(catalog.samefile(alias))
            self.assertFalse(list(folder.glob(".gx-app-*")))

    def test_lock_namespace_and_nonempty_sidecar(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            catalog = folder / "catalog.json"
            lock = folder / "catalog.json.lock"
            reserved = folder / "other.json.lock"
            before = b'{"version":1,"applications":[]}'
            catalog.write_bytes(before)
            unrelated = b"SYNTHETIC UNRELATED FILE"
            lock.write_bytes(unrelated)
            lock.chmod(0o640)
            def cli(path, *args):
                return subprocess.run([PHP, str(ROOT / "cli/tracker.php"), "--file",
                                       str(path), *args], capture_output=True, text=True)
            add = ("add", "sample", "Empresa Fictícia", "Cargo Teste", "2026-12-01")
            rejected = folder / "copy.json"
            for path, args in [(catalog, add), (catalog, ("backup", str(rejected)))]:
                result = cli(path, *args)
                self.assertEqual(result.returncode, 2, result.stdout)
                self.assertEqual(result.stdout, "")
                self.assertNotIn(str(folder), result.stderr)
                self.assertEqual(catalog.read_bytes(), before)
                self.assertEqual(lock.read_bytes(), unrelated)
                self.assertEqual(lock.stat().st_mode & 0o777, 0o640)
                self.assertFalse(reserved.exists())
                self.assertFalse(rejected.exists())
            lock.unlink()
            for path, args in [(reserved, add), (catalog, ("backup", str(reserved)))]:
                result = cli(path, *args)
                self.assertEqual(result.returncode, 2, result.stdout)
                self.assertEqual(result.stdout, "")
                self.assertIn("Nome reservado", result.stderr)
                self.assertEqual(catalog.read_bytes(), before)
                self.assertFalse(reserved.exists())

    def test_packager_rejects_linked_source(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            fake = folder / "checkout"
            fake.mkdir()
            original = folder / "synthetic-private.txt"
            original.write_bytes(b"SYNTHETIC_PRIVATE_FIXTURE")
            for name in runpy.run_path(str(ROOT / "scripts/package_cli.py"))["FILES"]:
                target = fake / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes((ROOT / name).read_bytes())
            target = fake / "docs/INSTALACAO-CLI.md"
            target.unlink()
            os.link(original, target)
            output = folder / "blocked.zip"
            packager = runpy.run_path(str(ROOT / "scripts/package_cli.py"))["package"]
            with self.assertRaises(ValueError):
                packager(fake, output)
            self.assertFalse(output.exists())
            self.assertEqual(original.read_bytes(), b"SYNTHETIC_PRIVATE_FIXTURE")

    def check_legacy_private_export(self, entrypoint, folder):
        source = folder / "synthetic.json"
        source.write_text('{"id":"sample","etapa":"enviada","curriculo":"cv-fixture.pdf"}')
        before = source.read_bytes()
        def transition(input_path, output_path):
            return subprocess.run([PHP, str(entrypoint), str(input_path), "triagem",
                                   "2026-12-02", str(output_path)],
                                  capture_output=True, text=True, umask=0o022)
        destination = folder / "result.json"
        result = transition(source, destination)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(destination.stat().st_mode & 0o777, 0o600)
        expected = destination.read_bytes()
        self.assertIn(b'"etapa": "triagem"', expected)
        self.assertIn(b'cv-fixture.pdf', expected)
        self.assertEqual(source.read_bytes(), before)
        for invalid in (destination, source, folder / "catalog.json.lock"):
            blocked = transition(source, invalid)
            self.assertEqual(blocked.returncode, 2)
            self.assertEqual(blocked.stdout, "")
            self.assertNotIn(str(folder), blocked.stderr)
        self.assertEqual(destination.read_bytes(), expected)
        self.assertEqual(source.read_bytes(), before)
        self.assertFalse((folder / "catalog.json.lock").exists())
        linked = folder / "link.json"
        linked.symlink_to(source)
        denied = folder / "denied.json"
        blocked = transition(linked, denied)
        self.assertEqual(blocked.returncode, 2)
        self.assertFalse(denied.exists())
        oversized = folder / "large.json"
        oversized.write_bytes(before + b" " * 1_000_001)
        blocked = transition(oversized, denied)
        self.assertEqual(blocked.returncode, 2)
        self.assertFalse(denied.exists())
        self.assertFalse(list(folder.glob(".gx-legacy-*")))
        race = folder / "race.json"
        processes = [subprocess.Popen([PHP, str(entrypoint), str(source), "triagem",
                                      "2026-12-02", str(race)], stdout=subprocess.PIPE,
                                     stderr=subprocess.PIPE, umask=0o022) for _ in range(8)]
        for process in processes:
            process.communicate(timeout=10)
        self.assertEqual(sorted(process.returncode for process in processes), [0] + [2] * 7)
        self.assertEqual(race.read_bytes(), expected)
        self.assertEqual(race.stat().st_mode & 0o777, 0o600)
        self.assertEqual(source.read_bytes(), before)
        self.assertFalse(list(folder.glob(".gx-legacy-*")))

    def test_legacy_private_export(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.check_legacy_private_export(ROOT / "main.php", Path(tmp))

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
            legacy = folder / "legacy"
            legacy.mkdir(mode=0o700)
            self.check_legacy_private_export(app / "main.php", legacy)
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
            summary = cli(catalog, "overdue-summary", "2026-12-16", "14")
            self.assertEqual(json.loads(summary.stdout), {"date": "2026-12-16", "total": 1,
                                                         "por_etapa": {"triagem": 1}})
            self.assertEqual(catalog.read_bytes(), snapshot)
            period = cli(catalog, "summary-period", "2026-12-01", "2026-12-01")
            self.assertEqual(json.loads(period.stdout)["por_etapa"]["triagem"], 1)
            self.assertNotIn("fixture", period.stdout)
            self.assertEqual(json.loads(cli(catalog, "summary-period", "2026-12-02", "2026-12-31").stdout)["total"], 0)
            invalid = cli(catalog, "summary-period", "2026-12-02", "2026-12-01", ok=False)
            self.assertEqual((invalid.returncode, invalid.stdout), (2, ""))
            self.assertEqual(catalog.read_bytes(), snapshot)
            historic = cli(catalog, "summary-as-of", "2026-12-01")
            self.assertEqual(json.loads(historic.stdout)["por_etapa"]["enviada"], 1)
            self.assertNotIn("fixture", historic.stdout)
            self.assertEqual(json.loads(cli(catalog, "summary-as-of", "2026-12-02").stdout)["por_etapa"]["triagem"], 1)
            self.assertEqual(catalog.read_bytes(), snapshot)
            for report in ("list", "summary", "csv"):
                for query in ("\t", "\n", "PRIVATE-FIXTURE\r", "\u2028"):
                    invalid = cli(catalog, report, "all", query, ok=False)
                    self.assertEqual(invalid.returncode, 2)
                    self.assertEqual(invalid.stdout, "")
                    self.assertNotIn("PRIVATE-FIXTURE", invalid.stderr)
                    self.assertEqual(catalog.read_bytes(), snapshot)
            for label in ("\u200b", "PRIVATE-FIXTURE\u202e", "PRIVATE-FIXTURE\u2028"):
                invalid = cli(catalog, "add", "bad", label, "Cargo", "2026-12-01", ok=False)
                self.assertEqual((invalid.returncode, invalid.stdout), (2, ""))
                self.assertNotIn("PRIVATE-FIXTURE", invalid.stderr)
                self.assertEqual(catalog.read_bytes(), snapshot)
            preview_catalog = data / "preview.json"
            preview_catalog.write_bytes(snapshot)
            entries = set(data.iterdir())
            for mode in ((), ("--strict-schema",)):
                verified = cli(preview_catalog, "verify", *mode)
                self.assertEqual(verified.stdout, "Catálogo válido.\n")
                self.assertEqual(verified.stderr, "")
                self.assertEqual(preview_catalog.read_bytes(), snapshot)
                self.assertEqual(set(data.iterdir()), entries)
                missing = cli(data / "missing.json", "verify", *mode, ok=False)
                self.assertEqual(missing.returncode, 2)
                self.assertEqual(missing.stdout, "")
                self.assertEqual(set(data.iterdir()), entries)
            result = cli(preview_catalog, "remove", "fixture", "--simular")
            self.assertEqual(result.stdout,
                             "Simulação: 1 candidatura seria excluída; catálogo não alterado.\n")
            self.assertEqual(result.stderr, "")
            invalid = cli(preview_catalog, "remove", "absent", "--simular", ok=False)
            self.assertEqual(invalid.returncode, 2)
            self.assertEqual(invalid.stdout, "")
            self.assertEqual(preview_catalog.read_bytes(), snapshot)
            self.assertEqual(set(data.iterdir()), entries)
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
            alias = data / "alias.json"
            current = catalog.read_bytes()
            os.link(catalog, alias)
            result = cli(alias, "remove", "fixture", ok=False)
            self.assertEqual(result.returncode, 2)
            self.assertIn("links físicos", result.stderr)
            self.assertEqual(catalog.read_bytes(), current)
            self.assertEqual(alias.read_bytes(), current)
            self.assertTrue(alias.samefile(catalog))
            cli(alias, "list")
            independent = data / "independent.json"
            cli(alias, "backup", str(independent))
            self.assertEqual(independent.read_bytes(), current)
            self.assertFalse(independent.samefile(catalog))
            reserved = data / "reserved.json.lock"
            cli(catalog, "backup", str(reserved), ok=False)
            self.assertFalse(reserved.exists())
            # On extraction, an unrelated sidecar must remain untouched.
            unrelated = b"SYNTHETIC UNRELATED"
            sidecar = data / "independent.json.lock"
            sidecar.write_bytes(unrelated)
            sidecar.chmod(0o640)
            self.assertEqual(cli(independent, "remove", "fixture", ok=False).returncode, 2)
            self.assertEqual(independent.read_bytes(), current)
            self.assertEqual(sidecar.read_bytes(), unrelated)
            self.assertEqual(sidecar.stat().st_mode & 0o777, 0o640)
            self.assertEqual(set(p.relative_to(app).as_posix() for p in app.rglob("*") if p.is_file()), EXPECTED)

if __name__ == "__main__":
    unittest.main()
