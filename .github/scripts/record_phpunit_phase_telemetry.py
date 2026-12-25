#!/usr/bin/env python3
"""Stream PHPUnit --debug output while recording structured per-test phase events."""

from __future__ import annotations

import argparse
import json
import re
import sys
from datetime import datetime, timezone
from pathlib import Path

EVENT = re.compile(
    r"^(Test Preparation Started|Test Prepared|Test Passed|Test Failed|"
    r"Test Errored|Test Skipped|Test Finished) \\((.+)\\)$"
)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--output", required=True, type=Path)
    args = parser.parse_args()
    args.output.parent.mkdir(parents=True, exist_ok=True)
    event_index = 0

    with args.output.open("a", encoding="utf-8") as stream:
        for raw in sys.stdin:
            sys.stdout.write(raw)
            sys.stdout.flush()
            line = re.sub(r"\\x1b\\[[0-9;]*m", "", raw.rstrip("\\r\\n")).strip()
            match = EVENT.match(line)
            if not match:
                continue
            event_index += 1
            phase, test_id = match.groups()
            record = {
                "event_index": event_index,
                "observed_at_utc": datetime.now(timezone.utc).isoformat(timespec="milliseconds"),
                "phase": phase,
                "test_id": test_id,
            }
            stream.write(json.dumps(record, ensure_ascii=False) + "\\n")
            stream.flush()

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
