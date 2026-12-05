#!/usr/bin/env bash
#
# Plan tags and GitHub Release notes for version headings in CHANGELOG.md.
# Version X.Y.Z (`## [X.Y.Z]`) is bound to the first commit of <ref>'s first-parent history that adds
# that heading. Release notes come from that commit's section of CHANGELOG.md. An existing tag must
# point at that exact commit; mismatched tags are refused.
#
# Usage: scripts/release-plan.sh [--dry-run] [--ref <rev>] [--notes-dir <dir>] [--expect <version>] [<version>...]
# Prints `<version> <commit> untagged|tagged|refused` per version (unless --dry-run).

set -euo pipefail

dry_run=false
ref=HEAD
notes_dir=''
expect=''
versions=()

while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) dry_run=true ;;
        --ref) ref="$2"; shift ;;
        --notes-dir) notes_dir="$2"; shift ;;
        --expect) expect="$2"; shift ;;
        -*)
            echo "usage: $0 [--dry-run] [--ref <rev>] [--notes-dir <dir>] [--expect <version>] [<version>...]" >&2
            exit 2
            ;;
        *) versions+=("$1") ;;
    esac
    shift
done

error() {
    if [ "${GITHUB_ACTIONS:-}" = true ]; then
        echo "::error::$1" >&2
    else
        echo "error: $1" >&2
    fi
}

ref=$(git rev-parse --verify -q "$ref^{commit}") || {
    error "no commit $ref"
    exit 2
}

if [ -n "$expect" ] && ! [[ $expect =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    error "--expect $expect: version must match X.Y.Z"
    exit 2
fi

if [ -n "$expect" ] && ! git cat-file -e "$ref:CHANGELOG.md" 2>/dev/null; then
    error "$expect: CHANGELOG.md is absent at $ref"
    exit 1
fi

if [ ${#versions[@]} -eq 0 ] && git cat-file -e "$ref:CHANGELOG.md" 2>/dev/null; then
    mapfile -t versions < <(git show "$ref:CHANGELOG.md" | sed -nE 's/^## \[([0-9]+\.[0-9]+\.[0-9]+)\].*/\1/p')
fi

[ -z "$notes_dir" ] || mkdir -p "$notes_dir"

notes() {
    git show "$2:CHANGELOG.md" \
        | awk -v h="## [$1]" 'done { next } index($0, h) == 1 { on = 1; next }
            on && (/^## \[/ || /^\[[^]]+\]: /) { done = 1; next } on'
}

refused=0
first=''
first_commit=''
first_state=''

for version in "${versions[@]}"; do
    commit=$(git log "$ref" --first-parent --diff-merges=first-parent --no-patch --reverse --format=%H \
        -S"## [$version]" -- CHANGELOG.md | sed -n 1p)

    tag_state='no'
    tagged=''
    if git rev-parse -q --verify "refs/tags/$version" >/dev/null; then
        kind=$(git cat-file -t "refs/tags/$version")
        if [ "$kind" = tag ]; then
            kind=annotated
        else
            kind=lightweight
        fi
        tagged=$(git rev-parse -q --verify "refs/tags/$version^{commit}" || echo 'no commit')
        tag_state="yes, $kind, at $tagged"
    fi

    if [ -z "$commit" ]; then
        state=refused
        decision="refused: no commit of $ref's first-parent history adds the heading of $version"
    elif [ -z "$tagged" ]; then
        state=untagged
        decision="verify the archive install of $commit, tag it $version, and publish the release"
    elif [ "$tagged" = "$commit" ]; then
        state=tagged
        decision="tag matches commit: publish the release"
    else
        state=refused
        decision="refused: tag $version points at $tagged, not at $commit"
    fi

    if [ "$state" = refused ]; then
        error "$version: ${decision#refused: }"
        refused=1
    fi

    if [ -z "$first" ]; then
        first=$version
        first_commit=$commit
        first_state=$state
    fi

    if $dry_run; then
        echo "tag:            $version"
        if [ -n "$commit" ]; then
            echo "commit:         $commit $(git log -1 --format=%s "$commit")"
        else
            echo "commit:         none"
        fi
        echo "tag exists:     $tag_state"
        echo "decision:       $decision"
        if [ -n "$commit" ]; then
            echo "notes (CHANGELOG.md at ${commit:0:12}):"
            notes "$version" "$commit" | sed 's/^/    /'
        fi
        echo
    else
        echo "$version ${commit:-none} $state"
    fi

    if [ -n "$notes_dir" ] && [ -n "$commit" ]; then
        notes "$version" "$commit" > "$notes_dir/$version.md"
    fi
done

if [ -n "$expect" ]; then
    if [ "$first" != "$expect" ]; then
        error "expected $expect, but first planned version at ${ref:0:12} is ${first:-none}"
        refused=1
    elif [ "$first_state" = tagged ]; then
        error "$expect is already tagged"
        refused=1
    elif [ "$first_state" != untagged ]; then
        error "$expect is refused"
        refused=1
    elif [ "$first_commit" != "$ref" ]; then
        error "$expect heading was added by ${first_commit:0:12}, not ${ref:0:12}"
        refused=1
    else
        section=$(notes "$expect" "$first_commit")
        if ! [[ $section =~ [^[:space:]] ]]; then
            error "$expect has empty release notes at ${first_commit:0:12}"
            refused=1
        fi
    fi
fi

exit "$refused"
