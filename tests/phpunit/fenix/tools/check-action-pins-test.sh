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

# The stub answers "gh api <path> ..." from this table ("<path> <answer>"); a path it does not know fails like a 404,
# and the answer FAIL fails like a rate limit (an error body on stdout, exit code 1). --jq is ignored: the answers are
# already what the checker's filters would print.
mkdir "$WORK/bin"
export GH_STUB_TABLE="$WORK/gh-table" GH_STUB_LOG="$WORK/gh-calls"
cat > "$GH_STUB_TABLE" << EOF
repos/actions/checkout/git/ref/tags/v7.0.1 commit $CHECKOUT
repos/actions/cache/git/ref/tags/v6.1.0 commit $CACHE
repos/actions/checkout/git/ref/tags/../../../../../actions/cache/git/ref/tags/v6.1.0 commit $CACHE
repos/actions/cache/git/ref/tags/v1 commit $CACHE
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
while read -r path answer; do
	if [ "$path" == "$2" ]; then
		if [ "$answer" == FAIL ]; then
			echo '{"message":"API rate limit exceeded"}'
			echo "gh: API rate limit exceeded (HTTP 403)" >&2
			exit 1
		fi
		printf '%s\n' "$answer"
		exit 0
	fi
done < "$GH_STUB_TABLE"
echo "gh: Not Found (HTTP 404)" >&2
exit 1
EOF
chmod +x "$WORK/bin/gh"
if [ "$(PATH="$WORK/bin:$PATH" command -v gh)" != "$WORK/bin/gh" ]; then
	echo "FAIL: the stub gh is not the first gh on PATH; refusing to run against the real API"
	exit 1
fi

failures=0
cases=0
output=""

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

echo
if [ "$failures" -gt 0 ]; then
	echo "$failures of $cases cases failed."
	exit 1
fi
echo "All $cases cases passed."
