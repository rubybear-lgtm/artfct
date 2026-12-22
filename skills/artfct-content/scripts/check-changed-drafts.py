#!/usr/bin/env python3
"""Render and lint the drafts a change touches, so CI holds the publish gate.

    python3 skills/artfct-content/scripts/check-changed-drafts.py [--base REF]

The gate on `deploy_artifact` lives in the OMP and Pi extensions, so a draft
written anywhere else reaches review ungated. This runs the same linter on the
same rendered document for every draft that differs from REF (default `HEAD^1`,
which on a pull request's merge commit is the target branch).

A lint error fails the run. `lint: skip` in the front matter is honoured and
reported. The search score from seo-audit.py is printed as advice and never
fails anything. Drafts the change does not touch are not checked.
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
import tempfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = HERE.parents[2]
DRAFTS = "skills/artfct-content/drafts"


def changed_drafts(base: str, repo: Path = REPO) -> list[str]:
    """Drafts added, modified or renamed since base, committed or not. Deletions have nothing to lint."""
    names: set[str] = set()
    # `git diff` leaves out files git does not track yet, such as a post just written.
    for command in (
        ["git", "diff", "--name-only", "--diff-filter=d", "-z", base],
        ["git", "ls-files", "--others", "--exclude-standard", "-z"],
    ):
        result = subprocess.run(
            [*command, "--", f"{DRAFTS}/*.md"], cwd=repo, capture_output=True, text=True
        )
        if result.returncode != 0:
            raise SystemExit(f"cannot diff against {base}: {result.stderr.strip()}")

        names.update(name for name in result.stdout.split("\0") if name)

    return sorted(names)


def is_skipped(document: str) -> bool:
    body = re.search(r"<body[^>]*>", document)

    return body is not None and 'data-lint="skip"' in body.group(0)


def check(draft: str, out: Path) -> bool:
    print(f"\n== {draft}", flush=True)
    target = out / (Path(draft).stem + ".html")
    render = subprocess.run(
        ["php", "artisan", "blog:render", draft, f"--out={target}"], cwd=REPO
    )
    if render.returncode != 0 or not target.is_file():
        print(f"FAIL {draft} does not render")
        return False

    if is_skipped(target.read_text(encoding="utf-8")):
        print("SKIP the draft sets `lint: skip`; a reviewer has to agree with that")
        return True

    lint = subprocess.run([sys.executable, str(HERE / "lint-content.py"), str(target)])
    subprocess.run([sys.executable, str(HERE / "seo-audit.py"), str(target)])

    return lint.returncode == 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--base", default="HEAD^1", help="git ref to compare with")
    drafts = changed_drafts(parser.parse_args().base)

    if not drafts:
        print("No drafts changed.")
        return 0

    with tempfile.TemporaryDirectory() as directory:
        failed = [draft for draft in drafts if not check(draft, Path(directory))]

    print(f"\n{len(drafts) - len(failed)} of {len(drafts)} changed drafts pass.")
    for draft in failed:
        print(f"FAIL {draft}")

    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
