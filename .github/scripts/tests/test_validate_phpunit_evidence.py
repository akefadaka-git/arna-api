import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from validate_phpunit_evidence import (
    normalize_classname,
    parse_console_skip_reasons,
    resolve_skip_reason,
)


class PhpUnitSkipEvidenceParserTest(unittest.TestCase):
    def test_normalizes_php_namespace_separators_to_dotted_form(self):
        self.assertEqual(
            normalize_classname(r"Tests\\Feature\\ExampleTest"),
            "Tests.Feature.ExampleTest",
        )

    def test_matches_php_console_namespace_to_dotted_junit_namespace(self):
        console = (
            "There were 1 skipped tests:\n"
            "1) Tests\\Feature\\ExampleTest::test_mysql_only\n"
            "Requires MySQL for row-level locking.\n"
            "\n"
            "Tests: 1, Assertions: 0, Skipped: 1.\n"
        )
        reasons = parse_console_skip_reasons(console)
        self.assertEqual(
            resolve_skip_reason(
                "Tests.Feature.ExampleTest",
                "test_mysql_only",
                "",
                "",
                reasons,
            ),
            "Requires MySQL for row-level locking.",
        )

    def test_matches_dotted_console_namespace_to_php_junit_namespace(self):
        console = (
            "There were 1 skipped tests:\n"
            "1) Tests.Feature.ExampleTest::test_mysql_only\n"
            "Requires MySQL for row-level locking.\n"
        )
        reasons = parse_console_skip_reasons(console)
        self.assertEqual(
            resolve_skip_reason(
                r"Tests\\Feature\\ExampleTest",
                "test_mysql_only",
                "",
                "",
                reasons,
            ),
            "Requires MySQL for row-level locking.",
        )

    def test_exact_class_and_method_prevent_cross_class_reason_matches(self):
        console = (
            "There were 2 skipped tests:\n"
            "1) Tests\\Feature\\FirstTest::test_same_name\n"
            "First class reason.\n"
            "\n"
            "2) Tests\\Feature\\SecondTest::test_same_name\n"
            "Second class reason.\n"
        )
        reasons = parse_console_skip_reasons(console)
        self.assertEqual(
            resolve_skip_reason(
                "Tests.Feature.SecondTest",
                "test_same_name",
                "",
                "",
                reasons,
            ),
            "Second class reason.",
        )

    def test_junit_reason_takes_precedence_over_console_reason(self):
        reasons = {
            ("Tests.Feature.ExampleTest", "test_mysql_only"): "Console reason."
        }
        self.assertEqual(
            resolve_skip_reason(
                r"Tests\\Feature\\ExampleTest",
                "test_mysql_only",
                "JUnit reason.",
                "",
                reasons,
            ),
            "JUnit reason.",
        )


if __name__ == "__main__":
    unittest.main()
