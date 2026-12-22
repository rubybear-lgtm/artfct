#!/usr/bin/env python3
"""Tests which drafts the CI gate picks up. `python3 skills/artfct-content/scripts/test_check_changed_drafts.py`"""

import importlib.util
import subprocess
import tempfile
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location(
    "check_changed_drafts", Path(__file__).resolve().parent / "check-changed-drafts.py"
)
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class ChangedDraftsTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.repo = Path(self.directory.name)
        self.drafts = self.repo / gate.DRAFTS
        self.drafts.mkdir(parents=True)
        self.git("init", "-q")
        for name in ("kept", "edited", "removed"):
            (self.drafts / f"{name}.md").write_text(name)
        self.commit()

    def git(self, *args):
        subprocess.run(
            ["git", "-c", "user.name=t", "-c", "user.email=t@example.com",
             "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgsign=false", *args],
            cwd=self.repo, check=True, capture_output=True,
        )

    def commit(self):
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "change")

    def test_only_added_and_edited_drafts_are_checked(self):
        (self.drafts / "edited.md").write_text("new text")
        (self.drafts / "added.md").write_text("added")
        (self.drafts / "removed.md").unlink()
        (self.repo / "README.md").write_text("not a draft")
        self.commit()

        self.assertEqual(
            gate.changed_drafts("HEAD^1", self.repo),
            [f"{gate.DRAFTS}/added.md", f"{gate.DRAFTS}/edited.md"],
        )

    def test_a_draft_git_does_not_track_yet_is_checked(self):
        (self.drafts / "new.md").write_text("new")

        self.assertEqual(gate.changed_drafts("HEAD", self.repo), [f"{gate.DRAFTS}/new.md"])

    def test_a_change_without_drafts_checks_nothing(self):
        (self.repo / "README.md").write_text("not a draft")
        self.commit()

        self.assertEqual(gate.changed_drafts("HEAD^1", self.repo), [])

    def test_an_unknown_base_fails_instead_of_passing_everything(self):
        with self.assertRaises(SystemExit):
            gate.changed_drafts("no-such-ref", self.repo)

    def test_skip_is_read_from_the_body_tag_only(self):
        self.assertTrue(gate.is_skipped('<body data-surface="explainer" data-lint="skip">'))
        self.assertFalse(gate.is_skipped('<body data-surface="explainer"><p>data-lint="skip"</p>'))


if __name__ == "__main__":
    unittest.main()
