#!/usr/bin/env bash
#
# PocketMine-Fenix: checks that every GitHub Action pinned as "uses: owner/repo@<40-hex SHA> #<tag>" in the workflows
# is exactly the commit that <tag> points to in owner/repo itself (annotated tags are followed to their commit).
# Use it before merging a Dependabot "github-actions" pull request (see UPSTREAM.md, "Pinned GitHub Actions").
#
# It fails closed: every "uses:" (quoted or not) that is not a local "./" path must end up verified, or reported as
#   NOT PINNED  not pinned by a full commit SHA (a docker:// image: not pinned by @sha256 digest)
#   UNVERIFIED  pinned, but it cannot be checked: no "#<tag>" comment, a name or tag with unexpected characters
#               (only A-Z a-z 0-9 . _ + - are accepted, and never ".."), or a line it cannot read
#   MISMATCH    the tag does not point to the pinned commit in owner/repo, or the tag could not be resolved
#               (missing tag, network error, rate limit)
# A missing workflows folder, one without workflow files, or nothing verified at all is an ERROR too.
#
# usage: tools/fenix-check-action-pins.sh [workflows directory, default .github/workflows]
# needs: gh (authenticated or not; read-only API calls)
# exit code: 0 when every pin matches its tag, 1 otherwise
# test: tests/phpunit/fenix/tools/check-action-pins-test.sh (offline, with a stub gh)

set -u

WORKFLOWS="${1:-.github/workflows}"
status=0
checked=0

if [ ! -d "$WORKFLOWS" ]; then
	echo "ERROR     $WORKFLOWS is not a directory: nothing was checked"
	exit 1
fi
files=()
while IFS= read -r -d '' file; do
	files+=("$file")
done < <(find "$WORKFLOWS" -type f \( -name '*.yml' -o -name '*.yaml' \) -print0)
if [ "${#files[@]}" -eq 0 ]; then
	echo "ERROR     no workflow files (*.yml, *.yaml) in $WORKFLOWS: nothing was checked"
	exit 1
fi

q="'"
# a "uses" key anywhere on a line, quoted or not, with any blanks before its colon
key_re="(^|[^A-Za-z0-9_-])[\"$q]?uses[\"$q]?[[:space:]]*:"
# the form a step or a job uses: "[- ]uses: value [#comment]"
line_re="^(-[[:space:]]+)?[\"$q]?uses[\"$q]?[[:space:]]*:[[:space:]]*(.*)$"
double_quoted_re='^"([^"]*)"(.*)$'
single_quoted_re="^$q([^$q]*)$q(.*)\$"
plain_re='^([^[:space:]]+)(.*)$'
comment_re='^[[:space:]]*#[[:space:]]*([^[:space:]]*)'
blank_re='^[[:space:]]*$'
pinned_re='^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)((/[A-Za-z0-9_.-]+)*)@([0-9a-f]{40})$'
tag_re='^[A-Za-z0-9._+-]+$'
digest_re='^docker://[^@[:space:]]+@sha256:[0-9a-f]{64}$'
tag_object_re='^tag ([0-9a-f]{40})$'
commit_object_re='^commit ([0-9a-f]{40})$'

# resolve <owner/repo> <tag>: prints the commit the tag points to in that repository, following annotated tags;
# fails on anything else (missing tag, network error, rate limit, an unexpected answer)
resolve(){
	local obj depth=0
	obj="$(gh api "repos/$1/git/ref/tags/$2" --jq '.object.type + " " + .object.sha' 2> /dev/null)" || return 1
	while [[ $obj =~ $tag_object_re ]]; do
		depth=$((depth + 1))
		[ "$depth" -le 5 ] || return 1
		obj="$(gh api "repos/$1/git/tags/${BASH_REMATCH[1]}" --jq '.object.type + " " + .object.sha' 2> /dev/null)" || return 1
	done
	[[ $obj =~ $commit_object_re ]] || return 1
	printf '%s' "${BASH_REMATCH[1]}"
}

report(){
	printf '%s  %s\n' "$1" "$2"
	status=1
}

# every distinct "uses" line, without its indentation and list dash; lines that are only a YAML comment are skipped
while IFS= read -r line; do
	if ! [[ $line =~ $line_re ]]; then
		report UNVERIFIED "cannot read this line: $line"
		continue
	fi
	rest="${BASH_REMATCH[2]}"
	if [[ $rest =~ $double_quoted_re ]] || [[ $rest =~ $single_quoted_re ]] || [[ $rest =~ $plain_re ]]; then
		value="${BASH_REMATCH[1]}"
		after="${BASH_REMATCH[2]}"
	else
		report UNVERIFIED "no value on the same line as the key: $line"
		continue
	fi
	tag=""
	if [[ $after =~ $comment_re ]]; then
		tag="${BASH_REMATCH[1]}"
	elif ! [[ $after =~ $blank_re ]]; then
		report UNVERIFIED "$value: unexpected text after the value: $line"
		continue
	fi

	if [[ $value == ./* ]]; then
		continue
	elif [[ $value == docker://* ]]; then
		if [[ $value =~ $digest_re ]]; then
			checked=$((checked + 1))
			echo "OK        $value (pinned by digest)"
		else
			report "NOT PINNED" "$value (a docker image must be pinned by @sha256 digest)"
		fi
		continue
	elif ! [[ $value =~ $pinned_re ]]; then
		report "NOT PINNED" "$value"
		continue
	fi
	repo="${BASH_REMATCH[1]}/${BASH_REMATCH[2]}"
	action="$repo${BASH_REMATCH[3]}"
	sha="${BASH_REMATCH[5]}"
	if [[ "/$action/" == *..* ]] || [[ "/$action/" == */./* ]]; then
		report UNVERIFIED "$value: '.' or '..' in the name"
	elif [ -z "$tag" ]; then
		report UNVERIFIED "$value: no #<tag> comment to verify the commit against"
	elif ! [[ $tag =~ $tag_re ]] || [[ $tag == *..* ]]; then
		report UNVERIFIED "$value: tag '$tag' has characters other than A-Z a-z 0-9 . _ + - (or '..')"
	else
		checked=$((checked + 1))
		if commit="$(resolve "$repo" "$tag")" && [ "$commit" == "$sha" ]; then
			echo "OK        $action $tag $sha"
		elif [ -n "$commit" ]; then
			report MISMATCH "$action $tag: pinned $sha, but the tag in $repo points to $commit"
		else
			report MISMATCH "$action $tag: pinned $sha, but the tag could not be resolved in $repo (missing tag, network error or rate limit)"
		fi
	fi
done < <(grep -hE "$key_re" "${files[@]}" | tr -d '\r' | grep -vE '^[[:space:]]*#' | sed -E 's/^[[:space:]]*(-[[:space:]]+)?//' | sort -u)

echo "$checked pinned actions checked."
if [ "$checked" -eq 0 ]; then
	echo "ERROR     no pinned action was verified in $WORKFLOWS"
	status=1
fi
exit $status
