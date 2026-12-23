# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
"""The scripts that come with the documentation skills do what the skills say (SPEC 8.25).

In Python because the scripts are, and outside the PHP suite because DocUp's own
images hold no Python. The `static` job runs it on every pull request:

    python3 -m unittest discover -s tests/Skills
"""

from __future__ import annotations

import contextlib
import importlib.util
import io
import json
import os
import sys
import tarfile
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from unittest import mock

SKILLS = Path(__file__).resolve().parents[2] / "skills"


def load(path: str):
    spec = importlib.util.spec_from_file_location(Path(path).stem, SKILLS / path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


check_docs = load("writing-docs/scripts/check_docs.py")
check_site = load("writing-docs/scripts/check_site.py")
publish = load("publishing-to-docup/scripts/publish.py")


def run(module, *arguments: str) -> tuple[int, str, str]:
    out, err = io.StringIO(), io.StringIO()
    with mock.patch.object(sys, "argv", ["script", *arguments]), contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
        status = module.main()
    return status, out.getvalue(), err.getvalue()


def write(root: Path, files: dict[str, str]) -> Path:
    for name, text in files.items():
        (root / name).parent.mkdir(parents=True, exist_ok=True)
        (root / name).write_text(text, encoding="utf-8")
    return root


class CheckDocs(unittest.TestCase):
    BAD = {
        "markdown": "# Using The Powerful Export\n\nSimply click on [here](x.md), e.g. to export <name>!\n\n### Skipped\n\n![](x.png)\n",
        "rst": "Using The Powerful Export\n=========================\n\nSimply click on `here <x>`_, e.g. to export!\n\n.. image:: x.png\n",
        "asciidoc": "= Using The Powerful Export\n\nSimply click on xref:x.adoc[here], e.g. to export!\n\nimage::x.png[]\n",
    }

    def rules(self, text: str, language: str) -> set[str]:
        return {f["rule"] for f in check_docs.examine(text, language, "technical")["findings"]}

    def test_it_finds_the_same_faults_in_every_language(self):
        common = {"heading", "belittles", "control", "abbreviation", "exclamation", "link", "image"}
        for language, text in self.BAD.items():
            with self.subTest(language=language):
                self.assertLessEqual(common, self.rules(text, language))
        self.assertIn("vanishes", self.rules(self.BAD["markdown"], "markdown"))

    def test_code_is_not_prose(self):
        for language, text in {
            "markdown": "# Title\n\nUse `simply <name>`.\n\n```bash\nsimply just <name>!\n```\n",
            "rst": "Title\n=====\n\nUse ``simply``.\n\n.. code-block:: bash\n\n   simply just!\n",
            "asciidoc": "= Title\n\nUse `simply`.\n\n----\nsimply just!\n----\n",
        }.items():
            with self.subTest(language=language):
                self.assertEqual(set(), self.rules(text, language))

    def test_a_backtick_callout_closes_and_the_prose_after_it_is_read(self):
        # RM-775, B75-5: the bare fence closing a MyST callout was read as opening
        # a code block, so every word after the note went unread.
        page = "# Title\n\n```{note}\nA note.\n```\n\nSimply click [here](x.md); it is very easy to utilise.\n"
        result = check_docs.examine(page, "markdown", "technical")
        self.assertEqual(0, result["code_blocks"])
        self.assertLessEqual({"belittles", "link"}, {f["rule"] for f in result["findings"]})

    def test_one_page_measures_the_same_in_every_language(self):
        pages = {
            "markdown": "mkdocs-docs/assets/starter/docs/{}.md",
            "myst": "sphinx-docs/assets/starter/docs/{}.md",
            "mdx": "docusaurus-docs/assets/starter/docs/{}.md",
            "rst": "sphinx-docs/assets/starter-rst/docs/{}.rst",
            "asciidoc": "antora-docs/assets/starter/docs/modules/ROOT/pages/{}.adoc",
        }
        for page in ("restore-a-file", "troubleshoot", "ferry-sync"):
            measured = {}
            for name, pattern in pages.items():
                path = SKILLS / pattern.format(page)
                result = check_docs.examine(path.read_text(encoding="utf-8"), check_docs.TYPES[path.suffix], "technical")
                measured[name] = {k: result[k] for k in ("words", "headings", "code_blocks", "callouts")}
            with self.subTest(page=page):
                self.assertEqual(1, len({json.dumps(m) for m in measured.values()}), measured)

    def test_the_starter_sites_have_nothing_to_find(self):
        starters = sorted(SKILLS.glob("*/assets/starter*"))
        self.assertGreaterEqual(len(starters), 8)
        for starter in starters:
            for page in check_docs.pages_in(str(starter)):
                with self.subTest(page=page.as_posix()):
                    result = check_docs.examine(page.read_text(encoding="utf-8"), check_docs.TYPES[page.suffix], "technical")
                    self.assertEqual([], result["findings"])

    def test_a_page_it_cannot_read_is_an_error(self):
        self.assertEqual(2, run(check_docs, "no-such-page.md")[0])


class CheckSite(unittest.TestCase):
    PAGE = "<!doctype html><title>T</title><main><h1 id=top>T</h1>{}</main>"

    def findings(self, body: str, base: str = "/", more: dict[str, str] | None = None) -> list[str]:
        with tempfile.TemporaryDirectory() as directory:
            root = write(Path(directory), {"index.html": self.PAGE.format(body), "guide/index.html": self.PAGE.format("<h2 id=set-up>S</h2>"),
                                           "about.html": self.PAGE.format(""), "a.css": "", **(more or {})})
            return [f["message"] for f in check_site.check(root, base)["findings"]]

    def test_a_sound_site_has_no_findings(self):
        self.assertEqual([], self.findings('<a href="guide/#set-up">g</a><a href="about">a</a><a href="#top">t</a>'
                                           '<a href="https://example.com/x">e</a><img src="a.css" alt="A">'))

    def test_it_finds_what_goes_nowhere(self):
        for body, words in {
            '<a href="gone/">x</a>': "is not in the site",
            '<a href="guide/#gone">x</a>': "has no heading or element called #gone",
            '<img src="gone.png" alt="x">': "is not in the site",
            '<img src="a.css">': "has no alt text",
        }.items():
            with self.subTest(body=body):
                found = self.findings(body)
                self.assertEqual(1, len(found), found)
                self.assertIn(words, found[0])

    def test_it_finds_a_site_built_for_another_address(self):
        self.assertIn("outside /en/latest/", self.findings('<script src="/a.js"></script>', "/en/latest/")[0])
        self.assertEqual([], self.findings('<link rel="stylesheet" href="/en/latest/a.css">', "/en/latest/"))

    def test_its_exit_status_says_what_it_found(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(2, run(check_site, directory)[0])
            write(Path(directory), {"index.html": self.PAGE.format('<a href="gone">x</a>')})
            self.assertEqual(1, run(check_site, directory)[0])
            write(Path(directory), {"index.html": self.PAGE.format("")})
            self.assertEqual(0, run(check_site, directory, "--base", "en/latest")[0])


class Publish(unittest.TestCase):
    def setUp(self):
        self.received: list[dict] = []
        self.answer = (200, {"published": True, "build": {"file_count": 2}})
        case = self

        class Server(BaseHTTPRequestHandler):
            def do_POST(self):
                case.received.append(dict(path=self.path, token=self.headers["Authorization"],
                                          body=self.rfile.read(int(self.headers["Content-Length"]))))
                status, answer = case.answer
                self.send_response(status)
                if status == 302:
                    self.send_header("Location", "/elsewhere")
                self.end_headers()
                self.wfile.write(json.dumps(answer).encode())

            # A followed redirect arrives as a GET (urllib turns a 302 after a POST into
            # one), and is recorded with its token so the test can see it (RM-761, B69-4).
            def do_GET(self):
                case.received.append(dict(path=self.path, token=self.headers["Authorization"], body=b""))
                self.send_response(404)
                self.end_headers()

            def log_message(self, *_):
                pass

        self.server = HTTPServer(("127.0.0.1", 0), Server)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.site = write(Path(directory.name), {"index.html": "<h1>T</h1>", "guide/index.html": "<h1>G</h1>"})

    def publish(self, *more: str, server: str | None = None, token: str = "secret-token"):
        with mock.patch.dict(os.environ, {"DOCUP_TOKEN": token}):
            return run(publish, str(self.site), "--project", "handbook", "--server",
                       server or f"http://127.0.0.1:{self.server.server_port}", *more)

    def test_it_sends_the_site_as_docup_expects_it(self):
        status, out, _ = self.publish()
        self.assertEqual(0, status)
        self.assertIn("Published 2 files", out)
        request = self.received[0]
        self.assertEqual("/api/v3/projects/handbook/versions/latest/uploads", request["path"])
        self.assertEqual("Bearer secret-token", request["token"])
        archive = request["body"].split(b"\r\n\r\n", 1)[1].rsplit(b"\r\n--", 1)[0]
        with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
            self.assertEqual(["html/guide/index.html", "html/index.html"], sorted(tar.getnames()))
            self.assertEqual({("", 0)}, {(m.uname, m.uid) for m in tar.getmembers()})

    def test_a_refusal_is_reported_and_never_shows_the_token(self):
        self.answer = (422, {"error": "contract.symlink_rejected", "message": "No links."})
        status, out, err = self.publish()
        self.assertEqual(1, status)
        self.assertIn("contract.symlink_rejected", err)
        self.assertNotIn("secret-token", out + err)

    def test_a_redirect_is_not_followed_with_the_token(self):
        self.answer = (302, {})
        self.assertEqual(1, self.publish()[0])
        self.assertEqual(["/api/v3/projects/handbook/versions/latest/uploads"], [r["path"] for r in self.received])

    def test_nothing_is_sent_when_something_is_wrong(self):
        for name, arguments in {
            "a server without https": dict(server="http://docs-admin.example.com"),
            "no token": dict(token=""),
        }.items():
            with self.subTest(name):
                self.assertEqual(2, self.publish(**arguments)[0])
        write(self.site, {"index.html": '<link rel="stylesheet" href="/assets/a.css"><h1>T</h1>'})
        status, _, err = self.publish()
        self.assertEqual(2, status)
        self.assertIn("built for another address", err)
        self.assertEqual([], self.received)
        self.assertEqual(0, self.publish("--at-root")[0])

    def test_a_dry_run_sends_nothing(self):
        self.assertEqual(0, self.publish("--dry-run", token="")[0])
        self.assertEqual([], self.received)


if __name__ == "__main__":
    unittest.main()
