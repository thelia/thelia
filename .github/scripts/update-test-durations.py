#!/usr/bin/env python3
"""Write the duration of each integration, api and back-office theme test file, in seconds, from the
JUnit reports of a green run of main: the input of `bin/test-shard --durations`,
which balances the shards of the CI by time.

Usage:
  gh run download <run id> --repo thelia/thelia --pattern 'junit-php8.3-*' --dir /tmp/junit
  python3 .github/scripts/update-test-durations.py .github/test-durations.json /tmp/junit

The shards stay correct when the file is out of date (a new test file counts for
the median duration), only less even: refresh it when a shard drifts from the others.
"""
import json
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

if len(sys.argv) < 3:
    sys.exit("Usage: update-test-durations.py <output.json> <junit directory>...")

durations = {}
for directory in sys.argv[2:]:
    if not Path(directory).is_dir():
        sys.exit(f'"{directory}" is not a directory.')
    for report in sorted(Path(directory).rglob("*.xml")):
        for case in ET.parse(report).getroot().iter("testcase"):
            # The reports of the CI carry absolute paths of the runner: keep the path from
            # the project root (the theme sits in templates/, the other suites in tests/).
            file = case.get("file") or ""
            position = file.find("/templates/backOffice/default-twig/tests/")
            if position < 0:
                position = file.find("/tests/")
            if position < 0:
                continue
            path = file[position + 1:]
            if path.startswith(("tests/Integration/", "tests/Api/", "templates/backOffice/default-twig/tests/")):
                durations[path] = durations.get(path, 0.0) + float(case.get("time") or 0)

if not durations:
    sys.exit("No integration, api or theme test found in the reports.")

with open(sys.argv[1], "w") as output:
    json.dump({path: round(durations[path], 2) for path in sorted(durations)}, output, indent=2)
    output.write("\n")
print(f"{len(durations)} test files, {sum(durations.values()):.0f} s in total, written to {sys.argv[1]}")
