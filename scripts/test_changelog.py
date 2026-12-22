"""python3 -m unittest scripts/test_changelog.py"""

import datetime
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import changelog  # noqa: E402

GOOD = "---\ntype: feat\nscopes: [collector]\ntitle: It collects.\n---\n\nTwo\nlines.\n"


class ChangelogTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        (self.root / "changelog/unreleased").mkdir(parents=True)
        (self.root / "CHANGELOG.md").write_text("# Changelog\n\nIntro.\n\n## [0.0.1] - 2026-01-01\n\nOld.\n")

    def add(self, text=GOOD, name="20260101000000-a.md"):
        (self.root / "changelog/unreleased" / name).write_text(text)

    def test_renders_on_one_line(self):
        self.add()
        self.assertEqual("- feat(collector): **It collects.** Two lines.", changelog.render(changelog.load(self.root)))

    def test_breaking_comes_first_then_type(self):
        self.add(GOOD.replace("feat", "fix"), "20260101000000-a.md")
        self.add(GOOD, "20260101000001-b.md")
        self.add(GOOD.replace("type: feat", "type: chore\nbreaking: true"), "20260101000002-c.md")
        self.assertEqual(["chore", "feat", "fix"], [f.type for f in changelog.load(self.root)])

    def test_refuses_malformed_fragments(self):
        cases = {
            "no frontmatter": "text",
            "type": GOOD.replace("feat", "feature"),
            "scope": GOOD.replace("[collector]", "[Col lector]"),
            "no scope": GOOD.replace("[collector]", "[]"),
            "title": GOOD.replace("collects.", "collects"),
            "unknown field": GOOD.replace("title:", "extra: 1\ntitle:"),
            "issues": GOOD.replace("title:", "issues: [x]\ntitle:"),
            "no body": GOOD.split("\n\n")[0] + "\n",
        }
        for name, text in cases.items():
            with self.subTest(name):
                self.add(text)
                self.assertRaises(changelog.Problem, changelog.load, self.root)
        self.add()
        self.add(name="notes.md")
        self.assertRaises(changelog.Problem, changelog.load, self.root)

    def test_shipped_code_needs_a_new_fragment(self):
        self.assertEqual(["lib/A.php"], changelog.missing_entry(["lib/A.php", "README.md"], []))
        self.assertEqual([], changelog.missing_entry(["README.md", "tests/ATest.php"], []))
        self.assertEqual([], changelog.missing_entry(["lib/A.php"], ["changelog/unreleased/20260101000000-a.md"]))
        self.assertEqual([], changelog.missing_entry(["appinfo/info.xml", "CHANGELOG.md"], []))

    def test_release_moves_the_fragments_above_older_releases(self):
        self.add()
        self.assertRaises(changelog.Problem, changelog.verify, self.root, "0.1.0-beta.1")
        changelog.release(self.root, "0.1.0-beta.1", datetime.date(2026, 2, 3))
        text = (self.root / "CHANGELOG.md").read_text()
        self.assertLess(text.index("Intro."), text.index("## [0.1.0-beta.1] - 2026-02-03"))
        self.assertLess(text.index("It collects."), text.index("\n\n## [0.0.1]"))
        self.assertEqual([], changelog.load(self.root))

        self.assertRaises(changelog.Problem, changelog.verify, self.root, "0.1.0-beta.1")
        (self.root / "CHANGELOG.md").write_text(text.replace(changelog.PLACEHOLDER, "A summary."))
        changelog.verify(self.root, "0.1.0-beta.1")
        self.add()
        self.assertRaises(changelog.Problem, changelog.verify, self.root, "0.1.0-beta.1")
        self.assertRaises(changelog.Problem, changelog.release, self.root, "0.1.0-beta.1", datetime.date.today())

    def test_release_works_without_an_older_one(self):
        (self.root / "CHANGELOG.md").write_text("# Changelog\n")
        self.add()
        changelog.release(self.root, "0.1.0", datetime.date(2026, 2, 3))
        self.assertTrue((self.root / "CHANGELOG.md").read_text().startswith("# Changelog\n\n## [0.1.0] - 2026-02-03\n"))

    def test_a_beta_is_packaged_under_the_heading_the_app_store_reads(self):
        text = "# C\n\n## [0.1.0-beta.1] - 2026-02-03\n\nNew.\n\n## [0.0.1] - 2026-01-01\n\nOld.\n"
        self.assertEqual(
            "# C\n\n## [Unreleased]\n\n0.1.0-beta.1, 2026-02-03\n\nNew.\n\n## [0.0.1] - 2026-01-01\n\nOld.\n",
            changelog.packaged(text, "0.1.0-beta.1"),
        )
        self.assertEqual(text, changelog.packaged(text, "0.0.1"))


if __name__ == "__main__":
    unittest.main()
