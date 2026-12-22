#!/usr/bin/env python3
"""Check a commit message or pull request description against the house format.

The format is in CONTRIBUTING.md under "Commit Messages and Pull Requests".

    check_message.py MESSAGE_FILE
    check_message.py --description DESCRIPTION_FILE [--title "feat(x): ..."]

A commit message starts with its subject line. A pull request description
has no subject line; pass the pull request's title with --title to check it
too. Prints one problem per line and exits 1 if there are any.

It checks the shape, not the content: whether each bullet is true, and
whether the reader would notice the change, still needs a person.
"""

import argparse
import re
import sys

WIDTH = 72
# GitHub adds " (#123)" to a merge commit's subject, so a title leaves room for it.
TITLE_WIDTH = 65
CATEGORIES = ["Breaking", "Added", "Changed", "Deprecated", "Removed", "Fixed", "Security"]
OPTIONAL_LABELS = ["Decisions:", "Left in place:", "Tests:"]
SUBJECT = re.compile(r"^[a-z]+(\([^()\s]+\))?!?: \S")
TRAILER = re.compile(r"^[A-Za-z][A-Za-z0-9-]*: \S")
ATTRIBUTION = "\N{ROBOT FACE} Generated with"
MARKDOWN = [
    (re.compile(r"^\s*[-*] \[[ xX]\]"), "checkbox"),
    (re.compile(r"\*\*"), "bold"),
    (re.compile(r"\]\((https?:|#|/)"), "link"),
    (re.compile(r"<(details|summary|br|img|!--)", re.I), "HTML"),
    (re.compile(r"^\s*\|.*\|\s*$"), "table"),
]
# GitHub refers to a pull request or issue as #12 or owner/repo#12.
PR_REFERENCE = re.compile(r"(^|[\s(])([\w.-]+/[\w.-]+)?#[0-9]+\b")


def strip_code(line):
    """Drop `code spans`, so names like Collection<int> don't look like HTML."""
    return re.sub(r"`[^`]*`", "``", line)


def could_wrap(line):
    """A long line is fine only if its first word already runs past the limit."""
    prefix = re.match(r"^(\s*(- )?)", line).group(1)
    space = line.find(" ", len(prefix))
    return space != -1 and space <= WIDTH


def trailer_start(lines):
    """Index of the trailer paragraph at the end, or len(lines) if there is none."""
    end = len(lines)
    while end and not lines[end - 1].strip():
        end -= 1
    start = end
    while start and lines[start - 1].strip():
        start -= 1
    block = [l for l in lines[start:end] if not l.startswith(ATTRIBUTION)]
    if block and all(TRAILER.match(l) or l.startswith(" ") for l in block):
        return start
    return len(lines)


def check_subject(subject, problems, where="subject", width=WIDTH):
    if not SUBJECT.match(subject):
        problems.append(f"{where}: not a Conventional Commits subject, `type(scope): summary`: {subject!r}")
    if len(subject) > width:
        why = ", since GitHub adds the pull request's number when it merges" if width < WIDTH else ""
        problems.append(f"{where}: {len(subject)} characters, over {width}{why}")
    if subject.startswith(("Draft:", "WIP:")):
        problems.append(f"{where}: remove the Draft or WIP marker before it merges")


def check_body(lines, first_line_number, problems):
    def at(i):
        return f"line {first_line_number + i}"

    body_end = trailer_start(lines)
    labels = {}
    for i, line in enumerate(lines[:body_end]):
        if line.rstrip() in ["Changelog:", "Technical:", *OPTIONAL_LABELS]:
            if line.rstrip() in labels:
                problems.append(f"{at(i)}: {line.strip()} appears twice")
            labels[line.rstrip()] = i

    if "Changelog:" not in labels:
        problems.append("missing the `Changelog:` line that starts the changelog part")
    if "Technical:" not in labels:
        problems.append("missing the `Technical:` line that starts the technical part")
    order = [l for l in ["Changelog:", "Technical:", *OPTIONAL_LABELS] if l in labels]
    if [labels[l] for l in order] != sorted(labels[l] for l in order):
        problems.append("labels are out of order; use Changelog:, Technical:, Decisions:, Left in place:, Tests:")
    if "Changelog:" in labels:
        first = next((l.strip() for l in lines[:body_end] if l.strip()), "")
        if first != "Changelog:":
            problems.append("the body has to start with the `Changelog:` line")

    # The changelog bullets
    if "Changelog:" in labels:
        start = labels["Changelog:"] + 1
        end = min([i for l, i in labels.items() if i > labels["Changelog:"]] + [body_end])
        seen = []
        bullets = 0
        for i in range(start, end):
            line = lines[i]
            if not line.strip():
                continue
            if line.startswith("- "):
                bullets += 1
                if re.match(r"^- None\.( |$)", line):
                    seen.append("None")
                    continue
                m = re.match(r"^- (\w+): \S", line)
                if not m or m.group(1) not in CATEGORIES:
                    problems.append(f"{at(i)}: a changelog bullet starts with one of {', '.join(CATEGORIES)}, or is `- None.`")
                    continue
                seen.append(m.group(1))
            elif not line.startswith("  "):
                problems.append(f"{at(i)}: in the changelog part, write bullets, and indent their continuation lines by two spaces")
        if bullets == 0:
            problems.append("the changelog part has no bullets; write `- None.` and the reason if nothing changes for readers")
        if "None" in seen and len(seen) > 1:
            problems.append("the changelog part has `- None.` next to other bullets")
        ranks = [CATEGORIES.index(c) for c in seen if c in CATEGORIES]
        if ranks != sorted(ranks):
            problems.append(f"changelog bullets are out of order; use {', '.join(CATEGORIES)}")

    # Every line
    for i, line in enumerate(lines):
        if line.startswith("#"):
            problems.append(f"{at(i)}: starts with `#`, which Git deletes when the message is edited")
        if len(line) > WIDTH and could_wrap(line):
            problems.append(f"{at(i)}: {len(line)} characters; wrap at {WIDTH}")
        if line != line.rstrip():
            problems.append(f"{at(i)}: trailing whitespace")
        if i >= body_end:
            continue
        plain = strip_code(line)
        for pattern, what in MARKDOWN:
            if pattern.search(plain):
                problems.append(f"{at(i)}: {what}; use plain text with code names in backticks")
        if PR_REFERENCE.search(plain):
            problems.append(f"{at(i)}: refers to a pull request by number; use the change's subject line")
        if re.search(r"\b(PR|pull request) \d+ of \d+\b", plain, re.I):
            problems.append(f"{at(i)}: stack position belongs in the merge checklist comment")
        if line.count("`") % 2:
            problems.append(f"{at(i)}: a code span runs onto another line; keep it on one line, or describe it in words")


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("file")
    parser.add_argument("--description", action="store_true", help="the file is a pull request description, with no subject line")
    parser.add_argument("--title", help="the pull request title, checked as a subject line")
    args = parser.parse_args()

    with open(args.file, encoding="utf-8") as handle:
        lines = handle.read().split("\n")
    while lines and not lines[-1].strip():
        lines.pop()

    problems = []
    if args.title is not None:
        check_subject(args.title, problems, "title", TITLE_WIDTH)
    if args.description:
        check_body(lines, 1, problems)
    else:
        if not lines:
            problems.append("the message is empty")
        else:
            check_subject(lines[0], problems)
            if len(lines) > 1 and lines[1].strip():
                problems.append("line 2: leave a blank line after the subject")
            check_body(lines[2:], 3, problems)

    for problem in problems:
        print(problem)
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
