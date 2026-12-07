#!/usr/bin/env bash
#
# Tells whether a commit is tested: a run of the test workflow, in the merge
# queue or on a push, reported the three required checks of main on it, all
# green. A run by hand does not count: it may test the commit against branches
# of other packages that are not released.
#
# A commit merged through the merge queue is tested there: the queue runs the
# test workflow on the very commit that main then points to. The run that
# follows the push to main reads this to replay only what the queue did not
# play, and the split workflow reads it before publishing the tip of main.
#
# Usage: commit-is-tested.sh <owner/repo> <sha>
# Environment: GH_TOKEN, a token that can read the workflow runs of the
# repository.
#
# Exit codes: 0 tested, 1 not tested (no such run reported the three checks
# green), 2 error (bad argument, API failure). One line on stdout says why.

set -euo pipefail

# The check names the branch protection of main requires. They are reported by
# the `ci` job of .github/workflows/test.yml: keep both lists in step.
readonly REQUIRED_CHECKS=(
    'CI (coding standard, static analysis, tests) (8.3)'
    'CI (coding standard, static analysis, tests) (8.4)'
    'CI (coding standard, static analysis, tests) (8.5)'
)

error() {
    echo "error: $*"
    exit 2
}

[[ $# -eq 2 ]] || error "usage: $0 <owner/repo> <sha>"
readonly repository="$1" sha="$2"
[[ "$repository" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || error "not a repository: $repository"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || error "not a full commit id: $sha"

readonly WORKFLOW='.github/workflows/test.yml'

if ! runs="$(gh api --method GET "repos/$repository/actions/runs" -f head_sha="$sha" -f per_page=100 \
    --jq "[.workflow_runs[] | select(.path == \"$WORKFLOW\" and (.event == \"merge_group\" or .event == \"push\") and .status == \"completed\") | {id, event}]" 2>&1)"; then
    error "cannot read the runs of $sha: ${runs//$'\n'/ }"
fi

required="$(printf '%s\n' "${REQUIRED_CHECKS[@]}" | jq -R . | jq -s .)"

while IFS=$'\t' read -r run event; do
    [[ -n "$run" ]] || continue
    # The `ci` job of a run that did not play every version is skipped, under
    # a name that is none of the required ones: such a run reports none.
    if ! green="$(gh api --method GET "repos/$repository/actions/runs/$run/jobs" -f filter=latest -f per_page=100 \
        --jq "[.jobs[] | select(.conclusion == \"success\") | .name]" 2>&1)"; then
        error "cannot read the jobs of run $run: ${green//$'\n'/ }"
    fi
    if [[ "$(jq --argjson required "$required" '($required - .) | length' <<< "$green")" -eq 0 ]]; then
        echo "tested: $sha carries the ${#REQUIRED_CHECKS[@]} required checks, all green, from run $run ($event)"
        exit 0
    fi
done < <(jq -r '.[] | [.id, .event] | @tsv' <<< "$runs")

echo "not tested: none of the $(jq 'length' <<< "$runs") run(s) of the merge queue or of a push on $sha reported the ${#REQUIRED_CHECKS[@]} required checks green"
exit 1
