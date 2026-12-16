#!/usr/bin/env python3
"""Validate PHPUnit JUnit evidence and preserve console skip explanations."""

from __future__ import annotations

import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path


SKIP_HEADER = re.compile(r"^\s*\d+\)\s+(.+::\S+)\s*$")
SKIP_TERMINATORS = ("There was ", "There were ", "OK", "FAILURES!", "ERRORS!", "Tests:")


def normalize_classname(classname: str) -> str:
    """Canonicalize PHP namespace separators and dotted JUnit namespaces."""
    return classname.strip().replace("\\", ".")


def parse_console_skip_reasons(console_text: str) -> dict[tuple[str, str], str]:
    """Map (canonical classname, method) to the exact displayed skip reason."""
    lines = console_text.splitlines()
    reasons: dict[tuple[str, str], str] = {}
    for index, line in enumerate(lines):
        match = SKIP_HEADER.match(line)
        if not match:
            continue

        identity = match.group(1).strip()
        classname, method = identity.rsplit("::", 1)
        details: list[str] = []
        for following in lines[index + 1 :]:
            candidate = following.strip()
            if (
                not candidate
                or SKIP_HEADER.match(candidate)
                or candidate.startswith(SKIP_TERMINATORS)
            ):
                break
            details.append(candidate)

        if details:
            reasons[(normalize_classname(classname), method)] = " ".join(details)
    return reasons


def resolve_skip_reason(
    classname: str,
    method: str,
    junit_message: str,
    junit_detail: str,
    console_reasons: dict[tuple[str, str], str],
) -> str:
    """Prefer a reason embedded in JUnit; otherwise match normalized identity."""
    reason = junit_message.strip()
    detail = junit_detail.strip()
    if detail:
        reason = f"{reason}: {detail}" if reason else detail
    if reason:
        return " ".join(reason.split())
    return console_reasons.get((normalize_classname(classname), method), "")


def validate(junit_path: Path, console_path: Path) -> int:
    root = ET.parse(junit_path).getroot()
    cases = list(root.iter("testcase"))
    failures = [case for case in cases if case.find("failure") is not None]
    errors = [case for case in cases if case.find("error") is not None]
    skipped = [
        (case, item)
        for case in cases
        for item in case.findall("skipped")
    ]
    console_reasons = parse_console_skip_reasons(
        console_path.read_text(encoding="utf-8", errors="replace")
    )

    print(
        f"PHPUNIT_EVIDENCE cases={len(cases)} failures={len(failures)} "
        f"errors={len(errors)} skipped={len(skipped)}"
    )

    missing_reasons: list[str] = []
    for case, item in skipped:
        classname = case.attrib.get("classname") or case.attrib.get("class") or "<unknown-class>"
        method = case.attrib.get("name", "<unknown-test>")
        identity = f"{classname}::{method}"
        reason = resolve_skip_reason(
            classname,
            method,
            item.attrib.get("message", ""),
            item.text or "",
            console_reasons,
        )
        if not reason:
            missing_reasons.append(identity)
            reason = "MISSING: PHPUnit supplied no skip reason in JUnit or console output."
        print(f"PHPUNIT_SKIPPED {identity} | reason: {reason}")

    if not cases or failures or errors or missing_reasons:
        failure_names = [
            f"{case.attrib.get('classname', '?')}::{case.attrib.get('name', '?')}"
            for case in failures
        ]
        error_names = [
            f"{case.attrib.get('classname', '?')}::{case.attrib.get('name', '?')}"
            for case in errors
        ]
        print(
            "Invalid PHPUnit evidence: "
            f"cases={len(cases)} failures={failure_names} "
            f"errors={error_names} missing_skip_reasons={missing_reasons}",
            file=sys.stderr,
        )
        return 1

    print(
        f"PHPUNIT_EVIDENCE_PASS cases={len(cases)} "
        f"failures=0 errors=0 skipped={len(skipped)} reasons=complete"
    )
    return 0


if __name__ == "__main__":
    junit = Path(sys.argv[1]) if len(sys.argv) > 1 else Path("storage/logs/phpunit-junit.xml")
    console = Path(sys.argv[2]) if len(sys.argv) > 2 else Path("storage/logs/phpunit-console.log")
    raise SystemExit(validate(junit, console))
