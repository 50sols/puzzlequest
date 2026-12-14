"""Regression tests for non-reusable Play Store version codes."""
import unittest

from play_versioning import allocate

STATE = {
    "package_id": "com.puzzlequest50sols.com",
    "play_console_confirmed": {"version_code_at_least": 29},
    "minimum_next_version_code": 30,
    "reservation_tag_prefix": "play-aab-code-",
}
PUBSPEC = "name: puzzlequest_game\nversion: 1.2.22+30\n"


class PlayVersionTest(unittest.TestCase):
    def test_29_on_store_forces_30(self):
        self.assertEqual(allocate(STATE, PUBSPEC, [])["version_code"], 30)
        self.assertEqual(allocate(STATE, PUBSPEC, [])["version_name"], "1.2.22")

    def test_successful_signed_build_reserves_next_code(self):
        result = allocate(STATE, PUBSPEC, ["play-aab-code-30"])
        self.assertEqual(result["version_code"], 31)
        self.assertEqual(result["version_name"], "1.2.23")

    def test_earlier_codes_rejected_even_by_manual_override(self):
        for old in ("28", "29", "30"):
            with self.subTest(code=old):
                with self.assertRaises(ValueError):
                    allocate(STATE, PUBSPEC, ["play-aab-code-30"], requested_code=old)

    def test_explicit_unused_code_and_name(self):
        self.assertEqual(
            allocate(STATE, PUBSPEC, ["play-aab-code-30"], "1.3.0", "33"),
            {"version_name": "1.3.0", "version_code": 33, "next_minimum_code": 31},
        )

    def test_bad_version_and_tag_rejected(self):
        with self.assertRaises(ValueError):
            allocate(STATE, PUBSPEC, [], "1.2.20", "30")
        with self.assertRaises(ValueError):
            allocate(STATE, PUBSPEC, ["play-aab-code-invalid"])

    def test_external_play_floor_requires_source_update(self):
        newer = dict(STATE, play_console_confirmed={"version_code_at_least": 32})
        with self.assertRaises(ValueError):
            allocate(newer, PUBSPEC, [])


if __name__ == "__main__":
    unittest.main()
