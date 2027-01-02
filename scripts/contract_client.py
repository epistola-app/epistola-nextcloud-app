#!/usr/bin/env python3
"""Puts Epistola's PHP client in lib/Vendor, under a namespace of this app (ADR 0014).

Nextcloud runs all apps in one PHP process. Two apps that ship different versions of
`Epistola\\Client` would get whichever loads first, so this app's copy has a name of its own.

    scripts/contract_client.py           fetch it, unless this version is there already

A new version: change VERSION and SHA256. Check the signature of the new zip first, as the
contract's README describes under "Checking a package".
"""

import hashlib
import io
import re
import shutil
import sys
import urllib.request
import zipfile
from pathlib import Path, PurePosixPath

VERSION = "2.2.0-rc.5"
SHA256 = "b0da0d75234a1a42a6b41b6374b0eda26d71ec64e1d3fd3be6c02640295f328c"
URL = f"https://github.com/epistola-app/epistola-contract/releases/download/v{VERSION}/epistola-client-php-{VERSION}.zip"

TARGET = Path(__file__).resolve().parent.parent / "lib/Vendor/Epistola/Client"
# The client's own source folders. Nextcloud loads a class from one place: lib/, by its namespace.
SOURCES = ("src", "generated")
NAMESPACE = re.compile(rb"(?<![\w\\])(\\?)Epistola\\Client(?=[\\;])")
OURS = rb"\1OCA\\Epistola\\Vendor\\Epistola\\Client"


def main() -> None:
    marker = TARGET / "PACKAGE-SHA256"
    if marker.is_file() and marker.read_text() == SHA256:
        return
    with urllib.request.urlopen(URL, timeout=60) as response:
        package = response.read()
    found = hashlib.sha256(package).hexdigest()
    if found != SHA256:
        sys.exit(f"::error::{URL} has SHA-256 {found}, not {SHA256}")

    shutil.rmtree(TARGET, ignore_errors=True)
    with zipfile.ZipFile(io.BytesIO(package)) as archive:
        for name in archive.namelist():
            path = PurePosixPath(name)
            if name == "LICENSE":
                write(TARGET / name, archive.read(name))
            elif path.parts[0] in SOURCES and path.suffix == ".php":
                source, count = NAMESPACE.subn(OURS, archive.read(name))
                if count == 0:
                    sys.exit(f"::error::{name} has no namespace to rename")
                write(TARGET.joinpath(*path.parts[1:]), source)
    marker.write_text(SHA256)
    print(f"Epistola's PHP client {VERSION} is in {TARGET}")


def write(target: Path, content: bytes) -> None:
    if ".." in target.parts or target.exists():
        sys.exit(f"::error::the package has an unexpected file for {target}")
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(content)


if __name__ == "__main__":
    main()
