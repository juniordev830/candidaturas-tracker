"""Create a deterministic CLI-only candidate ZIP; never include user catalogs."""
import argparse
import hashlib
import os
import stat
from pathlib import Path
import tempfile
import zipfile

FILES = (
    "CHANGELOG.md", "docs/INSTALACAO-CLI.md", "docs/FORMATO-DO-CATALOGO.md",
    "cli/tracker.php", "src/Applications.php", "src/Storage.php", "src/CsvExporter.php",
    "main.php",
)


def package(root: Path, destination: Path) -> None:
    entries = {"VERSION.txt": b"1.0.2\n"}
    for name in FILES:
        path = root / name
        if not path.is_file() or any(p.is_symlink() for p in (path, *path.parents) if root in p.parents):
            raise ValueError("Arquivo de distribuição inválido: " + name)
        flags = os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0)
        flags |= getattr(os, "O_BINARY", 0)
        with os.fdopen(os.open(path, flags), "rb") as source:
            info = os.fstat(source.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                raise ValueError("Arquivo de distribuição não regular ou com links físicos: " + name)
            entries[name] = source.read()
    entries["README.md"] = entries["docs/INSTALACAO-CLI.md"]
    entries["SHA256SUMS"] = "".join(
        f"{hashlib.sha256(data).hexdigest()}  {name}\n" for name, data in sorted(entries.items())
    ).encode("ascii")
    fd, temporary = tempfile.mkstemp(prefix=".tracker-cli-", dir=destination.parent)
    try:
        with os.fdopen(fd, "w+b") as stream:
            with zipfile.ZipFile(stream, "w", compression=zipfile.ZIP_STORED) as archive:
                for name, data in sorted(entries.items()):
                    info = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
                    info.create_system = 3
                    info.external_attr = 0o100644 << 16
                    archive.writestr(info, data)
            stream.flush()
            os.fsync(stream.fileno())
        os.link(temporary, destination)
    finally:
        os.unlink(temporary)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    try:
        package(Path(__file__).resolve().parents[1], args.output)
    except (OSError, ValueError) as error:
        parser.exit(1, f"Pacote não criado: {error}\n")
