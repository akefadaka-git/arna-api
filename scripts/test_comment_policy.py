from __future__ import annotations

import importlib.util
import unittest
from pathlib import Path

MODULE_PATH = Path(__file__).with_name("check-comment-policy.py")
SPEC = importlib.util.spec_from_file_location("comment_policy", MODULE_PATH)
assert SPEC is not None and SPEC.loader is not None
POLICY = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(POLICY)


def added_comment_diff(lines: list[str]) -> str:
    return "\n".join(
        [
            "diff --git a/example.php b/example.php",
            "index 1111111..2222222 100644",
            "--- a/example.php",
            "+++ b/example.php",
            "@@ -0,0 +1," + str(len(lines)) + " @@",
            *("+" + line for line in lines),
        ]
    )


class CommentPolicyTests(unittest.TestCase):
    def test_long_phpdoc_prose_is_rejected(self) -> None:
        diff = added_comment_diff(
            [
                "/**",
                " * This explanation describes the public behavior of the method.",
                " * It continues with another sentence that adds implementation context.",
                " * A third prose line explains an additional detail for maintainers.",
                " * The fourth prose line must trigger the concise comment policy.",
                " */",
            ]
        )

        failures = POLICY.check(diff)

        self.assertTrue(
            any("4 consecutive prose comment lines" in failure for failure in failures),
            failures,
        )

    def test_short_phpdoc_prose_and_real_tags_are_allowed(self) -> None:
        diff = added_comment_diff(
            [
                "/**",
                " * Returns the active tenant membership.",
                " * The result is scoped to the authenticated user.",
                " * @param int $userId",
                " * @return Membership|null",
                " */",
            ]
        )

        self.assertEqual([], POLICY.check(diff))

    def test_three_phpdoc_prose_lines_are_allowed(self) -> None:
        diff = added_comment_diff(
            [
                "/**",
                " * First concise explanation line.",
                " * Second concise explanation line.",
                " * Third concise explanation line.",
                " */",
            ]
        )

        self.assertEqual([], POLICY.check(diff))

    def test_long_non_phpdoc_comment_is_still_rejected(self) -> None:
        diff = added_comment_diff(
            [
                "// First explanation line.",
                "// Second explanation line.",
                "// Third explanation line.",
                "// Fourth explanation line.",
            ]
        )

        failures = POLICY.check(diff)

        self.assertTrue(
            any("4 consecutive prose comment lines" in failure for failure in failures),
            failures,
        )


if __name__ == "__main__":
    unittest.main()
