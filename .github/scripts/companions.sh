#!/usr/bin/env bash
#
# Mounts the packages a change spans besides the core (a theme, a module) from
# their own branch, for a run started by hand (workflow_dispatch). A change that
# touches the core and a theme is only proven when the suites run with both
# branches, a fork's included.
#
# The list comes from the `companions` input, a JSON array; the empty string
# mounts nothing:
#
#   [{"package": "thelia/flexy",
#     "repo": "https://github.com/someone/flexy.git",
#     "branch": "fix/cart-total",
#     "alias": "1.99.0",
#     "sha": "0123456789abcdef0123456789abcdef01234567"}]
#
# package, repo and branch are required. alias keeps a released constraint on
# the package satisfiable (`dev-<branch> as <alias>`); without it the bare
# branch is required. sha, when given, is the commit the branch must be at: the
# check fails if the branch moved since the run was asked for.
#
#   companions.sh mount   declares one VCS repository per entry and requires
#                         each package from its branch (composer.json only,
#                         before `composer update`)
#   companions.sh check   after the install: each package came from its branch,
#                         at `sha` when given
#
# The input is read from the COMPANIONS environment variable, never expanded in
# the workflow, and every field is validated before anything runs or is printed:
# a rejected value is never echoed to the log.
set -euo pipefail

mode="${1:-}"
input="${COMPANIONS:-}"

fail() {
  echo "::error title=Companions::$*"
  exit 1
}

case "$mode" in mount|check) ;; *) fail "usage: companions.sh mount|check" ;; esac

if [ -z "$input" ]; then
  echo "No companion to mount."
  exit 0
fi

jq -e 'type == "array" and length > 0 and length <= 10' <<< "$input" > /dev/null 2>&1 \
  || fail "the companions input must be a JSON array of 1 to 10 objects"

count=$(jq 'length' <<< "$input")
packages=()
repos=()
branches=()
aliases=()
shas=()

for i in $(seq 0 $((count - 1))); do
  entry=$(jq -c ".[$i]" <<< "$input")
  jq -e 'type == "object" and ((keys - ["package", "repo", "branch", "alias", "sha"]) | length == 0)
         and ([.[] | type == "string"] | all)' <<< "$entry" > /dev/null \
    || fail "entry $i: an object of strings with the keys package, repo, branch, alias, sha is expected"
  package=$(jq -r '.package // ""' <<< "$entry")
  repo=$(jq -r '.repo // ""' <<< "$entry")
  branch=$(jq -r '.branch // ""' <<< "$entry")
  alias=$(jq -r '.alias // ""' <<< "$entry")
  sha=$(jq -r '.sha // ""' <<< "$entry")

  [[ "$package" =~ ^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$ ]] \
    || fail "entry $i: package is not a Composer package name (vendor/name)"
  [[ "$repo" =~ ^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\.git$ ]] \
    || fail "entry $i: repo is not https://github.com/<owner>/<repository>.git"
  [[ "$branch" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ ]] && git check-ref-format --branch "$branch" > /dev/null 2>&1 \
    || fail "entry $i: branch is not a valid branch name"
  [[ -z "$alias" || "$alias" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || fail "entry $i: alias is not a version (major.minor.patch)"
  [[ -z "$sha" || "$sha" =~ ^[0-9a-f]{40}$ ]] \
    || fail "entry $i: sha is not a full commit hash"
  for known in "${packages[@]}"; do
    [ "$known" != "$package" ] || fail "entry $i: $package is listed twice"
  done

  packages+=("$package")
  repos+=("$repo")
  branches+=("$branch")
  aliases+=("$alias")
  shas+=("$sha")
done

if [ "$mode" = mount ]; then
  for i in "${!packages[@]}"; do
    # Not canonical: a fork that lacks a branch another constraint needs does
    # not hide the package published on Packagist. No API: Composer clones the
    # repository with git instead of asking the GitHub API for every branch and
    # tag, which in every job of the matrix used up the API quota of the token.
    composer config "repositories.companion-$i" \
      "$(jq -nc --arg url "${repos[$i]}" '{type: "vcs", url: $url, canonical: false, "no-api": true}')"
    constraint="${packages[$i]}:dev-${branches[$i]}"
    [ -z "${aliases[$i]}" ] || constraint="$constraint as ${aliases[$i]}"
    echo "${packages[$i]} <- ${repos[$i]} ${branches[$i]}${shas[$i]:+ at ${shas[$i]}}"
    composer require --no-update --no-scripts --no-audit "$constraint"
  done
  exit 0
fi

for i in "${!packages[@]}"; do
  info=$(composer show "${packages[$i]}" --format=json)
  version=$(jq -r '.versions[0] // ""' <<< "$info")
  reference=$(jq -r '.source.reference // .dist.reference // ""' <<< "$info")
  expected="${shas[$i]}"
  if [ -z "$expected" ]; then
    expected=$(git ls-remote "${repos[$i]}" "refs/heads/${branches[$i]}" | cut -f1)
  fi
  echo "${packages[$i]} -> $version ($reference) from ${repos[$i]} ${branches[$i]}, expected $expected"
  case "$version" in dev-*|*-dev) ;; *) fail "${packages[$i]} resolved to $version, expected its branch ${branches[$i]}" ;; esac
  [ -n "$expected" ] || fail "${packages[$i]}: branch ${branches[$i]} not found on ${repos[$i]}"
  [ "$reference" = "$expected" ] \
    || fail "${packages[$i]} is at $reference, expected $expected (the tip of ${branches[$i]} on ${repos[$i]})"
done
