#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
"""Publish a built documentation site to one version of a DocUp project.

Usage:
    python3 publish.py [SITE] --server https://docs-admin.example.com --project handbook
                       [--version latest] [--openapi DIRECTORY] [--at-root] [--dry-run]

SITE is the generator's output directory, the one with index.html in it. Leave it out
to publish API references alone, with --openapi. The API token comes from the DOCUP_TOKEN environment variable, or from --token-file, which
holds the token alone or a whole "Authorization: Bearer ..." line. It needs the
project.version.publish capability and no other.

Before it sends anything, it checks for what DocUp refuses, and for a site that was
built for another address, which DocUp would publish and readers would see without
its styles. --at-root says that the project serves this version at the top of its
address. --dry-run checks and sends nothing.

Exit status: 0 when DocUp accepts the site, 1 when DocUp refuses it, 2 when nothing
was sent. It needs nothing but Python 3.8 or later.
"""

from __future__ import annotations

import argparse
import http.client
import json
import os
import re
import sys
import tarfile
import tempfile
import uuid
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import quote, urlsplit

LOCAL = re.compile(r"^(localhost|127\.0\.0\.1|\[?::1\]?|.*\.localhost)$")


class Stop(Exception):
    """A reason to send nothing, in words for the person."""


class Files(HTMLParser):
    """The scripts, style sheets and images that a page loads by an address from the root."""

    def __init__(self) -> None:
        super().__init__()
        self.found: list[str] = []

    def handle_starttag(self, tag, attrs):
        a = {k: v or "" for k, v in attrs}
        value = a.get("src", "") if tag in ("script", "img") else ""
        if tag == "link" and {"stylesheet", "modulepreload", "preload"} & set(a.get("rel", "").split()):
            value = a.get("href", "")
        if value.startswith("/") and not value.startswith("//"):
            self.found.append(value)


def check(site: Path, prefix: str) -> list[Path]:
    """Every file to send, or Stop."""
    if not (site / "index.html").is_file():
        raise Stop(f"{site} has no index.html, so it is not a generator's output directory")
    files = []
    for path in sorted(site.rglob("*")):
        name = path.relative_to(site).as_posix()
        if path.is_symlink():
            raise Stop(f"{name} is a symbolic link, which DocUp refuses: put the file itself there")
        if path.is_file():
            if name.lower().endswith((".html.gz", ".html.br", ".html.zst")):
                raise Stop(f"{name} is compressed HTML, which DocUp refuses: turn that off in the generator")
            files.append(path)
    page = Files()
    page.feed((site / "index.html").read_text(encoding="utf-8", errors="replace"))
    wrong = [value for value in page.found if prefix == "/" and re.match(r"^/[a-z]{2}(-[a-z]+)?/[^/]+/", value, re.I)
             or prefix != "/" and not value.startswith(prefix)]
    if wrong:
        raise Stop(f"the site was built for another address: its first page loads {wrong[0]}, and DocUp serves this "
                   f"version at {prefix}. Build it again with the generator's base address set to {prefix}"
                   + ("" if prefix == "/" else ", or add --at-root if this project serves the version at /"))
    return files


def pack(archive, site: Path, files: list[Path], openapi: Path | None) -> None:
    def plain(info: tarfile.TarInfo) -> tarfile.TarInfo:
        # Who built it and when is nobody's business, and would make two equal sites differ.
        info.uid = info.gid = info.mtime = 0
        info.uname = info.gname = ""
        info.mode = 0o644
        return info

    with tarfile.open(fileobj=archive, mode="w:gz") as tar:
        for path in files:
            tar.add(path, "html/" + path.relative_to(site).as_posix(), recursive=False, filter=plain)
        if openapi:
            for path in sorted(p for p in openapi.rglob("*") if p.is_file()):
                tar.add(path, "openapi/" + path.relative_to(openapi).as_posix(), recursive=False, filter=plain)


def send(server: str, project: str, version: str, token: str, archive) -> tuple[int, dict]:
    url = urlsplit(server if "//" in server else "https://" + server)
    if url.scheme != "https" and not LOCAL.match(url.hostname or ""):
        raise Stop(f"{server} is not https, so the token would travel where others can read it")
    boundary = uuid.uuid4().hex
    head = (f"--{boundary}\r\nContent-Disposition: form-data; name=\"archive\"; filename=\"site.tar.gz\"\r\n"
            "Content-Type: application/gzip\r\n\r\n").encode()
    tail = f"\r\n--{boundary}--\r\n".encode()
    size = archive.seek(0, os.SEEK_END)
    archive.seek(0)

    def body():
        yield head
        while True:
            part = archive.read(1 << 20)
            if not part:
                break
            yield part
        yield tail

    kind = http.client.HTTPSConnection if url.scheme == "https" else http.client.HTTPConnection
    connection = kind(url.hostname, url.port, timeout=600)
    # A redirect is not followed, so the token goes to the address the person gave and no other.
    connection.request("POST", f"{url.path.rstrip('/')}/api/v3/projects/{quote(project)}/versions/{quote(version)}/uploads",
                       body=body(), headers={"Authorization": f"Bearer {token}", "Accept": "application/json",
                                             "Content-Type": f"multipart/form-data; boundary={boundary}",
                                             "Content-Length": str(len(head) + size + len(tail))})
    answer = connection.getresponse()
    text = answer.read().decode("utf-8", "replace")
    try:
        return answer.status, json.loads(text)
    except ValueError:
        return answer.status, {"error": f"HTTP {answer.status}", "message": text[:300] or answer.reason}


def token_from(path: str | None) -> str:
    text = Path(path).read_text(encoding="utf-8") if path else os.environ.get("DOCUP_TOKEN", "")
    token = re.sub(r"^\s*Authorization:\s*Bearer\s+", "", text, flags=re.I).strip()
    if not token or re.search(r"\s", token):
        raise Stop("no token: set DOCUP_TOKEN, or name a file that holds one with --token-file")
    return token


def main() -> int:
    parser = argparse.ArgumentParser(description="Publish a built documentation site to a DocUp project.")
    parser.add_argument("site", nargs="?", help="the generator's output directory")
    parser.add_argument("--server", required=True, help="the dashboard's address")
    parser.add_argument("--project", required=True, help="the project's short name")
    parser.add_argument("--version", default="latest", help="the version to publish; default latest")
    parser.add_argument("--language", default="en", help="the version's language; default en")
    parser.add_argument("--openapi", help="a directory of OpenAPI documents to publish as API references")
    parser.add_argument("--token-file", help="a file that holds the token; default the DOCUP_TOKEN variable")
    parser.add_argument("--at-root", action="store_true", help="the project serves this version at /")
    parser.add_argument("--dry-run", action="store_true", help="check the site and send nothing")
    options = parser.parse_args()
    try:
        site, openapi = Path(options.site or "."), Path(options.openapi) if options.openapi else None
        if openapi and not openapi.is_dir():
            raise Stop(f"{openapi} is not a directory")
        if not options.site and not openapi:
            raise Stop("name the generator's output directory, or give --openapi")
        files = check(site, "/" if options.at_root else f"/{options.language}/{options.version}/") if options.site else []
        token = "" if options.dry_run else token_from(options.token_file)
        with tempfile.TemporaryFile() as archive:
            pack(archive, site, files, openapi)
            size = archive.tell()
            if options.dry_run:
                print(f"Ready: {len(files)} files, {size:,} bytes. Nothing was sent.")
                return 0
            status, answer = send(options.server, options.project, options.version, token, archive)
    except (Stop, OSError, http.client.HTTPException) as error:
        print(f"publish: {error}", file=sys.stderr)
        return 2
    if status >= 300 or "build" not in answer:
        why = answer.get("message") or ("there is no such project or version, or this token cannot see it" if status == 404 else "")
        print(f"publish: DocUp refused it ({status}): {answer.get('error', '')}: {why}", file=sys.stderr)
        return 1
    if answer.get("published"):
        print(f"Published {answer['build'].get('file_count', len(files))} files to {options.project}, version {options.version}.")
    elif answer.get("awaiting_approval"):
        print("DocUp has the site, and publishes it when somebody approves it in the dashboard.")
    elif answer.get("refusal") == "pinned":
        print("DocUp has the site and has not published it: the version is pinned, because somebody rolled it back or withdrew it. "
              "A person has to decide to unpin it: DELETE /api/v3/projects/<project>/versions/<version>/pin.")
    else:
        print("DocUp has the site and has not published it. The version's page in the dashboard says why.")
    for reference in answer.get("api_references") or []:
        print(f"API reference: {json.dumps(reference, ensure_ascii=False)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
