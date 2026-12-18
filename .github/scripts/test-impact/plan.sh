#!/usr/bin/env bash
#
# Decides whether a push to main needs a new test impact map.
#
# A map is worth keeping for a while: the consumers accept one up to 50 commits
# behind, and recording it takes about 70 runner-minutes on 2 of the organisation's
# jobs. A push records a new map only when the last one is 15 commits or more behind
# the head, or 24 hours or more old, or when there is none. A brake comes first:
# when 2 runs failed in the last 6 hours, a push does not start a third one.
#
#   plan.sh decide <commits behind or ""> <age in hours or ""> <failed runs>
#                                     prints "record", "skip" or "brake"
#   plan.sh push                      reads the last map of main and the recent runs
#                                     (GH_TOKEN, GITHUB_REPOSITORY, full history) and
#                                     prints the same
#
# `decide` is pure: the workflow runs it on fixed cases in the pull request. When
# GitHub cannot be read, `push` says "record" (a map that is too fresh costs less than
# no map) and warns.
set -euo pipefail

readonly MAX_COMMITS=15
readonly MAX_HOURS=24
readonly BRAKE_FAILURES=2
readonly BRAKE_HOURS=6

decide() {
  local behind=$1 age=$2 failures=${3:-0}
  if [ "$failures" -ge "$BRAKE_FAILURES" ]; then
    echo brake
  elif [ -z "$behind" ] || [ -z "$age" ]; then
    echo record
  elif [ "$behind" -lt "$MAX_COMMITS" ] && [ "$age" -lt "$MAX_HOURS" ]; then
    echo skip
  else
    echo record
  fi
}

# The newest map of a run on main that is still downloadable, as "<sha> <created_at>".
# The artifacts are read, not the green runs: a run that skipped the recording is green
# without one. Prints nothing when there is none; fails when GitHub cannot be read.
last_map() {
  gh api "repos/$GITHUB_REPOSITORY/actions/artifacts?name=test-impact-map&per_page=30" \
    --jq '[.artifacts[] | select(.expired == false and .workflow_run.head_branch == "main")][0] | select(. != null) | "\(.workflow_run.head_sha) \(.created_at)"'
}

# Runs of this workflow on main that failed in the last hours.
recent_failures() {
  gh run list --repo "$GITHUB_REPOSITORY" --workflow test-impact-map.yml --branch main --event push --limit 20 \
    --json conclusion,createdAt \
    --jq "[.[] | select(.conclusion == \"failure\" and ((.createdAt | fromdateiso8601) > (now - $BRAKE_HOURS * 3600)))] | length"
}

case "${1:-}" in
  decide)
    decide "${2:-}" "${3:-}" "${4:-0}"
    ;;
  push)
    behind=
    age=
    failures=0
    if ! failures=$(recent_failures); then
      echo "::warning title=Impact map::Cannot read the recent runs: the brake is not applied." >&2
      failures=0
    fi
    if ! found=$(last_map); then
      echo "::warning title=Impact map::Cannot read the artifacts: a new map is recorded." >&2
      found=
    fi
    if [ -n "$found" ]; then
      read -r sha created <<< "$found"
      if behind=$(git rev-list --count "$sha..HEAD" 2>/dev/null); then
        age=$(( ($(date -u +%s) - $(date -u -d "$created" +%s)) / 3600 ))
      else
        behind=
      fi
      echo "Last map: $sha, ${behind:-unknown} commits behind, ${age:-unknown} h old; $failures failed runs in $BRAKE_HOURS h." >&2
    else
      echo "No map to reuse; $failures failed runs in $BRAKE_HOURS h." >&2
    fi
    decide "$behind" "$age" "$failures"
    ;;
  *)
    echo "usage: plan.sh decide <commits> <hours> <failures> | plan.sh push" >&2
    exit 2
    ;;
esac
