#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
"""Point out what is worth a second look in a documentation page.

Reads Markdown (with the additions of MkDocs, MyST, Docusaurus, VitePress and
Starlight), reStructuredText and AsciiDoc. It measures sentences, paragraphs and
sections, and finds wording that slows a reader down. Its findings are prompts to
read a line again, not rules: fix what reads badly, and leave what is right.

Usage:
    python3 check_docs.py PAGE [PAGE ...] [--reader general|technical|reference] [--json]

A directory checks every page in it. --reader sets the limits: "general" for people
who are not technical, "technical" (the default) for developers and administrators,
"reference" for pages that are looked up rather than read.

Exit status: 0, or 2 if a file cannot be read. It changes nothing, never uses the
network, and needs nothing but Python 3.8 or later.
"""

from __future__ import annotations

import argparse
import json
import re
import statistics
import sys
from pathlib import Path

LIMITS = {
    # average words a sentence, words in a long one, sentences and words a paragraph, words a section, grade
    "general": dict(average=15, long=28, sentences=4, paragraph=75, section=220, grade=8),
    "technical": dict(average=16, long=32, sentences=4, paragraph=90, section=300, grade=10),
    "reference": dict(average=17, long=36, sentences=4, paragraph=90, section=None, grade=11),
}
TYPES = {".md": "markdown", ".mdx": "markdown", ".markdown": "markdown", ".rst": "rst",
         ".adoc": "asciidoc", ".asciidoc": "asciidoc", ".asc": "asciidoc"}
NAVIGATION = {"summary.md", "nav.adoc"}
SKIP_DIRECTORIES = {"node_modules", "_build", "build", "dist", "site", "book", ".git"}

WORDING = [
    ("belittles", r"simply|easy|easily|obviously|of course|straightforward(?:ly)?|painless(?:ly)?|trivial(?:ly)?",
     "a reader who finds it hard now feels slow; leave it out"),
    ("belittles", r"just", "if it means 'only', write 'only'; otherwise leave it out"),
    ("sells", r"powerful|seamless(?:ly)?|robust|cutting[- ]edge|best[- ]in[- ]class|world[- ]class|"
     r"revolutionary|game[- ]chang\w+|effortless(?:ly)?|blazing(?:ly)?|supercharg\w+|empower\w*|unlock the",
     "say what it does instead"),
    ("plainer", r"utili[sz]\w+|leverag\w+", "write 'use'"),
    ("plainer", r"in order to", "write 'to'"),
    ("plainer", r"prior to", "write 'before'"),
    ("plainer", r"due to the fact that|in the event that|facilitat\w+|commenc\w+",
     "a plainer word exists: because, if, help, start"),
    ("filler", r"please|basically|actually|really|very|note that|it should be noted|it is important to note",
     "the sentence usually reads better without it"),
    ("abbreviation", r"e\.g\.|i\.e\.|etc\.", "write 'for example', 'that is' or 'and so on'"),
    ("position", r"(?:see|shown|listed|described|mentioned|as|table|list|example|code|section) (?:above|below)|"
     r"the (?:above|below)", "content moves: link to the section, or name it"),
    ("ambiguous", r"may(?! \d)", "'can' for ability and permission, 'might' for possibility"),
    ("person", r"the user", "if this means the reader, write 'you'"),
    ("control", r"click(?:ing)? on", "write 'select'"),
]
WORDING = [(name, re.compile(r"(?<![\w-])(?:" + rx + r")(?![\w-])", re.I), why) for name, rx, why in WORDING]
VAGUE_LINK = re.compile(r"^(?:here|click here|this|this page|this link|link|read more|more|learn more)$", re.I)
# HTML that belongs in a Markdown page. Any other lower-case tag is a placeholder the reader never sees.
HTML = set("""a abbr audio b blockquote br button caption center cite code dd del details dfn div dl dt em
figcaption figure h1 h2 h3 h4 h5 h6 hr i iframe img input ins kbd label li mark nav ol p path picture pre q
s samp section small source span strong sub summary sup svg table tbody td tfoot th thead tr track u ul var
video wbr""".split())
CALLOUTS = "note|tip|info|important|warning|caution|danger|attention|hint|details|admonition|seealso"


class Block:
    """A run of prose with one job: a heading, a paragraph, a list item or a numbered step."""

    def __init__(self, kind: str, line: int, text: str, level: int = 0) -> None:
        self.kind, self.line, self.level = kind, line, level
        self.lines = [(line, text)]

    def add(self, line: int, text: str) -> None:
        self.lines.append((line, text))

    @property
    def raw(self) -> str:
        return " ".join(text.strip() for _, text in self.lines)


class Document:
    """What a page is made of, whichever language it is written in."""

    def __init__(self) -> None:
        self.blocks: list[Block] = []
        self.links: list[tuple[int, str]] = []
        self.images_without_alt: list[int] = []
        self.placeholders: list[tuple[int, str]] = []
        self.callouts = 0
        self.code = 0


def blank_out(lines: list[str], start: int, end: int) -> None:
    for i in range(start, min(end, len(lines))):
        lines[i] = ""


def indent_of(line: str) -> int:
    expanded = line.expandtabs(4)
    return len(expanded) - len(expanded.lstrip())


def assemble(doc: Document, lines: list[str], heading, item, skip) -> None:
    """Turn prepared lines into blocks. `heading` and `item` recognise the language's own marks."""
    current = None
    for number, line in enumerate(lines, 1):
        if not line.strip() or skip(line):
            current = None
            continue
        found = heading(line)
        if found:
            doc.blocks.append(Block("heading", number, found[1], found[0]))
            current = None
            continue
        found = item(line)
        if found:
            current = Block("step" if found[0] else "item", number, found[1])
            doc.blocks.append(current)
        elif current is not None:
            current.add(number, line)
        else:
            current = Block("paragraph", number, line)
            doc.blocks.append(current)


def read_markdown(text: str) -> Document:
    doc, lines = Document(), text.splitlines()
    if lines and lines[0].strip() in ("---", "+++"):
        for i in range(1, len(lines)):
            if lines[i].strip() == lines[0].strip():
                blank_out(lines, 0, i + 1)
                break
    fence = None
    # Backtick and tilde callouts hold prose, and the bare fence that closes one
    # must close it, not open a code block that hides the rest of the page.
    prose = []
    for i, line in enumerate(lines):
        mark = re.match(r"^\s*(`{3,}|~{3,}|:{3,})\s*(.*)$", line)
        if fence:
            closes = mark and mark.group(1)[0] == fence[0] and len(mark.group(1)) >= len(fence) and not mark.group(2)
            lines[i] = ""
            if closes:
                fence = None
            continue
        if mark and prose and not mark.group(2) and mark.group(1)[0] == prose[-1][0] and len(mark.group(1)) >= len(prose[-1]):
            prose.pop()
            lines[i] = ""
            continue
        if mark:
            callout = re.match(r"\{?(" + CALLOUTS + r")\b", mark.group(2), re.I)
            if callout and mark.group(1)[0] != ":":
                prose.append(mark.group(1))
            if callout:
                doc.callouts += 1
            # A colon fence, and a MyST callout, hold prose; any other fence holds code.
            if mark.group(1)[0] != ":" and not callout and mark.group(2)[:9] != "{toctree}":
                doc.code += 1
                fence = mark.group(1)
            elif mark.group(2)[:9] == "{toctree}":
                fence = mark.group(1)
            lines[i] = ""
        elif re.match(r"^\s*(?:!!!|\?\?\?\+?)\s", line):
            doc.callouts += 1
            lines[i] = ""
        elif re.match(r"^\s*===\+?\s+\"|^(?:import|export)\s.*;?\s*$|^\s*</?[A-Z]\w*[^>]*>\s*$|^\s*<!--.*-->\s*$|^\s*:[\w-]+:", line):
            lines[i] = ""
        elif line.lstrip().startswith(">"):
            body = re.sub(r"^\s*>\s?", "", line)
            if re.match(r"\[!\w+\]|\*\*(?:" + CALLOUTS + r")\b", body, re.I):
                doc.callouts += 1
            lines[i] = re.sub(r"^\[!\w+\]\s*", "", body)
    for number, line in enumerate(lines, 1):
        for tag in re.findall(r"(?<!\\)<([a-z][\w -]*)>", re.sub(r"(`+).*?\1", "", line)):
            if tag not in HTML:
                doc.placeholders.append((number, tag))
        for alt, _ in re.findall(r"!\[([^\]]*)\]\(([^)]*)\)", line):
            if not alt.strip():
                doc.images_without_alt.append(number)
        doc.links += [(number, label) for label in re.findall(r"(?<!!)\[([^\]]+)\]\([^)]*\)", line)]

    def heading(line):
        m = re.match(r"^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*(?:\{[^}]*\})?\s*$", line)
        return (len(m.group(1)), m.group(2)) if m else None

    def item(line):
        m = re.match(r"^\s*(?:([-*+])|\d{1,3}[.)])\s+(.*)$", line)
        return (m.group(1) is None, m.group(2)) if m else None

    assemble(doc, lines, heading, item, lambda l: l.lstrip().startswith("|") or re.match(r"^\s*([-*_])(\s*\1){2,}\s*$", l))
    return doc


def read_rst(text: str) -> Document:
    doc, lines = Document(), text.splitlines()
    adornment = re.compile(r"^([=\-~^\"'`#*+.:_])\1{2,}\s*$")
    order: list[str] = []
    headings: dict[int, tuple[int, str]] = {}
    i = 0
    while i < len(lines):
        line = lines[i]
        directive = re.match(r"^(\s*)\.\.\s+([\w:-]+)::\s*(.*)$", line)
        if directive:
            name, indent = directive.group(2).lower(), len(directive.group(1))
            end = i + 1
            while end < len(lines) and (not lines[end].strip() or indent_of(lines[end]) > indent):
                end += 1
            if name in CALLOUTS.split("|"):
                doc.callouts += 1
                lines[i] = " " * (indent + 3) + directive.group(3)
            elif name in ("tab-set", "tab-item", "grid", "grid-item", "grid-item-card", "dropdown", "container", "only"):
                lines[i] = ""
            else:
                if name in ("code-block", "code", "sourcecode", "literalinclude", "parsed-literal"):
                    doc.code += 1
                if name in ("image", "figure") and not any(":alt:" in l for l in lines[i + 1:end]):
                    doc.images_without_alt.append(i + 1)
                blank_out(lines, i, end)
        elif re.match(r"^\s*\.\.(\s|$)", line) or re.match(r"^\s*:[\w-]+:(\s|$)", line):
            lines[i] = ""
        elif line.strip() and i + 1 < len(lines) and adornment.match(lines[i + 1]) and not adornment.match(line) \
                and len(lines[i + 1].rstrip()) >= len(line.rstrip()) and "  " not in line.strip():
            mark = lines[i + 1][0]
            if mark not in order:
                order.append(mark)
            headings[i + 1] = (order.index(mark) + 1, line.strip())
            lines[i + 1] = ""
            if i and adornment.match(lines[i - 1]):
                lines[i - 1] = ""
        elif line.rstrip().endswith("::"):
            doc.code += 1
            end = i + 1
            while end < len(lines) and (not lines[end].strip() or indent_of(lines[end]) > indent_of(line)):
                end += 1
            lines[i] = line.rstrip()[:-1]
            blank_out(lines, i + 1, end)
        i += 1
    for number, line in enumerate(lines, 1):
        doc.links += [(number, m.strip()) for m in re.findall(r"`([^`<]+?)\s*<[^`>]+>`_{0,2}", line)]
    numbered = {text: level for level, text in headings.values()}

    def heading(line):
        return (numbered[line.strip()], line.strip()) if line.strip() in numbered else None

    def item(line):
        m = re.match(r"^\s*(?:([-*+•])|(?:\d{1,3}|#)[.)])\s+(.*)$", line)
        return (m.group(1) is None, m.group(2)) if m else None

    assemble(doc, lines, heading, item, lambda l: re.match(r"^\s*[=+|\-][=+|\-\s]*$|^\s*[|+].*[|+]\s*$", l))
    return doc


def read_asciidoc(text: str) -> Document:
    doc, lines = Document(), text.splitlines()
    fence = None
    for i, line in enumerate(lines):
        mark = re.match(r"^(-{4,}|\.{4,}|\+{4,}|/{4,}|\|===|```\w*)\s*$", line)
        if fence:
            lines[i] = ""
            if line.strip() == fence:
                fence = None
        elif mark:
            fence = "```" if line.startswith("```") else line.strip()
            doc.code += 1 if line[0] in "-.`" else 0
            lines[i] = ""
        elif re.match(r"^(NOTE|TIP|IMPORTANT|WARNING|CAUTION):\s", line):
            doc.callouts += 1
            lines[i] = line.split(":", 1)[1].strip()
        elif re.match(r"^\[(NOTE|TIP|IMPORTANT|WARNING|CAUTION)[^\]]*\]\s*$", line):
            doc.callouts += 1
            lines[i] = ""
        elif re.match(r"^image::[^\[]*\[(?:\s*|\s*(?:width|height|align|role)=.*)\]", line):
            doc.images_without_alt.append(i + 1)
            lines[i] = ""
        elif re.match(r"^(?::[\w-]+!?:|//|\[.*\]\s*$|\w+::|\.[A-Za-z]|\+\s*$|={4,}\s*$|\*{4,}\s*$|_{4,}\s*$)", line):
            lines[i] = ""
    for number, line in enumerate(lines, 1):
        doc.links += [(number, label) for label in re.findall(r"(?:xref:|link:|https?://)[^\s\[]*\[([^\]]+)\]", line)]

    def heading(line):
        m = re.match(r"^(={1,6})\s+(.+?)\s*$", line)
        return (len(m.group(1)), m.group(2)) if m else None

    def item(line):
        m = re.match(r"^\s*(?:(\*+|-)|\.+|\d+\.)\s+(.*)$", line)
        return (m.group(1) is None, m.group(2)) if m else None

    assemble(doc, lines, heading, item, lambda l: False)
    return doc


READERS = {"markdown": read_markdown, "rst": read_rst, "asciidoc": read_asciidoc}


def visible(text: str, language: str) -> str:
    """The words a reader sees, with every piece of code replaced by one word."""
    text = re.sub(r"``[^`]+``|`\+[^`]+\+`", "code", text)
    if language == "rst":
        text = re.sub(r":[\w:-]+:`([^`<]+?)\s*(?:<[^`>]+>)?`", r"\1", text)
        text = re.sub(r"`([^`<]+?)\s*<[^`>]+>`_{0,2}", r"\1", text)
    text = re.sub(r"`[^`]+`", "code", text)
    text = re.sub(r"!\[[^\]]*\]\([^)]*\)", "", text)
    text = re.sub(r"\[([^\]]+)\]\([^)]*\)", r"\1", text)
    text = re.sub(r"(?:xref:|link:|https?://)[^\s\[]*\[([^\]]+)\]", r"\1", text)
    text = re.sub(r"<[^>\s][^>]*>|https?://\S+", "", text)
    text = re.sub(r"(\*\*|__)(.+?)\1", r"\2", text)
    return re.sub(r"\s+", " ", re.sub(r"(?<!\w)[*_](.+?)[*_](?!\w)", r"\1", text)).strip()


def words(text: str) -> list[str]:
    return re.findall(r"[^\W_][\w'’-]*", text)


def sentences(text: str) -> list[str]:
    text = re.sub(r"\b(e\.g|i\.e|etc|vs)\.", r"\1", text, flags=re.I)
    return [s for s in re.split(r"(?<=[.!?:])\s+(?=[\"'“(\[A-Z0-9])", text) if words(s)]


def syllables(word: str) -> int:
    word = re.sub(r"[^a-z]", "", word.lower())
    if len(word) <= 3:
        return 1 if word else 0
    return max(1, len(re.findall(r"[aeiouy]{1,2}", re.sub(r"(?:[^laeiouy]es|ed|[^laeiouy]e)$", "", word))))


def examine(text: str, language: str, reader: str) -> dict:
    limits, doc = LIMITS[reader], READERS[language](text)
    findings: list[dict] = []

    def add(line, rule, message):
        findings.append(dict(line=line, rule=rule, message=message))

    # A word with a capital in the middle of a sentence is a name, so a heading may give it one too.
    names = {w for block in doc.blocks if block.kind != "heading" for part in sentences(visible(block.raw, language))
             for w in words(part)[1:] if w[0].isupper()}
    lengths, total_syllables, paragraphs = [], 0, []
    section, section_words = None, 0

    def end_section():
        if section is not None and limits["section"] and section_words > limits["section"]:
            add(section.line, "long-section", f"{section_words} words under one heading: divide it, or cut it")

    previous = 0
    for block in doc.blocks:
        shown = visible(block.raw, language)
        if block.kind == "heading":
            end_section()
            section, section_words = block, 0
            if previous and block.level > previous + 1:
                add(block.line, "heading", f"'{shown}' skips a level")
            if re.search(r"[.:;!]$", shown):
                add(block.line, "heading", f"'{shown}' ends with punctuation")
            if len(words(shown)) > 10:
                add(block.line, "heading", f"'{shown}' is long for a table of contents")
            later = [w for part in re.split(r":\s", shown) for w in words(part)[1:]
                     if len(w) > 3 and w.isalpha() and w not in names]
            if len(later) > 1 and all(w[0].isupper() and not w.isupper() for w in later):
                add(block.line, "heading", f"'{shown}' has a capital on every word: use capitals as a sentence does")
            previous = block.level
            continue
        parts, count = sentences(shown), len(words(shown))
        section_words += count
        for part in parts:
            size = len(words(part))
            lengths.append(size)
            total_syllables += sum(syllables(w) for w in words(part))
            if size > limits["long"]:
                add(block.line, "long-sentence", f"{size} words: \"{' '.join(part.split()[:9])} …\"")
            if part.endswith("!"):
                add(block.line, "exclamation", "state the result plainly instead")
        if block.kind == "paragraph":
            paragraphs.append(len(parts))
            if len(parts) > limits["sentences"] or count > limits["paragraph"]:
                add(block.line, "long-paragraph", f"{len(parts)} sentences, {count} words")
        elif block.kind == "step" and count > 40:
            add(block.line, "long-step", f"{count} words: is it more than one action?")
        for rule, pattern, why in WORDING:
            for number, raw in block.lines:
                for found in pattern.finditer(visible(raw, language)):
                    add(number, rule, f"'{found.group(0)}': {why}")
    end_section()
    titles = [b for b in doc.blocks if b.kind == "heading" and b.level == 1]
    if len(titles) > 1:
        add(titles[1].line, "heading", "a second title: a page has one")
    for line, label in doc.links:
        if VAGUE_LINK.match(label.strip()):
            add(line, "link", f"'{label}' does not say where the link goes")
    for line, tag in doc.placeholders:
        add(line, "vanishes", f"<{tag}> is read as HTML, so it is not shown, or stops the build: put it in backticks")
    for line in doc.images_without_alt:
        add(line, "image", "no alternative text: say what the image shows")
    count = max(1, sum(lengths))
    if doc.callouts > max(3, count // 200):
        add(1, "callouts", f"{doc.callouts} callouts in {count} words: readers learn to skip them")
    grade = 0.39 * count / max(1, len(lengths)) + 11.8 * total_syllables / count - 15.59 if lengths else 0
    average = statistics.mean(lengths) if lengths else 0
    if count < 60:
        average = grade = 0  # Too little prose for either number to mean anything.
    if average > limits["average"]:
        add(1, "average", f"sentences average {average:.0f} words; aim for {limits['average']} or fewer")
    if grade > limits["grade"]:
        add(1, "grade", f"reading grade {grade:.0f}; aim for {limits['grade']} or lower")
    findings.sort(key=lambda f: f["line"])
    return dict(words=sum(lengths), sentence_average=round(average, 1), reading_grade=round(grade, 1),
                paragraph_sentences=round(statistics.mean(paragraphs), 1) if paragraphs else 0,
                headings=sum(b.kind == "heading" for b in doc.blocks), code_blocks=doc.code,
                callouts=doc.callouts, findings=findings)


def pages_in(argument: str) -> list[Path]:
    path = Path(argument)
    if path.is_dir():
        return sorted(p for p in path.rglob("*") if p.suffix.lower() in TYPES and p.name.lower() not in NAVIGATION
                      and not SKIP_DIRECTORIES & set(p.relative_to(path).parts))
    return [path]


def main() -> int:
    try:
        sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    except (AttributeError, ValueError):
        pass
    parser = argparse.ArgumentParser(description="Point out what is worth a second look in a documentation page.")
    parser.add_argument("pages", nargs="+", metavar="PAGE", help="a page, or a directory of pages")
    parser.add_argument("--reader", choices=sorted(LIMITS), default="technical", help="who reads it; default technical")
    parser.add_argument("--json", action="store_true", help="print the results as JSON")
    options = parser.parse_args()
    results, status = {}, 0
    for path in (p for argument in options.pages for p in pages_in(argument)):
        language = TYPES.get(path.suffix.lower())
        if language is None:
            print(f"check_docs: {path}: not Markdown, reStructuredText or AsciiDoc", file=sys.stderr)
            status = 2
            continue
        try:
            text = path.read_text(encoding="utf-8-sig")
        except (OSError, UnicodeDecodeError) as error:
            print(f"check_docs: {path}: {error}", file=sys.stderr)
            status = 2
            continue
        results[path.as_posix()] = examine(text, language, options.reader)
    if options.json:
        print(json.dumps(results, indent=1, ensure_ascii=False))
        return status
    for name, r in results.items():
        print(f"{name}: {r['words']} words, {r['sentence_average']} words a sentence, grade {r['reading_grade']}, "
              f"{r['headings']} headings, {r['code_blocks']} code blocks, {r['callouts']} callouts")
        for f in r["findings"]:
            print(f"  {f['line']}: {f['rule']}: {f['message']}")
    return status


if __name__ == "__main__":
    sys.exit(main())
