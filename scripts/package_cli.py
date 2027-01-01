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


MAX_SOURCE_BYTES = 2_000_000


def signature(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_nlink,
            info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def source_info(root: Path, name: str):
    path = root / name
    if any(p.is_symlink() for p in (path, *path.parents) if root in p.parents):
        raise ValueError("Arquivo de distribuição inválido: " + name)
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError("Arquivo de distribuição não regular ou com links físicos: " + name)
    if info.st_size > MAX_SOURCE_BYTES:
        raise ValueError("Arquivo de distribuição excede 2 MB: " + name)
    return signature(info)


def package(root: Path, destination: Path) -> None:
    entries = {"VERSION.txt": b"1.0.2\n"}
    snapshots = {name: source_info(root, name) for name in FILES}
    for name in FILES:
        path = root / name
        flags = os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0)
        flags |= getattr(os, "O_BINARY", 0)
        with os.fdopen(os.open(path, flags), "rb") as source:
            if signature(os.fstat(source.fileno())) != snapshots[name]:
                raise ValueError("Fonte alterada durante empacotamento: " + name)
            data = source.read(MAX_SOURCE_BYTES + 1)
            if len(data) > MAX_SOURCE_BYTES or len(data) != snapshots[name][4]:
                raise ValueError("Tamanho de fonte inválido: " + name)
            if signature(os.fstat(source.fileno())) != snapshots[name]:
                raise ValueError("Fonte alterada durante empacotamento: " + name)
            entries[name] = data
    for name in FILES:
        if source_info(root, name) != snapshots[name]:
            raise ValueError("Fonte alterada durante empacotamento: " + name)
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
        for name in FILES:
            if source_info(root, name) != snapshots[name]:
                raise ValueError("Fonte alterada durante empacotamento: " + name)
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
