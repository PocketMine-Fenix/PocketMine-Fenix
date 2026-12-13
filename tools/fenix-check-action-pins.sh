#!/usr/bin/env bash
#
# PocketMine-Fenix: checks that every GitHub Action pinned as "uses: owner/repo@<40-hex SHA> #<tag>" in the workflows
# is exactly the commit that <tag> points to in owner/repo itself (annotated tags are followed to their commit).
# Use it before merging a Dependabot "github-actions" pull request (see UPSTREAM.md, "Pinned GitHub Actions").
#
# usage: tools/fenix-check-action-pins.sh [workflows directory, default .github/workflows]
# needs: gh (authenticated or not; read-only API calls)
# exit code: 0 when every pin matches its tag, 1 otherwise

set -u

WORKFLOWS="${1:-.github/workflows}"
status=0
checked=0

while read -r _ ref comment; do
	action="${ref%@*}"
	sha="${ref#*@}"
	tag="${comment#\#}"
	repo="$(printf '%s' "$action" | cut -d/ -f1-2)"
	obj="$(gh api "repos/$repo/git/ref/tags/$tag" --jq '.object.type + " " + .object.sha' 2> /dev/null)"
	if [ "${obj%% *}" == "tag" ]; then
		obj="commit $(gh api "repos/$repo/git/tags/${obj#* }" --jq '.object.sha' 2> /dev/null)"
	fi
	checked=$((checked + 1))
	if [ -n "$obj" ] && [ "${obj#* }" == "$sha" ]; then
		echo "OK        $action $tag $sha"
	else
		echo "MISMATCH  $action $tag: pinned $sha, but the tag in $repo points to '${obj#* }'"
		status=1
	fi
done < <(grep -rhoE 'uses: [A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(/[^@ ]+)?@[0-9a-f]{40} *#[^ ]+' "$WORKFLOWS" | sort -u)

# an action from another repository that is not pinned this way is also a problem (local "./..." workflows are fine)
unpinned="$(grep -rhoE 'uses: [^ ]+' "$WORKFLOWS" | grep -vE '^uses: \./' | grep -vE '@[0-9a-f]{40}' | sort -u)"
if [ -n "$unpinned" ]; then
	echo "NOT PINNED by commit SHA:"
	echo "$unpinned"
	status=1
fi

echo "$checked pinned actions checked."
exit $status
