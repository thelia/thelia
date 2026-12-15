#!/usr/bin/env bash
#
# Decides whether a push to main needs a new test impact map.
#
# A map is worth keeping for a while: the consumers accept one up to 50 commits
# behind, and recording it takes about 70 runner-minutes on 2 of the organisation's
# jobs. A push records a new map only when the last one is 15 commits or more behind
# the head, or 24 hours or more old, or when there is none.
#
#   plan.sh decide <commits behind or ""> <age in hours or "">   prints "record" or "skip"
#   plan.sh push                                                  reads the last map of main
#                                                                 (GH_TOKEN, GITHUB_REPOSITORY,
#                                                                 full history) and prints the same
#
# `decide` is pure: the workflow runs it on fixed cases in the pull request.
set -euo pipefail

readonly MAX_COMMITS=15
readonly MAX_HOURS=24

decide() {
  local behind=$1 age=$2
  if [ -z "$behind" ] || [ -z "$age" ]; then
    echo record
  elif [ "$behind" -lt "$MAX_COMMITS" ] && [ "$age" -lt "$MAX_HOURS" ]; then
    echo skip
  else
    echo record
  fi
}

last_map() {
  # Runs that skipped the recording are green too: only a run that kept the artifact counts.
  local id sha artifact
  for id in $(gh run list --repo "$GITHUB_REPOSITORY" --workflow test-impact-map.yml --branch main --status success --event push --limit 10 --json databaseId --jq '.[].databaseId'); do
    artifact=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$id/artifacts" --jq '[.artifacts[] | select(.name == "test-impact-map" and .expired == false)][0] | select(. != null) | .created_at') || continue
    [ -n "$artifact" ] || continue
    sha=$(gh run view "$id" --repo "$GITHUB_REPOSITORY" --json headSha --jq .headSha)
    echo "$sha $artifact"
    return 0
  done
  return 1
}

case "${1:-}" in
  decide)
    decide "${2:-}" "${3:-}"
    ;;
  push)
    behind=
    age=
    if found=$(last_map); then
      read -r sha created <<< "$found"
      if behind=$(git rev-list --count "$sha..HEAD" 2>/dev/null); then
        age=$(( ($(date -u +%s) - $(date -u -d "$created" +%s)) / 3600 ))
      else
        behind=
      fi
      echo "Last map: $sha, ${behind:-unknown} commits behind, ${age:-unknown} h old." >&2
    else
      echo "No map to reuse." >&2
    fi
    decide "$behind" "$age"
    ;;
  *)
    echo "usage: plan.sh decide <commits> <hours> | plan.sh push" >&2
    exit 2
    ;;
esac
