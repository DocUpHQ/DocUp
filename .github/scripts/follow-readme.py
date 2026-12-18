# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0

"""Install DocUp by doing what the README says, word for word (SPEC G1, RM-23).

    python3 .github/scripts/follow-readme.py <minutes>

Every command is read out of README.md, from "### 1." to the end of
"### 5. Check it", and run in order, in one directory, as an operator pastes
it. Nothing is written down here a second time: a step the README loses, or
gets wrong, fails this run.

The one command that asks questions is answered at a terminal, as a person
would answer it. Then the script signs in with the account it made, through
the edge, and fails if the whole of it took longer than the README promises.

Two lines are skipped, `git clone` and `cd DocUp`, because the checkout under
test is already here.

A command that says nothing for three minutes is stopped, and the question it
was expected to ask is named. The installer once asked its questions where
nobody could see them, and the first run of this script waited with it until
the job was cancelled.

The password is made for this run and is never printed. The terminal's output
is, and the installer does not echo it.
"""

import fcntl
import os
import pty
import re
import secrets
import select
import signal
import struct
import sys
import termios
import time
import urllib.error
import urllib.parse
import urllib.request

EDGE = "http://127.0.0.1:8080"
HOST = "docup.localhost:8080"
NAME = "Read Me"
EMAIL = "readme@example.com"
SILENCE = 180  # Seconds. The slowest quiet step, the migrations, takes eight.


def commands(text):
    """Each line of each `bash` block in the install steps."""
    start = text.index("\n### 1. ")
    steps = text[start : text.index("\n### 6. ", start)]
    lines = []

    for block in re.findall(r"^```bash\n(.*?)^```", steps, re.S | re.M):
        lines += [line for line in block.splitlines() if line.strip()]

    return [line for line in lines if not re.match(r"(git clone|cd) ", line)]


def run(command, answers):
    """Run one line at a terminal, answering each question once, in order."""
    pid, terminal = pty.fork()

    if pid == 0:
        os.execvp("bash", ["bash", "-c", command])

    # A terminal made by a program is 0 by 0 until it is told otherwise, and
    # the installer draws its questions to the width it is given.
    fcntl.ioctl(terminal, termios.TIOCSWINSZ, struct.pack("HHHH", 50, 160, 0, 0))

    waiting = list(answers)
    unanswered = ""

    while True:
        if not select.select([terminal], [], [], SILENCE)[0]:
            os.kill(pid, signal.SIGKILL)
            expected = f", and never asked for: {waiting[0][0]}" if waiting else ""
            raise SystemExit(f"::error::{command} said nothing for {SILENCE} seconds{expected}")

        try:
            data = os.read(terminal, 65536)
        except OSError:  # The other end closed: the command is over.
            break

        if not data:
            break

        sys.stdout.buffer.write(data)
        sys.stdout.buffer.flush()
        unanswered += data.decode("utf-8", "replace")

        if waiting and waiting[0][0] in unanswered:
            time.sleep(0.5)  # The prompt is drawn before it is read.
            os.write(terminal, waiting.pop(0)[1].encode() + b"\r")
            unanswered = ""

    status = os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1])

    if waiting:
        raise SystemExit(f"::error::the installer never asked for: {waiting[0][0]}")

    if status != 0:
        raise SystemExit(f"::error::the README's command failed with {status}: {command}")


class SignIn:
    """A browser's part of signing in: a cookie jar and the XSRF header."""

    def __init__(self):
        # The jar's own rules refuse a cookie for a `.localhost` name asked for
        # by address, so the cookies are carried here.
        self.cookies = {}

    def request(self, path, data=None):
        request = urllib.request.Request(EDGE + path, method="POST" if data else "GET")
        request.add_header("Host", HOST)
        request.add_header("Accept", "text/html")
        request.add_header("Cookie", "; ".join(f"{k}={v}" for k, v in self.cookies.items()))

        if data:
            request.data = urllib.parse.urlencode(data).encode()
            request.add_header("X-XSRF-TOKEN", urllib.parse.unquote(self.cookies["XSRF-TOKEN"]))
            request.add_header("Origin", f"http://{HOST}")

        opener = urllib.request.build_opener(NoRedirect)

        try:
            response = opener.open(request, timeout=30)
        except urllib.error.HTTPError as error:
            response = error

        for header in response.headers.get_all("Set-Cookie") or []:
            name, _, value = header.split(";", 1)[0].partition("=")
            self.cookies[name] = value

        return response.status, response.headers.get("Location", ""), response.read().decode("utf-8", "replace")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_):
        return None


def sign_in(password):
    browser = SignIn()
    status, _, _ = browser.request("/login")

    if status != 200:
        raise SystemExit(f"::error::the sign-in page answered {status}")

    status, location, _ = browser.request("/login", {"email": EMAIL, "password": password})

    if status not in (302, 303) or urllib.parse.urlparse(location).path == "/login":
        raise SystemExit(f"::error::signing in answered {status} and went to {location!r}")

    # Wherever it sends this account, the page has to be one for somebody signed
    # in. `idle_seconds` is their session's time limit, which every dashboard
    # page is given and no anonymous one is (HandleInertiaRequests).
    for _ in range(5):
        status, onward, body = browser.request(urllib.parse.urlparse(location).path or "/")

        if status not in (302, 303):
            break

        location = onward

    if status != 200 or "idle_seconds" not in body:
        raise SystemExit(f"::error::after signing in, {location!r} answered {status}, and not as a signed-in page")

    print(f"signed in as {EMAIL}, at {urllib.parse.urlparse(location).path}")


def main():
    limit = int(sys.argv[1])
    # The random part is the secret; the fixed suffix only guarantees the
    # four character types the password policy asks for (RM-327), which a
    # url-safe token lacks about one run in three.
    password = secrets.token_urlsafe(24) + "-Aa1"
    steps = commands(open("README.md", encoding="utf-8").read())

    if len(steps) < 8:
        raise SystemExit(f"::error::only {len(steps)} commands found in the README's install steps")

    started = time.monotonic()

    for command in steps:
        print(f"\n$ {command}", flush=True)
        asks = "docup:install" in command
        run(
            command,
            [
                ("Create the first administrator", ""),
                ("Name", NAME),
                ("Email address", EMAIL),
                ("Password", password),
            ]
            if asks
            else [],
        )

    sign_in(password)
    minutes = (time.monotonic() - started) / 60
    print(f"README to signed in: {minutes:.1f} minutes, of the {limit} it promises")

    if minutes > limit:
        raise SystemExit(f"::error::following the README took {minutes:.1f} minutes, and it promises {limit}")


if __name__ == "__main__":
    main()
