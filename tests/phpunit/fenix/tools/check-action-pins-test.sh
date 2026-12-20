#!/usr/bin/env bash
#
# PocketMine-Fenix: offline regression test for tools/fenix-check-action-pins.sh. It runs the checker against crafted
# workflow files with a stub "gh" first on PATH (no network), and checks the exit code and the output of every case.
#
# usage: bash tests/phpunit/fenix/tools/check-action-pins-test.sh [checker, default tools/fenix-check-action-pins.sh]
# exit code: 0 when every case passes, 1 otherwise

set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
CHECKER="${1:-$ROOT/tools/fenix-check-action-pins.sh}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

CHECKOUT=1111111111111111111111111111111111111111
CACHE=2222222222222222222222222222222222222222
ANNOTATED=3333333333333333333333333333333333333333
TAG_OBJECT=4444444444444444444444444444444444444444
SPACED=5555555555555555555555555555555555555555
MONO=6666666666666666666666666666666666666666
REUSABLE=7777777777777777777777777777777777777777
FORK=8888888888888888888888888888888888888888
DOWN=9999999999999999999999999999999999999999
DIGEST=sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa

# The stub answers "gh api <path> [--jq FILTER | --template TEMPLATE]" from this table ("<path> <answer>"). An answer
# "<type> <sha>" is the JSON GitHub sends for a ref (or, under git/tags/, for an annotated tag object), ARRAY is the
# list GitHub sends when a ref only matches by prefix, FAIL fails like a rate limit (an error body on stdout, exit
# code 1), and a path it does not know fails like a 404. --jq and --template are applied to that JSON by a small
# evaluator (string literals, .field.paths joined by " + "; {{.field.path}} in templates) that is stricter than jq:
# a field these answers do not have, or any other syntax, fails. So a broken filter in the checker makes the cases
# below fail (see the "stub gh" cases right after it and the "mutant" cases at the end). Without a filter it prints
# the JSON itself.
mkdir "$WORK/bin"
export GH_STUB_TABLE="$WORK/gh-table" GH_STUB_LOG="$WORK/gh-calls"
cat > "$GH_STUB_TABLE" << EOF
repos/actions/checkout/git/ref/tags/v7.0.1 commit $CHECKOUT
repos/actions/cache/git/ref/tags/v6.1.0 commit $CACHE
repos/actions/checkout/git/ref/tags/../../../../../actions/cache/git/ref/tags/v6.1.0 commit $CACHE
repos/actions/cache/git/ref/tags/v1 commit $CACHE
repos/actions/checkout/git/ref/tags/v7 ARRAY
repos/owner/annotated/git/ref/tags/v2 tag $TAG_OBJECT
repos/owner/annotated/git/tags/$TAG_OBJECT commit $ANNOTATED
repos/owner/spaced/git/ref/tags/v1 commit $SPACED
repos/owner/mono/git/ref/tags/v3 commit $MONO
repos/owner/wf/git/ref/tags/v4 commit $REUSABLE
repos/evil/fork/git/ref/tags/v7.0.1 commit $FORK
repos/net/down/git/ref/tags/v1 FAIL
EOF
cat > "$WORK/bin/gh" << 'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$GH_STUB_LOG"
if [ "${1:-}" != api ] || [ $# -lt 2 ]; then
	echo "stub gh: unexpected call: $*" >&2
	exit 2
fi
path="$2"
shift 2
filter=""
template=""
while [ $# -gt 0 ]; do
	case "$1" in
		--jq | -q) filter="${2-}" ;;
		--template | -t) template="${2-}" ;;
		*)
			echo "stub gh: unexpected argument: $1" >&2
			exit 2
			;;
	esac
	shift 2 || exit 2
done

answer=""
while read -r known type sha; do
	if [ "$known" == "$path" ]; then
		answer="$type"
		break
	fi
done < "$GH_STUB_TABLE"
if [ -z "$answer" ]; then
	echo '{"message":"Not Found","status":"404"}'
	echo "gh: Not Found (HTTP 404)" >&2
	exit 1
elif [ "$answer" == FAIL ]; then
	echo '{"message":"API rate limit exceeded"}'
	echo "gh: API rate limit exceeded (HTTP 403)" >&2
	exit 1
fi

# the JSON GitHub would send, and the same fields for the evaluator
declare -A field=()
if [ "$answer" == ARRAY ]; then
	json='[{"ref":"refs/tags/v7.0.0","object":{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","type":"commit"}},{"ref":"refs/tags/v7.0.1","object":{"sha":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","type":"commit"}}]'
elif [[ $path == */git/tags/* ]]; then
	# an annotated tag object: its own sha at the top, the object it points to below
	field[.sha]="${path##*/}"
	field[.tag]=v0
	field[.object.type]="$answer"
	field[.object.sha]="$sha"
	json="{\"sha\":\"${field[.sha]}\",\"tag\":\"v0\",\"object\":{\"sha\":\"$sha\",\"type\":\"$answer\"}}"
else
	field[.ref]="refs/tags/${path##*/}"
	field[.object.type]="$answer"
	field[.object.sha]="$sha"
	json="{\"ref\":\"${field[.ref]}\",\"object\":{\"sha\":\"$sha\",\"type\":\"$answer\"}}"
fi

fail_filter(){
	echo "stub gh: the filter '$1' cannot be applied to this answer" >&2
	exit 1
}

if [ -n "$template" ]; then
	# Go templates: literal text and {{.field.path}}
	out=""
	rest="$template"
	while [[ $rest =~ ^([^{]*)\{\{[[:space:]]*([^}[:space:]]+)[[:space:]]*\}\}(.*)$ ]]; do
		out+="${BASH_REMATCH[1]}"
		key="${BASH_REMATCH[2]}"
		rest="${BASH_REMATCH[3]}"
		[ -n "${field[$key]+set}" ] || fail_filter "$template"
		out+="${field[$key]}"
	done
	[[ $rest != *'{{'* ]] || fail_filter "$template"
	printf '%s%s' "$out" "$rest"
elif [ -n "$filter" ]; then
	# jq subset: terms joined by " + ", each a "string literal" or a .field.path of this answer
	out=""
	rest="$filter"
	while [ -n "$rest" ]; do
		if [[ $rest =~ ^[[:space:]]*\"([^\"]*)\"[[:space:]]*(\+(.*))?$ ]]; then
			out+="${BASH_REMATCH[1]}"
			rest="${BASH_REMATCH[3]}"
			[ -n "${BASH_REMATCH[2]}" ] && [ -z "$rest" ] && fail_filter "$filter"
		elif [[ $rest =~ ^[[:space:]]*(\.[A-Za-z_][A-Za-z0-9_.]*)[[:space:]]*(\+(.*))?$ ]]; then
			key="${BASH_REMATCH[1]}"
			rest="${BASH_REMATCH[3]}"
			[ -n "${BASH_REMATCH[2]}" ] && [ -z "$rest" ] && fail_filter "$filter"
			[ -n "${field[$key]+set}" ] || fail_filter "$filter"
			out+="${field[$key]}"
		else
			fail_filter "$filter"
		fi
	done
	printf '%s\n' "$out"
else
	printf '%s\n' "$json"
fi
EOF
chmod +x "$WORK/bin/gh"
if [ "$(PATH="$WORK/bin:$PATH" command -v gh)" != "$WORK/bin/gh" ]; then
	echo "FAIL: the stub gh is not the first gh on PATH; refusing to run against the real API"
	exit 1
fi

failures=0
cases=0
output=""

# the stub itself: filters and templates are applied, and a wrong one fails instead of printing something plausible
stub_case(){
	local description="$1" expected="$2" got code
	shift 2
	cases=$((cases + 1))
	got="$("$WORK/bin/gh" "$@" 2> /dev/null)"
	code=$?
	if [ "$expected" == FAIL ] && [ "$code" -ne 0 ]; then
		echo "ok    stub gh: $description"
	elif [ "$expected" != FAIL ] && [ "$code" -eq 0 ] && [ "$got" == "$expected" ]; then
		echo "ok    stub gh: $description"
	else
		failures=$((failures + 1))
		echo "FAIL  stub gh: $description: exit code $code, output '$got', expected '$expected'"
	fi
}
ref=repos/actions/checkout/git/ref/tags/v7.0.1
stub_case "the checker's filter" "commit $CHECKOUT" api "$ref" --jq '.object.type + " " + .object.sha'
stub_case "a template" "commit $CHECKOUT" api "$ref" --template '{{.object.type}} {{.object.sha}}'
stub_case "an annotated tag object's own sha is not its target" "$TAG_OBJECT" \
	api "repos/owner/annotated/git/tags/$TAG_OBJECT" --jq '.sha'
stub_case "a misspelled field fails" FAIL api "$ref" --jq '.object.typ + " " + .object.sha'
stub_case "a misspelled template field fails" FAIL api "$ref" --template '{{.object.typ}}'
stub_case "a filter on a list of refs fails" FAIL api repos/actions/checkout/git/ref/tags/v7 --jq '.object.sha'
: > "$GH_STUB_LOG"

# fixture <name> <workflow text>: a workflows folder with one file, wf.yml, holding the text
fixture(){
	mkdir -p "$WORK/$1"
	printf '%s\n' "$2" > "$WORK/$1/wf.yml"
}

# check <description> <folder> <expected exit code> [--no-api] [--absent TEXT] [TEXT...]: runs the checker on the
# folder; every TEXT must be in its output, every --absent TEXT must not be, and --no-api means gh was never called
check(){
	local description="$1" folder="$2" expected="$3" code problems=""
	shift 3
	cases=$((cases + 1))
	: > "$GH_STUB_LOG"
	output="$(PATH="$WORK/bin:$PATH" bash "$CHECKER" "$folder" 2>&1)"
	code=$?
	if [ "$code" != "$expected" ]; then
		problems="${problems}    exit code $code, expected $expected"$'\n'
	fi
	while [ $# -gt 0 ]; do
		case "$1" in
			--no-api)
				if [ -s "$GH_STUB_LOG" ]; then
					problems="${problems}    gh was called: $(tr '\n' ';' < "$GH_STUB_LOG")"$'\n'
				fi
				;;
			--absent)
				shift
				if [[ "$output" == *"$1"* ]]; then
					problems="${problems}    output contains '$1'"$'\n'
				fi
				;;
			*)
				if [[ "$output" != *"$1"* ]]; then
					problems="${problems}    output lacks '$1'"$'\n'
				fi
				;;
		esac
		shift
	done
	if [ -n "$problems" ]; then
		failures=$((failures + 1))
		printf 'FAIL  %s\n%s    output:\n%s\n' "$description" "$problems" "$(printf '%s\n' "$output" | sed 's/^/      | /')"
	else
		echo "ok    $description"
	fi
}

# --- forms that must pass -------------------------------------------------------------------------------------------

fixture good "name: good
on: push
jobs:
  build:
    runs-on: ubuntu-latest
    steps:
      # uses: some/commented-out@main is a comment, not a step
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - uses: ./.github/actions/local
      - name: annotated tag, followed to its commit
        uses: owner/annotated@$ANNOTATED #v2
      - uses: owner/mono/sub/dir@$MONO #v3
      - uses: actions/checkout@$CHECKOUT #v7.0.1
  reusable:
    uses: owner/wf/.github/workflows/build.yml@$REUSABLE #v4
  local:
    uses: ./.github/workflows/local.yml"
check "current pinned forms, annotated tag, sub-path action, reusable workflow, local paths" "$WORK/good" 0 \
	"OK        actions/checkout v7.0.1 $CHECKOUT" "OK        owner/annotated v2 $ANNOTATED" \
	"OK        owner/mono/sub/dir v3 $MONO" "OK        owner/wf/.github/workflows/build.yml v4 $REUSABLE" \
	"4 pinned actions checked" --absent "commented-out"

fixture spaced "    steps:
      - uses: owner/spaced@$SPACED # v1"
check "a space after # (Dependabot's '# v1') is read as the tag" "$WORK/spaced" 0 "OK        owner/spaced v1 $SPACED"

fixture quoted "    steps:
      - \"uses\": actions/checkout@$CHECKOUT #v7.0.1
      - 'uses': actions/cache@$CACHE #v6.1.0
      - uses: \"owner/spaced@$SPACED\" #v1
      - uses: 'owner/mono/sub/dir@$MONO' # v3"
check "quoted keys and quoted values are checked" "$WORK/quoted" 0 \
	"OK        actions/checkout v7.0.1" "OK        actions/cache v6.1.0" "OK        owner/spaced v1" \
	"OK        owner/mono/sub/dir v3" "4 pinned actions checked"

fixture blanks "    steps:
      - uses:   actions/checkout@$CHECKOUT #v7.0.1
      - uses:	actions/cache@$CACHE	#v6.1.0"
check "several spaces or a tab after 'uses:' are checked" "$WORK/blanks" 0 \
	"OK        actions/checkout v7.0.1" "OK        actions/cache v6.1.0" "2 pinned actions checked"

mkdir "$WORK/crlf"
printf 'jobs:\r\n  a:\r\n    steps:\r\n      - uses: actions/checkout@%s #v7.0.1\r\n' "$CHECKOUT" > "$WORK/crlf/wf.yaml"
check "a .yaml file with CRLF line endings" "$WORK/crlf" 0 "OK        actions/checkout v7.0.1" "1 pinned actions checked"

fixture digest "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - uses: docker://alpine@$DIGEST"
check "a docker image pinned by digest" "$WORK/digest" 0 "OK        docker://alpine@$DIGEST"

# --- forms that must fail -------------------------------------------------------------------------------------------

check "missing workflows folder" "$WORK/does-not-exist" 1 "ERROR" --absent "OK"

mkdir "$WORK/empty"
check "folder without workflow files" "$WORK/empty" 1 "ERROR"

fixture onlylocal "    steps:
      - uses: ./.github/actions/local"
check "nothing pinned to check" "$WORK/onlylocal" 1 "ERROR" "0 pinned actions checked"

fixture traversal "    steps:
      - uses: actions/checkout@$CACHE #../../../../../actions/cache/git/ref/tags/v6.1.0"
check "path traversal in the tag comment is rejected without calling the API" "$WORK/traversal" 1 --no-api \
	"UNVERIFIED" --absent "OK  "

fixture repotraversal "    steps:
      - uses: actions/../cache@$CACHE #v6.1.0
      - uses: actions/./cache@$CACHE #v6.1.0"
check "'..' or '.' in owner/repo/path is rejected without calling the API" "$WORK/repotraversal" 1 --no-api \
	"UNVERIFIED" --absent "OK  "

fixture badtag "    steps:
      - uses: actions/cache@$CACHE #v1?per_page=100
      - uses: actions/cache@$CACHE #v1/../v1"
check "a tag with characters outside [A-Za-z0-9._+-] is rejected without calling the API" "$WORK/badtag" 1 --no-api \
	"UNVERIFIED" --absent "OK  "

fixture notag "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - uses: actions/cache@$CACHE
      - uses: actions/cache@$CACHE #
      - uses: actions/cache@$CACHE something"
check "a pinned SHA without a #tag comment is reported" "$WORK/notag" 1 \
	"UNVERIFIED  actions/cache@$CACHE" "OK        actions/checkout v7.0.1"

fixture unpinned "    steps:
      - uses: actions/checkout@v7
      - uses: actions/cache@main #v6.1.0
      - uses: actions/setup-node
      - uses: actions/checkout@$CHECKOUT #v7.0.1"
check "actions not pinned by commit SHA are reported" "$WORK/unpinned" 1 \
	"NOT PINNED  actions/checkout@v7" "NOT PINNED  actions/cache@main" "NOT PINNED  actions/setup-node" \
	"OK        actions/checkout v7.0.1"

fixture quotedunpinned "    steps:
      - \"uses\": actions/checkout@v7
      - 'uses': \"actions/cache@v6\"
      - uses:  actions/checkout@$CHECKOUT #v7.0.1"
check "unpinned actions behind quoted keys or values are reported" "$WORK/quotedunpinned" 1 \
	"NOT PINNED  actions/checkout@v7" "NOT PINNED  actions/cache@v6"

fixture blanksunpinned "    steps:
      - uses:   actions/checkout@v7
      - uses:	actions/cache@v6
      - uses: actions/checkout@$CHECKOUT #v7.0.1"
check "unpinned actions after several spaces or a tab are reported" "$WORK/blanksunpinned" 1 \
	"NOT PINNED  actions/checkout@v7" "NOT PINNED  actions/cache@v6"

fixture docker "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - uses: docker://alpine:3.20"
check "a docker image without a digest is reported" "$WORK/docker" 1 "NOT PINNED  docker://alpine:3.20"

fixture novalue "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - uses:
          actions/cache@$CACHE"
check "a 'uses:' without a value on its line is reported" "$WORK/novalue" 1 "UNVERIFIED"

fixture mismatch "    steps:
      - uses: actions/checkout@$FORK #v7.0.1"
check "a commit that is not the tag's commit in owner/repo itself (here: a fork's) is a mismatch" "$WORK/mismatch" 1 \
	"MISMATCH  actions/checkout v7.0.1" --absent "OK  "

fixture missingtag "    steps:
      - uses: actions/checkout@$CHECKOUT #v99"
check "a tag that does not exist is a mismatch" "$WORK/missingtag" 1 "MISMATCH  actions/checkout v99" --absent "OK  "

fixture network "    steps:
      - uses: net/down@$DOWN #v1"
check "a network error or rate limit is a mismatch, never OK" "$WORK/network" 1 "MISMATCH  net/down v1" --absent "OK  "

fixture prefixref "    steps:
      - uses: actions/checkout@$CHECKOUT #v7"
check "a tag GitHub answers with a list of refs (prefix match) is a mismatch" "$WORK/prefixref" 1 \
	"MISMATCH  actions/checkout v7" --absent "OK  "

# --- forms that could hide a step from a line-based reader: the file or the line is refused -------------------------

# fixture_bytes <name> <printf format> [arguments]: a folder with good.yml (one genuine pin) and wf.yml from printf,
# so that the exit code 1 comes from the crafted file and not from "nothing verified"
fixture_bytes(){
	local name="$1" format="$2"
	shift 2
	fixture "$name" "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1"
	mv "$WORK/$name/wf.yml" "$WORK/$name/good.yml"
	# shellcheck disable=SC2059 # the format is the fixture
	printf "$format" "$@" > "$WORK/$name/wf.yml"
}

fixture_bytes crjoin 'jobs:\n  a:\n    steps:\n      - uses: actions/cache@%s # v6.1.0\r      - uses: evil/x@main\n' "$CACHE"
check "a lone CR (a YAML line break) after a genuine pin hides a second step: the file is rejected" "$WORK/crjoin" 1 \
	"REJECTED" "wf.yml: contains a CR that is not followed by LF" "OK        actions/checkout v7.0.1" \
	--absent "OK        actions/cache"

fixture_bytes crcomment 'jobs:\n  a:\n    steps:\n      # note\r      - uses: evil/x@main\n'
check "a lone CR after a comment line hides a step: the file is rejected" "$WORK/crcomment" 1 \
	"REJECTED" "wf.yml: contains a CR that is not followed by LF"

fixture_bytes nul 'jobs:\n  a:\n    steps:\n      - name: x\000y\n      - uses: evil/x@main\n'
check "a NUL byte (a binary file to grep) is rejected" "$WORK/nul" 1 "REJECTED" "wf.yml: contains a NUL byte"

fixture_bytes nel 'jobs:\n  a:\n    steps:\n      - name: x\302\205      - uses: evil/x@main\n'
check "a NEL character (a YAML 1.1 line break) is rejected" "$WORK/nel" 1 "REJECTED" "wf.yml: contains a NEL, LS or PS"

fixture_bytes lsep 'jobs:\n  a:\n    steps:\n      - name: x\342\200\250      - uses: evil/x@main\n'
check "a LINE SEPARATOR character (a YAML 1.1 line break) is rejected" "$WORK/lsep" 1 \
	"REJECTED" "wf.yml: contains a NEL, LS or PS"

fixture_bytes badutf8 'jobs:\n  a:\n    steps:\n      - name: caf\351\n        uses: evil/x@main\n'
check "a file with invalid UTF-8 is still read line by line (grep -a, no 'binary file' skipping)" "$WORK/badutf8" 1 \
	"NOT PINNED  evil/x@main"

fixture explicitkey "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - ? uses
        : evil/x@main
      - ? \"u\\
        ses\"
        : evil/y@main"
check "an explicit key ('? uses', or a key split over lines) is reported" "$WORK/explicitkey" 1 \
	"wf.yml:3: an explicit key" "wf.yml:5: an explicit key"

fixture escapedkey "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - \"\\x75ses\": evil/x@main
      - {\"\\u0075ses\": evil/y@main}"
check "a backslash escape in a quoted key is reported" "$WORK/escapedkey" 1 \
	"wf.yml:3: a backslash escape in a quoted key" "wf.yml:4: a backslash escape in a quoted key"

fixture aliaskey "env:
  K: &k uses
jobs:
  a:
    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - *k : evil/x@main"
check "an alias used as a key is reported" "$WORK/aliaskey" 1 "wf.yml:7: an alias used as a key" \
	"UNVERIFIED  a line that mentions 'uses' but is not a '[- ]uses: <value> [# <tag>]' line: K: &k uses"

fixture otherforms "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - USES: evil/a@main
      - Uses: evil/b@main
      - {uses: evil/c@main}
      - &a uses: evil/d@main
      - uses: &v evil/e@main
      - uses: actions/cache@$CACHE # v6.1.0 uses: evil/f@main"
check "'uses' in another letter case, a flow mapping, anchors and text after the tag are reported" "$WORK/otherforms" 1 \
	"line: USES: evil/a@main" "line: Uses: evil/b@main" "line: {uses: evil/c@main}" "line: &a uses: evil/d@main" \
	"UNVERIFIED  &v: unexpected text after the value" "UNVERIFIED  actions/cache@$CACHE: unexpected text after the value" \
	--absent "OK        actions/cache"

fixture dottag "    steps:
      - uses: actions/checkout@$CHECKOUT #.
      - uses: actions/cache@$CACHE #-v1"
check "a tag that does not start with a letter or digit is rejected without calling the API" "$WORK/dottag" 1 --no-api \
	"tag '.'" "tag '-v1'" --absent "OK  "

fixture_bytes nonascii 'jobs:\n  a:\n    steps:\n      # caf\303\251 in a comment line is fine\n      - u\305\277es: evil/x@main\n'
check "a non-ASCII look-alike key ('u<U+017F>es:', long s) is reported; a comment line is not" "$WORK/nonascii" 1 \
	"wf.yml:5: a non-ASCII character outside a comment line" "use plain ASCII on that line" \
	"OK        actions/checkout v7.0.1" --absent "wf.yml:4:"

fixture prose "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1
      - name: \"Build (uses PHP 8)\"
        run: echo \"this uses: nothing\"
        if: \${{ contains(github.event.head_commit.message, 'uses') }}"
check "ordinary text that mentions 'uses' fails closed, with advice" "$WORK/prose" 1 \
	"line: name: \"Build (uses PHP 8)\" (if it is not a 'uses:' key, reword it so it does not contain the word" \
	"line: run: echo \"this uses: nothing\" (if" "contains(github.event.head_commit.message, 'uses') }} (if" \
	"OK        actions/checkout v7.0.1"

# a symbolic link is rejected and not followed; skipped where the system cannot create one (Windows without rights)
fixture symlink "    steps:
      - uses: actions/checkout@$CHECKOUT #v7.0.1"
mkdir "$WORK/symlink-target"
printf '    steps:\n      - uses: evil/x@main\n' > "$WORK/symlink-target/evil.yml"
if ln -s "$WORK/symlink-target/evil.yml" "$WORK/symlink/link.yml" 2> /dev/null && [ -L "$WORK/symlink/link.yml" ]; then
	check "a symbolic link in the workflows folder is rejected and not followed" "$WORK/symlink" 1 \
		"REJECTED  $WORK/symlink/link.yml: a symbolic link; not followed" "OK        actions/checkout v7.0.1" \
		--absent "evil/x"
else
	rm -f "$WORK/symlink/link.yml"
	echo "skip  a symbolic link in the workflows folder (this system cannot create one)"
fi

# with core.symlinks=false (Windows) Git checks a committed link out as a regular file holding the target path; the
# index still says mode 120000. Built by hand here, so it runs without symlink support.
if command -v git > /dev/null 2>&1; then
	repo="$WORK/gitrepo"
	mkdir -p "$repo/wf"
	git -C "$repo" init -q
	printf '    steps:\n      - uses: actions/checkout@%s #v7.0.1\n' "$CHECKOUT" > "$repo/wf/good.yml"
	printf '    steps:\n      - uses: evil/x@main\n' > "$repo/evil.yml"
	printf '../evil.yml' > "$repo/wf/-link.yml"
	blob="$(printf '../evil.yml' | git -C "$repo" hash-object -w --stdin)"
	git -C "$repo" update-index --add --cacheinfo "120000,$blob,wf/-link.yml"
	check "a link Git checked out as a regular file (index mode 120000) is rejected" "$repo/wf" 1 \
		"REJECTED  $repo/wf/-link.yml: a symbolic link; not followed" "OK        actions/checkout v7.0.1" \
		--absent "evil/x"
else
	echo "skip  a link Git checked out as a regular file (git is not installed)"
fi

# --- the stub applies the checker's filters: a checker with a broken filter must fail -------------------------------

checker_source="$(cat "$CHECKER")"
filter_text='--jq '"'"'.object.type + " " + .object.sha'"'"
if [[ $checker_source != *"$filter_text"* ]]; then
	failures=$((failures + 1))
	echo "FAIL  the checker no longer contains the filter $filter_text: update the mutant cases"
fi
printf '%s\n' "${checker_source//"$filter_text"/--jq .object.sha}" > "$WORK/mutant-field.sh"
printf '%s\n' "${checker_source//"$filter_text"/}" > "$WORK/mutant-nofilter.sh"
real_checker="$CHECKER"
CHECKER="$WORK/mutant-field.sh"
check "mutant: a filter that prints only the sha verifies nothing" "$WORK/good" 1 "MISMATCH" --absent "OK  "
CHECKER="$WORK/mutant-nofilter.sh"
check "mutant: no filter at all (raw JSON) verifies nothing" "$WORK/good" 1 "MISMATCH" --absent "OK  "
CHECKER="$real_checker"

echo
if [ "$failures" -gt 0 ]; then
	echo "$failures of $cases cases failed."
	exit 1
fi
echo "All $cases cases passed."
