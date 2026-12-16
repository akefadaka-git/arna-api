#!/usr/bin/env python3
"""Check added source comments for excessive prose."""
from __future__ import annotations

import argparse
import re
import subprocess
import sys

SOURCE_GLOBS = (
    "*.php", "*.js", "*.jsx", "*.ts", "*.tsx", "*.vue", "*.css", "*.scss",
    "*.sql", "*.sh", "*.py", "*.go", "*.java", "*.kt", "*.swift", "*.rb",
)
COMMENT_PREFIX = re.compile(r"^(?://|#|/\*|\*|\*/|<!--|-->|--)(?:\s|$)")
DOC_TAG = re.compile(r"^(?:/\*+|\*/|\*\s*@|@|\s*\*\s*$)")
DIRECTIVE = re.compile(
    r"(?:SPDX-License-Identifier|Copyright|eslint-|ts-ignore|ts-expect-error|"
    r"prettier-ignore|phpstan-|phpcs:|noinspection|region\b|endregion\b)",
    re.IGNORECASE,
)
NUMBERED_HEADER = re.compile(r"^(?://|#|/\*|\*|<!--)\s*\d{2}\.\s+\S")


def run_diff(base: str, head: str) -> str:
    command = ["git", "diff", "--no-ext-diff", "--unified=0", f"{base}...{head}", "--"]
    command.extend(SOURCE_GLOBS)
    return subprocess.run(command, check=True, text=True, capture_output=True).stdout


def added_comment(line: str) -> bool:
    value = line[1:].strip()
    if not value or not COMMENT_PREFIX.match(value):
        return False
    return True


def check(diff: str) -> list[str]:
    failures: list[str] = []
    path = ""
    block: list[str] = []

    def validate() -> None:
        if not block:
            return
        meaningful = [line for line in block if line and not DOC_TAG.match(line) and not DIRECTIVE.search(line)]
        if any(len(line) > 140 for line in meaningful):
            failures.append(f"{path}: comment line exceeds 140 characters")
        if len(meaningful) > 3 and not any(DOC_TAG.match(line) for line in block):
            failures.append(f"{path}: {len(meaningful)} consecutive prose comment lines; keep comments to 1-3 brief lines")
        block.clear()

    for raw in diff.splitlines():
        if raw.startswith("+++ b/"):
            validate()
            path = raw[6:]
        elif raw.startswith("+") and not raw.startswith("+++"):
            if added_comment(raw):
                value = raw[1:].strip()
                if NUMBERED_HEADER.match(value) or DIRECTIVE.search(value):
                    validate()
                    if len(value) > 140:
                        failures.append(f"{path}: comment line exceeds 140 characters")
                else:
                    block.append(value)
            else:
                validate()
        elif raw.startswith((" ", "-", "\\", "@@")):
            validate()
    validate()
    return failures


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", required=True)
    parser.add_argument("--head", required=True)
    args = parser.parse_args()
    diff = run_diff(args.base, args.head)
    failures = check(diff)
    if failures:
        for failure in failures:
            print(f"::error::{failure}")
        return 1
    print("Comment policy passed: added comments are concise and numbered headers are permitted.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
