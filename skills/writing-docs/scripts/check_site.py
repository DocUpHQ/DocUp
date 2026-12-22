#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
"""Check a built documentation site for links, anchors and images that go nowhere.

Every generator has a strict mode, and most of them miss something: a link to a
heading that was renamed, or any broken link at all. This reads the HTML that a
reader would get, so it works the same for every generator.

Usage:
    python3 check_site.py OUTPUT_DIR [--base en/latest] [--json]

--base is the path the site was built to be served from, if that is not "/". Leave
out the leading slash: Git Bash on Windows would turn /en/latest into a file path.

It reports, for each page:
    error    a link, script, style sheet or image whose file is not in the site
    error    a link to a heading that is not on the page it names
    error    a link from the root of the server that leaves the base path
    warning  an image with no alt attribute
    warning  a page with no title, or with no single top-level heading

Exit status: 0 with no errors, 1 with errors, 2 if the directory holds no site.
It reads files only, changes nothing, never uses the network, and needs nothing
but Python 3.8 or later.
"""

from __future__ import annotations

import argparse
import json
import posixpath
import re
import sys
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote, urlsplit

# What a page loads or links to, by element.
REFERENCES = {"a": "href", "link": "href", "area": "href", "script": "src", "img": "src",
              "source": "src", "iframe": "src", "video": "src", "audio": "src"}
# <link> elements that name an address for machines rather than load a file.
SKIP_REL = {"canonical", "alternate", "edit", "preconnect", "dns-prefetch", "sitemap", "search"}
# Pages a generator writes for itself, which nobody reads as a page.
OWN_PAGES = {"404.html", "genindex.html", "print.html", "search.html", "toc.html"}
SCHEME = re.compile(r"^[a-zA-Z][a-zA-Z0-9+.-]*:|^//")


class Page(HTMLParser):
    """The references, anchors, title and headings of one HTML file."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.references: list[tuple[int, str, str]] = []
        self.anchors: set[str] = set()
        self.no_alt: list[tuple[int, str]] = []
        self.h1 = 0
        self.h1_in_main = 0
        self.main = 0
        self.title = ""
        self.redirect = False
        self._in_title = False

    def handle_starttag(self, tag, attrs):
        a = {k: v or "" for k, v in attrs}
        for key in ("id", "name"):
            if a.get(key) and (key == "id" or tag == "a"):
                self.anchors.add(a[key])
        if tag == "main" or a.get("role") == "main":
            self.main += 1
        if tag == "h1":
            self.h1 += 1
            self.h1_in_main += 1 if self.main else 0
        elif tag == "title" and not self.title:
            self._in_title = True
        elif tag == "meta" and a.get("http-equiv", "").lower() == "refresh":
            self.redirect = True
        elif tag == "img" and "alt" not in dict(attrs):
            self.no_alt.append((self.getpos()[0], a.get("src", "")))
        attribute = REFERENCES.get(tag)
        if attribute and a.get(attribute):
            if tag == "link" and SKIP_REL & set(a.get("rel", "").lower().split()):
                return
            self.references.append((self.getpos()[0], tag, a[attribute].strip()))

    def handle_data(self, data):
        if self._in_title:
            self.title += data

    def handle_endtag(self, tag):
        if tag == "title":
            self._in_title = False


def find(files: set[str], path: str) -> str | None:
    """The file a server would answer `path` with, or None. `path` is relative to the site's root."""
    path = posixpath.normpath(path) if path not in ("", "/") else ""
    path = "" if path == "." else path.strip("/")
    for candidate in (path, f"{path}/index.html".lstrip("/"), f"{path}.html"):
        if candidate in files:
            return candidate
    return None


def check(root: Path, base: str) -> dict:
    files = {p.relative_to(root).as_posix() for p in root.rglob("*") if p.is_file()}
    pages: dict[str, Page] = {}
    for name in sorted(f for f in files if f.endswith((".html", ".htm"))):
        page = Page()
        page.feed((root / name).read_text(encoding="utf-8", errors="replace"))
        page.close()
        pages[name] = page

    findings: list[dict] = []

    def add(severity, name, line, message):
        findings.append(dict(severity=severity, page=name, line=line, message=message))

    checked = 0
    for name, page in pages.items():
        for line, tag, reference in page.references:
            if SCHEME.match(reference):
                continue
            url = urlsplit(reference)
            path, anchor = unquote(url.path), unquote(url.fragment)
            checked += 1
            if path.startswith("/"):
                if not (path + "/").startswith(base):
                    add("error", name, line, f"<{tag}> {reference} is outside {base}, where the site is served from")
                    continue
                target = find(files, path[len(base):])
            elif path:
                target = find(files, posixpath.join(posixpath.dirname(name), path))
            else:
                target = name
            if target is None:
                add("error", name, line, f"<{tag}> {reference} is not in the site")
            elif anchor and tag == "a" and target in pages and not anchor.startswith(":~:"):
                if anchor not in pages[target].anchors and anchor != "top":
                    add("error", name, line, f"{reference}: {target} has no heading or element called #{anchor}")
        for line, source in page.no_alt:
            add("warning", name, line, f"image {source} has no alt text")
        plain = name[: -len("/index.html")] + ".html" if name.endswith("/index.html") else name
        if not page.redirect and posixpath.basename(plain) not in OWN_PAGES:
            if not page.title.strip():
                add("warning", name, 1, "the page has no title")
            # A theme may put the site's name in a heading of its own, outside the page's content.
            headings = page.h1_in_main if page.h1_in_main else page.h1
            if headings != 1:
                add("warning", name, 1, f"the page has {headings} top-level headings, and needs exactly one")
    return dict(pages=len(pages), references=checked, findings=findings)


def main() -> int:
    try:
        sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    except (AttributeError, ValueError):
        pass
    parser = argparse.ArgumentParser(description="Check a built documentation site for links that go nowhere.")
    parser.add_argument("directory", help="the generator's output directory")
    parser.add_argument("--base", default="/", help='the path the site is served from; default "/"')
    parser.add_argument("--json", action="store_true", help="print the result as JSON")
    options = parser.parse_args()
    root = Path(options.directory)
    if not (root / "index.html").is_file():
        print(f"check_site: {root} has no index.html, so it is not a built site", file=sys.stderr)
        return 2
    base = "/" + options.base.strip("/") + "/" if options.base.strip("/") else "/"
    result = check(root, base)
    errors = [f for f in result["findings"] if f["severity"] == "error"]
    if options.json:
        print(json.dumps(result, indent=1, ensure_ascii=False))
    else:
        for f in result["findings"]:
            print(f"{f['severity']:8s}{f['page']}:{f['line']}  {f['message']}")
        print(f"{result['pages']} pages, {result['references']} references: {len(errors)} errors, "
              f"{len(result['findings']) - len(errors)} warnings")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
