#!/usr/bin/env python3
"""Changelog fragments: one file per notable change (changelog/README.md).

The format is epistola-suite's, whose build does this in Gradle:

    changelog.py check [--base REF]   validate; with a base, require a fragment for shipped changes
    changelog.py render               print the unreleased entries as they will read
    changelog.py release X.Y.Z        move them into a dated section of CHANGELOG.md
    changelog.py verify X.Y.Z         fail unless CHANGELOG.md is ready for that release
    changelog.py packaged X.Y.Z       print CHANGELOG.md as the App Store reads it
"""

import argparse
import datetime
import os
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TYPES = ["feat", "fix", "perf", "refactor", "docs", "test", "build", "ci", "chore"]
FIELDS = {"type", "scopes", "title", "audience", "breaking", "maturity", "issues"}
FILENAME = re.compile(r"\d{14}-[a-z0-9][a-z0-9-]*\.md")
SCOPE = re.compile(r"[a-z0-9][a-z0-9.-]*")
VERSION = re.compile(r"\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?")
BODY_WARN_CHARS = 900
PLACEHOLDER = "<!-- Release summary: 1-3 plain sentences for administrators. Replace this line. -->"
# What the app ships: see scripts/package.sh. package.json carries the JavaScript dependencies.
SHIPPED = re.compile(r"(lib|src|appinfo|templates|img)/.+|package\.json")


class Problem(Exception):
    pass


@dataclass
class Fragment:
    path: Path
    type: str
    scopes: list
    title: str
    audience: str
    breaking: bool
    body: str

    def render(self) -> str:
        audience = f"**[{self.audience}]** " if self.audience else ""
        mark = "!" if self.breaking else ""
        return f"- {audience}{self.type}({','.join(self.scopes)}){mark}: **{self.title}** {' '.join(self.body.split())}"


def items(value: str) -> list:
    return [part.strip().strip("\"'") for part in value.strip("[]").split(",") if part.strip()]


def parse(path: Path) -> Fragment:
    """The fragment, or a Problem naming everything wrong with it."""
    match = re.fullmatch(r"---\n(.*?)\n---(?:\n(.*))?", path.read_text(encoding="utf-8"), re.S)
    if match is None:
        raise Problem("must start with frontmatter between two `---` lines")
    wrong, fields = [], {}
    if not FILENAME.fullmatch(path.name):
        wrong.append("name must be <14-digit UTC timestamp>-<kebab-slug>.md")
    for line in match[1].splitlines():
        key, separator, value = line.partition(":")
        if not separator:
            if line.strip():
                wrong.append(f"not `key: value`: {line}")
            continue
        fields[key.strip()] = value.strip()

    if unknown := sorted(fields.keys() - FIELDS):
        wrong.append(f"unknown field(s): {', '.join(unknown)}")
    if fields.get("type") not in TYPES:
        wrong.append(f"`type` must be one of {', '.join(TYPES)}")
    scopes = items(fields.get("scopes", ""))
    if not scopes or not all(SCOPE.fullmatch(scope) for scope in scopes):
        wrong.append("`scopes` must list lowercase kebab-case areas, such as [collector]")
    title = fields.get("title", "").strip("\"'")
    if not title.endswith(".") or "**" in title:
        wrong.append("`title` must be one sentence ending in a full stop, without `**`")
    if fields.get("audience", "user") not in ("user", "dev"):
        wrong.append("`audience` must be user or dev; omit it for everyone")
    if fields.get("maturity", "beta") not in ("alpha", "beta"):
        wrong.append("`maturity` must be alpha or beta")
    if fields.get("breaking", "false") not in ("true", "false"):
        wrong.append("`breaking` must be true or false")
    if not all(issue.lstrip("#").isdigit() for issue in items(fields.get("issues", ""))):
        wrong.append("`issues` must list issue numbers, such as [12]")
    body = (match[2] or "").strip()
    if not body:
        wrong.append("the body paragraph is required")
    if wrong:
        raise Problem("; ".join(wrong))
    return Fragment(path, fields["type"], scopes, title, fields.get("audience", ""), fields.get("breaking") == "true", body)


def load(root: Path) -> list:
    """Every fragment in release order: breaking first, then by type, scope and time."""
    fragments, problems = [], []
    for path in sorted((root / "changelog/unreleased").glob("*.md")):
        try:
            fragments.append(parse(path))
        except Problem as problem:
            problems.append(f"{path.name}: {problem}")
    if problems:
        raise Problem("malformed fragments, see changelog/README.md:\n  " + "\n  ".join(problems))
    return sorted(fragments, key=lambda f: (not f.breaking, TYPES.index(f.type), f.scopes[0], f.path.name))


def render(fragments: list) -> str:
    return "\n\n".join(fragment.render() for fragment in fragments)


def missing_entry(changed: list, added: list) -> list:
    """The shipped files changed without a fragment being added; empty when all is well."""
    if any(re.fullmatch(r"changelog/unreleased/.+\.md", name) for name in added):
        return []
    shipped = [name for name in changed if SHIPPED.fullmatch(name)]
    # The release itself changes the version and consumes the fragments.
    return [] if "CHANGELOG.md" in changed else shipped


def check(root: Path, base: str) -> None:
    fragments = load(root)
    for fragment in fragments:
        if len(fragment.body) > BODY_WARN_CHARS:
            print(f"warning: {fragment.path.name}: the body is over {BODY_WARN_CHARS} characters", file=sys.stderr)
    if base and os.environ.get("NO_CHANGELOG") != "true":
        def diff(*options: str) -> list:
            command = ["git", "diff", "--name-only", *options, f"{base}...HEAD"]
            return subprocess.run(command, cwd=root, check=True, capture_output=True, text=True).stdout.splitlines()

        if shipped := missing_entry(diff(), diff("--diff-filter=A")):
            raise Problem(
                "this changes what the app ships but adds no changelog fragment:\n  " + "\n  ".join(shipped)
                + "\nAdd changelog/unreleased/$(date -u +%Y%m%d%H%M%S)-<slug>.md (changelog/README.md),"
                + "\nor label the pull request no-changelog if nothing here concerns someone upgrading."
            )
    print(f"{len(fragments)} changelog fragment(s) are well-formed.")


def release(root: Path, version: str, date: datetime.date) -> None:
    if not VERSION.fullmatch(version):
        raise Problem(f"{version} is not a version such as 0.1.0 or 0.1.0-beta.1")
    fragments = load(root)
    if not fragments:
        raise Problem("no changelog fragments to release")
    changelog = root / "CHANGELOG.md"
    text = changelog.read_text(encoding="utf-8")
    if f"## [{version}]" in text:
        raise Problem(f"CHANGELOG.md already has a [{version}] section")
    section = f"## [{version}] - {date.isoformat()}\n\n{PLACEHOLDER}\n\n{render(fragments)}\n"
    head, separator, released = text.partition("\n## [")
    changelog.write_text(head.rstrip() + "\n\n" + section + (separator + released if separator else ""), encoding="utf-8")
    for fragment in fragments:
        fragment.path.unlink()
    print(f"Released {len(fragments)} entries as {version}. Write its summary in CHANGELOG.md.")


def verify(root: Path, version: str) -> None:
    text = (root / "CHANGELOG.md").read_text(encoding="utf-8")
    if f"## [{version}] - " not in text:
        raise Problem(f"CHANGELOG.md has no [{version}] section: run scripts/changelog.py release {version}")
    if PLACEHOLDER in text:
        raise Problem("the release summary in CHANGELOG.md is still the placeholder")
    if left := load(root):
        raise Problem(f"{len(left)} fragment(s) are not in the release")


def packaged(text: str, version: str) -> str:
    """The changelog to put in the tarball of a version.

    The App Store takes the notes of a version with a suffix from an [Unreleased]
    section, never from one named after it (parse_changelog in nextcloud/appstore),
    so a beta's section gets that heading, with its version below it.
    """
    if "-" not in version:
        return text
    heading = re.compile(rf"^## \[{re.escape(version)}\] - (.+)$", re.M)
    return heading.sub(lambda match: f"## [Unreleased]\n\n{version}, {match[1]}", text)


def main() -> int:
    parser = argparse.ArgumentParser(description="Changelog fragments (changelog/README.md)")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("check").add_argument("--base", default="")
    commands.add_parser("render")
    for name in ("release", "verify", "packaged"):
        commands.add_parser(name).add_argument("version")
    args = parser.parse_args()
    try:
        if args.command == "check":
            check(ROOT, args.base)
        elif args.command == "render":
            print(render(load(ROOT)))
        elif args.command == "release":
            release(ROOT, args.version, datetime.date.today())
        elif args.command == "packaged":
            print(packaged((ROOT / "CHANGELOG.md").read_text(encoding="utf-8"), args.version), end="")
        else:
            verify(ROOT, args.version)
    except Problem as problem:
        print(f"{'::error::' if os.environ.get('GITHUB_ACTIONS') else 'error: '}{problem}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
