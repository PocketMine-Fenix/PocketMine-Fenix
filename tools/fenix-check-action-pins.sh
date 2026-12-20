#!/usr/bin/env bash
#
# PocketMine-Fenix: checks that every GitHub Action pinned as "uses: owner/repo@<40-hex SHA> #<tag>" in the workflows
# is exactly the commit that <tag> points to in owner/repo itself (annotated tags are followed to their commit).
# Use it before merging a Dependabot "github-actions" pull request (see UPSTREAM.md, "Pinned GitHub Actions").
#
# What an OK line proves: "this SHA is what this tag points to in the repository named on the line". It does not
# prove that the repository is the right one: a change of owner or repository (attacker/checkout@<their sha> # v4)
# prints OK too, so the maintainer must still read the owner/repo names in the output (UPSTREAM.md, step 2).
#
# It is not a YAML parser, so it fails closed instead: it reads the files line by line (byte-wise, LF-separated) and
# refuses whatever it cannot read with certainty.
#   REJECTED    a file with a NUL byte, a CR not followed by LF, or a NEL/LS/PS character (YAML 1.1 line breaks):
#               one physical line could hold several YAML lines. The file is not checked further. Any symbolic link
#               under the workflows folder (it is not followed), and, inside a Git work tree, any index entry
#               with mode 120000 there (a link that core.symlinks=false checked out as a regular file).
#   UNVERIFIED  a line with an explicit key ("? "), a backslash escape in a double-quoted key, or an alias as a key
#               ("*name :"), anywhere in a file; a line that is not a comment line and contains a byte >= 0x80 (a
#               look-alike key such as "u<U+017F>es:" could match "uses" for a Unicode-aware reader); any line that
#               mentions "uses" in any letter case and is neither a
#               comment line nor a plain "[- ]uses: <value> [# <tag>]" (a quoted key or value is fine); a pin without
#               a "# <tag>" comment, or with more than the tag in it; a name or tag with characters other than
#               A-Z a-z 0-9 . _ + - (a tag must start with a letter or digit; never "." or ".." in a name, no "..")
#   NOT PINNED  a value that is neither a local "./" path nor owner/repo[/path]@<40-hex SHA>; a docker:// image
#               not pinned by @sha256 digest
#   MISMATCH    the tag does not point to the pinned commit in owner/repo, or the tag could not be resolved
#               (missing tag, network error, rate limit, an unexpected API answer)
# A missing workflows folder, one without workflow files, or nothing verified at all is an ERROR too.
#
# usage: tools/fenix-check-action-pins.sh [workflows directory, default .github/workflows]
# needs: gh (authenticated or not; read-only API calls)
# exit code: 0 when every pin matches its tag and nothing was rejected, 1 otherwise
# test: tests/phpunit/fenix/tools/check-action-pins-test.sh (offline, with a stub gh)

set -u
# byte-wise matching everywhere: grep never guesses "binary file", character classes never depend on the locale
export LC_ALL=C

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
# a symbolic link is never followed: GitHub may read what it points to, this checker does not
while IFS= read -r -d '' link; do
	echo "REJECTED  $link: a symbolic link; not followed (put the file itself in the folder)"
	status=1
done < <(find "$WORKFLOWS" -type l -print0)
# with core.symlinks=false (Windows) Git checks a committed link out as a regular file holding the target path, which
# find cannot tell apart; the index still has mode 120000. Only inside a Git work tree, and only when git exists.
if command -v git > /dev/null 2>&1 && [ "$(git -C "$WORKFLOWS" rev-parse --is-inside-work-tree 2> /dev/null)" == true ]; then
	while IFS= read -r -d '' entry; do
		link="$WORKFLOWS/${entry#*$'\t'}"
		# a real link was already reported by find above
		if [[ $entry == "120000 "* ]] && [ ! -L "$link" ]; then
			echo "REJECTED  $link: a symbolic link; not followed (put the file itself in the folder)"
			status=1
		fi
	done < <(git -C "$WORKFLOWS" ls-files -s -z -- . 2> /dev/null)
fi
if [ "${#files[@]}" -eq 0 ]; then
	echo "ERROR     no workflow files (*.yml, *.yaml) in $WORKFLOWS: nothing was checked"
	exit 1
fi

q="'"
# the form a step or a job uses, once its indentation and list dash are removed: "uses: value [# tag]"
line_re="^[\"$q]?uses[\"$q]?[[:space:]]*:[[:space:]]*(.*)$"
double_quoted_re='^"([^"\]*)"(.*)$'
single_quoted_re="^$q([^$q]*)$q(.*)\$"
plain_re='^([^[:space:]]+)(.*)$'
comment_re='^[[:space:]]+#[[:space:]]*([^[:space:]]*)[[:space:]]*$'
blank_re='^[[:space:]]*$'
pure_comment_re='^[[:space:]]*#'
pinned_re='^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)((/[A-Za-z0-9_.-]+)*)@([0-9a-f]{40})$'
tag_re='^[A-Za-z0-9][A-Za-z0-9._+-]*$'
digest_re='^docker://[^@[:space:]]+@sha256:[0-9a-f]{64}$'
tag_object_re='^tag ([0-9a-f]{40})$'
commit_object_re='^commit ([0-9a-f]{40})$'
# YAML constructs that can spell a "uses" key without the literal text "uses:" at the start of a line
explicit_key_re='(^[[:space:]]*(-[[:space:]]+)*|[{,[][[:space:]]*)[?]([[:space:]]|$)'
escaped_key_re='"[^"]*\\[^"]*"[[:space:]]*:'
alias_key_re='(^|[[:space:]{,[?-])[*][^][:space:],{}[]+[[:space:]]*:'
nel=$'\xc2\x85'
line_separator=$'\xe2\x80\xa8'
paragraph_separator=$'\xe2\x80\xa9'
non_ascii_re=$'[\x80-\xff]'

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

# reject_construct <file> <regex> <what>: reports every line of the file that matches
reject_construct(){
	local match
	while IFS= read -r match; do
		report UNVERIFIED "$1:${match%%:*}: $3, which this checker does not read: ${match#*:}"
	done < <(grep -anE "$2" "$1" | tr -d '\r')
}

# files whose lines are really YAML lines; the rest is rejected as a whole
readable=()
for file in "${files[@]}"; do
	if ! cmp -s <(tr -d '\000' < "$file") "$file"; then
		report REJECTED "$file: contains a NUL byte; not checked"
	elif grep -aqE $'\r.' "$file"; then
		report REJECTED "$file: contains a CR that is not followed by LF (a line break in YAML); not checked"
	elif grep -aqF -e "$nel" -e "$line_separator" -e "$paragraph_separator" "$file"; then
		report REJECTED "$file: contains a NEL, LS or PS character (a line break in YAML 1.1); not checked"
	else
		readable+=("$file")
		reject_construct "$file" "$explicit_key_re" "an explicit key ('? ')"
		reject_construct "$file" "$escaped_key_re" "a backslash escape in a quoted key"
		reject_construct "$file" "$alias_key_re" "an alias used as a key"
		while IFS= read -r match; do
			if ! [[ ${match#*:} =~ $pure_comment_re ]]; then
				report UNVERIFIED "$file:${match%%:*}: a non-ASCII character outside a comment line, which this checker does not read (use plain ASCII on that line, or move the text into a comment line): ${match#*:}"
			fi
		done < <(grep -anE "$non_ascii_re" "$file" | tr -d '\r')
	fi
done

# every distinct line that mentions "uses" in any letter case, without its CR, indentation and first list dash
while IFS= read -r line; do
	if [[ $line =~ $pure_comment_re ]]; then
		continue
	fi
	if ! [[ $line =~ $line_re ]]; then
		report UNVERIFIED "a line that mentions 'uses' but is not a '[- ]uses: <value> [# <tag>]' line: $line (if it is not a 'uses:' key, reword it so it does not contain the word, or move the text into a comment line)"
		continue
	fi
	rest="${BASH_REMATCH[1]}"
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
		report UNVERIFIED "$value: unexpected text after the value (only '# <tag>' is read): $line"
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
		report UNVERIFIED "$value: no # <tag> comment to verify the commit against"
	elif ! [[ $tag =~ $tag_re ]] || [[ $tag == *..* ]]; then
		report UNVERIFIED "$value: tag '$tag' is not a letter or digit followed by A-Z a-z 0-9 . _ + - (without '..')"
	else
		checked=$((checked + 1))
		if commit="$(resolve "$repo" "$tag")" && [ "$commit" == "$sha" ]; then
			echo "OK        $action $tag $sha"
		elif [ -n "$commit" ]; then
			report MISMATCH "$action $tag: pinned $sha, but the tag in $repo points to $commit"
		else
			report MISMATCH "$action $tag: pinned $sha, but the tag could not be resolved in $repo (missing tag, network error, rate limit or an unexpected answer)"
		fi
	fi
done < <(if [ "${#readable[@]}" -gt 0 ]; then grep -ahiF uses "${readable[@]}"; fi | tr -d '\r' | sed -E 's/^[[:space:]]*(-[[:space:]]+)?//' | sort -u)

echo "$checked pinned actions checked."
if [ "$checked" -eq 0 ]; then
	echo "ERROR     no pinned action was verified in $WORKFLOWS"
	status=1
fi
exit $status
