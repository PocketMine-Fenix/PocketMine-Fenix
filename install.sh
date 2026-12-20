#!/usr/bin/env bash
#
# PocketMine-Fenix installer for Linux and macOS. No root needed:
#
#     curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | bash
#
# What it does:
#   1. Picks the server folder: the current folder if it already holds a PocketMine-Fenix server, otherwise ./PocketMine-Fenix
#   2. Downloads PocketMine-Fenix.phar and start.sh from the latest GitHub release into a temporary folder
#   3. Downloads a PHP build made for PocketMine (see "PHP binary source" below) into the same temporary folder
#   4. Verifies every download, unpacks PHP there, writes its php.ini and checks that it runs with the required extensions
#   5. Only then replaces the old files; if that fails half-way, the previous files are put back
#
# It is safe to run again: it only replaces PocketMine-Fenix.phar, start.sh and bin/php7.
# worlds/, players/, plugins/, plugin_data/, server.properties, pocketmine.yml and every other file are never touched.
# A replaced phar or start.sh is kept as <name>.bak. Replacing bin/php7 discards local edits to bin/php7/bin/php.ini;
# the previous php.ini is kept as bin/php.ini.bak.
# Network traffic: api.github.com (release information), github.com and *.githubusercontent.com (the downloads). Nothing else.
#
# Options (or environment variables, handy with "curl | bash"):
#   -d DIR      / FENIX_DIR           Server folder
#   -v TAG      / FENIX_VERSION       Release tag to install, e.g. 5.48.0 (default: latest release)
#   -s SOURCE   / FENIX_PHP_SOURCE    PHP binaries release, "owner/repo@tag" (not checksum-pinned, see below)
#   -p VERSION  / FENIX_PHP_VERSION   PHP version, e.g. 8.4 (not checksum-pinned unless it is the default)
#   -n          / FENIX_SKIP_PHP=1    Do not install or update PHP
#
# Example: curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | FENIX_DIR=~/mc bash
#
# The whole script is inside main(), which only runs on the last line: if a "curl | bash" download is cut short,
# bash reaches the end of the input without having run anything.

# "sh install.sh" runs dash on Debian and Ubuntu, which cannot read the rest of this script and would only print a
# syntax error. This check uses plain sh syntax, so it runs first and says what to do.
if [ -z "${BASH_VERSION:-}" ]; then
	echo "[ERROR] This installer needs bash. Run it with: bash install.sh (or: curl -fsSL <url> | bash). Nothing was changed." >&2
	exit 1
fi

# ============================================================================================
#  PHP binary source -- the one setting to change when switching PHP providers.
#  Format: "<GitHub owner>/<repository>@<release tag>". The release must contain assets named
#  PHP-<version>-Linux-x86_64-PM5.tar.gz / PHP-<version>-MacOS-<arch>-PM5.tar.gz / PHP-<version>-Windows-x64-PM5.zip
#  (the naming used by pmmp/PHP-Binaries and its continuations). Keep install.ps1 and INSTALL.md in sync.
#
#  The archives of the default source are pinned by SHA-256 below. GitHub releases are not immutable (assets can be
#  replaced under the same tag), so the installer refuses any default-source archive whose checksum differs, and it
#  does not trust checksums served by the release itself for PHP. When you change the source, update these values
#  (get them from the release page or with: gh api repos/OWNER/REPO/releases/tags/TAG --jq '.assets[]|.name+" "+.digest').
# ============================================================================================
FENIX_DEFAULT_PHP_SOURCE="axolotl-pm/PHP-Binaries@php-build-42"
FENIX_DEFAULT_PHP_VERSION="8.4"
FENIX_PHP_SHA256_LINUX_X86_64="603bb1178cdcb95de2fb70da5d9130db6e61d792b3c40be6d367bc983b80fb09"
FENIX_PHP_SHA256_MACOS_ARM64="b7935415c2edac3722d48ad269f9acaea25e80b6b765975b0aa139d50c71be3f"
FENIX_PHP_SHA256_MACOS_X86_64="79e4dcf82c03ed919364282cc613f7533421222d0c16b152633bf0a3e379daee"
# Windows (used by install.ps1): PHP-8.4-Windows-x64-PM5.zip 10d0a994b618282682aeeb3e15d4c8d4207910a9c9430e8e33de9e8726799d3a

FENIX_REPO="PocketMine-Fenix/PocketMine-Fenix"
USER_AGENT="PocketMine-Fenix-installer"

main() {
	set -u

	local DIR="${FENIX_DIR:-}"
	local VERSION="${FENIX_VERSION:-}"
	local PHP_SOURCE="${FENIX_PHP_SOURCE:-$FENIX_DEFAULT_PHP_SOURCE}"
	local PHP_VERSION="${FENIX_PHP_VERSION:-$FENIX_DEFAULT_PHP_VERSION}"
	local SKIP_PHP="${FENIX_SKIP_PHP:-0}"
	local OPTION OPTARG OPTIND=1

	while getopts "d:v:s:p:n" OPTION; do
		case ${OPTION} in
			d) DIR="$OPTARG" ;;
			v) VERSION="$OPTARG" ;;
			s) PHP_SOURCE="$OPTARG" ;;
			p) PHP_VERSION="$OPTARG" ;;
			n) SKIP_PHP=1 ;;
			*) echo "Unknown option. See the top of install.sh for usage." >&2; return 1 ;;
		esac
	done

	if [ -t 1 ]; then
		C_STEP=$'\033[36m'; C_OK=$'\033[32m'; C_ERR=$'\033[31m'; C_WARN=$'\033[33m'; C_RESET=$'\033[0m'
	else
		C_STEP=""; C_OK=""; C_ERR=""; C_WARN=""; C_RESET=""
	fi

	TMP_DIR=""
	trap cleanup EXIT

	check_tools || return 1

	# ---------------------------------------------------------------- platform (before anything is created)
	local OS ARCH PHP_PLATFORM PINNED_SHA256=""
	OS="$(uname -s)"
	ARCH="$(uname -m)"
	case "$OS" in
		Linux)
			if [ "$ARCH" == "x86_64" ] || [ "$ARCH" == "amd64" ]; then
				PHP_PLATFORM="Linux-x86_64"; PINNED_SHA256="$FENIX_PHP_SHA256_LINUX_X86_64"
			elif [ "$SKIP_PHP" == "1" ]; then
				PHP_PLATFORM="Linux-$ARCH" # not downloaded: the PHP in bin/php7 is the operator's own
			else
				fail "There is no prebuilt PHP for Linux on $ARCH yet (only x86_64), so nothing was installed. Build one with compile.sh from https://github.com/axolotl-pm/PHP-Binaries, put it in the server folder as bin/php7 (for a new server: ./PocketMine-Fenix/bin/php7, or DIR/bin/php7 with -d DIR), and run this installer with -n."
				return 1
			fi
			;;
		Darwin)
			if [ "$ARCH" == "arm64" ]; then
				PHP_PLATFORM="MacOS-arm64"; PINNED_SHA256="$FENIX_PHP_SHA256_MACOS_ARM64"
			else
				PHP_PLATFORM="MacOS-x86_64"; PINNED_SHA256="$FENIX_PHP_SHA256_MACOS_X86_64"
			fi
			;;
		*)
			fail "Unsupported system: $OS. On Windows, use install.ps1 instead."
			return 1
			;;
	esac

	# ---------------------------------------------------------------- folder
	if [ -z "$DIR" ]; then
		if [ -f ./PocketMine-Fenix.phar ] || [ -f ./pocketmine.yml ] || [ -f ./bin/.php-source ]; then
			DIR="$PWD"
		else
			DIR="$PWD/PocketMine-Fenix"
		fi
	fi
	mkdir -p "$DIR" || { fail "Could not create the folder $DIR."; return 1; }
	DIR="$(cd "$DIR" && pwd)"
	TMP_DIR="$(mktemp -d "$DIR/.fenix-installer-tmp.XXXXXX")" || { fail "Could not create a temporary folder in $DIR."; return 1; }

	echo ""
	echo "${C_WARN}PocketMine-Fenix installer${C_RESET}"
	info "Server folder: $DIR"

	if [ ! -d "$DIR/bin/php7" ] && [ -d "$DIR/bin/php7.bak" ]; then
		mv "$DIR/bin/php7.bak" "$DIR/bin/php7" && info "Restored bin/php7 from an interrupted earlier run"
	fi
	if server_is_running "$DIR"; then
		fail "The server in $DIR is running. Stop it first (type \"stop\" in its window), then run the installer again."
		return 1
	fi

	local PHP_REPO="${PHP_SOURCE%@*}" PHP_TAG="${PHP_SOURCE#*@}"
	if [ "$PHP_REPO" == "$PHP_SOURCE" ] || [ -z "$PHP_TAG" ]; then
		fail "Invalid PHP source '$PHP_SOURCE'. Expected owner/repo@tag."
		return 1
	fi
	local PHP_PINNED="yes"
	if [ "$PHP_SOURCE" != "$FENIX_DEFAULT_PHP_SOURCE" ] || [ "$PHP_VERSION" != "$FENIX_DEFAULT_PHP_VERSION" ]; then
		PHP_PINNED="no"
		PINNED_SHA256=""
	fi

	# ---------------------------------------------------------------- 1. download and verify into the temporary folder
	step "Downloading PocketMine-Fenix"
	local ASSETS
	ASSETS="$(release_assets "$FENIX_REPO" "$VERSION")" || return 1
	info "Release $(asset_field "$ASSETS" TAG 2)"
	local STAGED_FILES=() name target digest
	for name in PocketMine-Fenix.phar start.sh; do
		target="$DIR/$name"
		digest="$(asset_field "$ASSETS" "$name" 3)"
		if [ -n "$digest" ] && [ -f "$target" ] && [ "$(sha256_of "$target")" == "$digest" ]; then
			ok "$name is already up to date"
			continue
		fi
		# The checksum of these files comes from the same GitHub release, so it detects damaged downloads, not a
		# compromised release.
		download_verified "$ASSETS" "$name" "$TMP_DIR/$name" "$digest" "release" || return 1
		STAGED_FILES+=("$name")
	done

	local PHP_ASSET="PHP-$PHP_VERSION-$PHP_PLATFORM-PM5.tar.gz"
	local WANTED_SOURCE="$PHP_SOURCE $PHP_ASSET"
	local SOURCE_FILE="$DIR/bin/.php-source"
	local PHP_STAGED="no" PHP_BIN="$DIR/bin/php7/bin/php" CHECK_BIN CHECK_INI CHECK_EXT_DIR
	if [ "$SKIP_PHP" == "1" ]; then
		step "Skipping PHP (-n)"
	else
		step "Getting PHP $PHP_VERSION"
		local INSTALLED_SOURCE=""
		if [ -f "$SOURCE_FILE" ]; then INSTALLED_SOURCE="$(cat "$SOURCE_FILE")"; fi
		local NEED_PHP="yes" INSTALLED_CHECK
		if [ -x "$PHP_BIN" ] && [ "$INSTALLED_SOURCE" == "$WANTED_SOURCE" ]; then
			if INSTALLED_CHECK="$(check_php "$PHP_BIN" "" "" "$OS $ARCH" 2>&1)"; then
				ok "PHP from $PHP_SOURCE is already installed"
				NEED_PHP="no"
			else
				warn "The installed PHP does not pass the checks, so it will be downloaded again:"
				printf '%s\n' "$INSTALLED_CHECK" | sed 's/\x1b\[[0-9;]*m//g' | grep '\[ERROR\]' | sed 's/^/    /'
			fi
		fi
		if [ "$NEED_PHP" == "yes" ]; then
			info "Source: https://github.com/$PHP_REPO/releases/tag/$PHP_TAG"
			if [ "$PHP_PINNED" == "yes" ]; then
				[ -n "$PINNED_SHA256" ] || { fail "No pinned checksum for $PHP_ASSET. Refusing to install an unverified PHP."; return 1; }
				download_pinned "https://github.com/$PHP_REPO/releases/download/$PHP_TAG/$PHP_ASSET" "$PHP_ASSET" "$TMP_DIR/$PHP_ASSET" "$PINNED_SHA256" || return 1
			else
				warn "PHP source or version changed from the default: this PHP is NOT pinned by checksum."
				warn "It is only checked against the checksum published by that release itself."
				local PHP_ASSETS
				PHP_ASSETS="$(release_assets "$PHP_REPO" "$PHP_TAG")" || return 1
				digest="$(asset_field "$PHP_ASSETS" "$PHP_ASSET" 3)"
				[ -n "$digest" ] || { fail "$PHP_ASSET has no published checksum. Refusing to install an unverified PHP."; return 1; }
				download_verified "$PHP_ASSETS" "$PHP_ASSET" "$TMP_DIR/$PHP_ASSET" "$digest" "release" || return 1
			fi

			if ! { mkdir -p "$TMP_DIR/php" && tar -xzf "$TMP_DIR/$PHP_ASSET" -C "$TMP_DIR/php"; }; then
				fail "Could not unpack $PHP_ASSET. Nothing was changed."
				return 1
			fi
			[ -x "$TMP_DIR/php/bin/php7/bin/php" ] || { fail "$PHP_ASSET does not contain bin/php7/bin/php."; return 1; }

			# The binaries are built with a hard-coded extension directory: point php.ini at where it will live after the swap.
			local EXT_NAME
			EXT_NAME="$(find "$TMP_DIR/php/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" 2> /dev/null | head -n 1)"
			EXT_NAME="${EXT_NAME##*/}"
			CHECK_INI="$TMP_DIR/php/bin/php7/bin/php.ini"
			if [ -f "$CHECK_INI" ] && [ -n "$EXT_NAME" ]; then
				set_extension_dir "$CHECK_INI" "$DIR/bin/php7/lib/php/extensions/$EXT_NAME" || { fail "Could not update php.ini."; return 1; }
				CHECK_EXT_DIR="$TMP_DIR/php/bin/php7/lib/php/extensions/$EXT_NAME"
			else
				CHECK_EXT_DIR=""
			fi
			CHECK_BIN="$TMP_DIR/php/bin/php7/bin/php"
			PHP_STAGED="yes"
		fi
	fi

	# ---------------------------------------------------------------- 2. test the new PHP before anything is replaced
	step "Checking that everything works"
	if [ "$SKIP_PHP" != "1" ]; then
		if [ "$PHP_STAGED" == "no" ]; then
			CHECK_BIN="$PHP_BIN"; CHECK_INI=""; CHECK_EXT_DIR=""
		fi
		check_php "$CHECK_BIN" "$CHECK_INI" "$CHECK_EXT_DIR" "$OS $ARCH" || return 1
	fi

	# ---------------------------------------------------------------- 3. swap, with rollback
	step "Installing"
	# Safety copies of everything that will be replaced go into the temporary folder first. Files are then replaced
	# with a single rename (never missing, even if the installer is killed); the old PHP folder is renamed to
	# bin/php7.bak, outside the temporary folder, so an interruption never loses it. The .bak copies and
	# bin/.php-source are only written once every replacement succeeded.
	mkdir -p "$TMP_DIR/previous" || { fail "Could not prepare the temporary folder. Nothing was changed."; return 1; }
	for name in ${STAGED_FILES[@]+"${STAGED_FILES[@]}"}; do
		if [ -f "$DIR/$name" ]; then
			cp -p "$DIR/$name" "$TMP_DIR/previous/$name" || { fail "Could not copy $name aside. Nothing was changed."; return 1; }
		fi
	done
	local HAD_OLD_PHP="no"
	if [ "$PHP_STAGED" == "yes" ]; then
		mkdir -p "$DIR/bin" || { fail "Could not create $DIR/bin. Nothing was changed."; return 1; }
		if [ -f "$DIR/bin/php7/bin/php.ini" ]; then
			cp -p "$DIR/bin/php7/bin/php.ini" "$TMP_DIR/previous/php.ini" || { fail "Could not copy php.ini aside. Nothing was changed."; return 1; }
		fi
		rm -rf "$DIR/bin/php7.bak"
		if [ -d "$DIR/bin/php7" ]; then
			mv "$DIR/bin/php7" "$DIR/bin/php7.bak" || { fail "Could not move the old bin/php7 aside. Nothing was changed."; return 1; }
			HAD_OLD_PHP="yes"
		fi
		if ! mv "$TMP_DIR/php/bin/php7" "$DIR/bin/php7"; then
			[ "$HAD_OLD_PHP" == "yes" ] && mv "$DIR/bin/php7.bak" "$DIR/bin/php7"
			fail "Could not install the new bin/php7. The previous PHP was put back; nothing else was changed."
			return 1
		fi
	fi

	local installed=()
	for name in ${STAGED_FILES[@]+"${STAGED_FILES[@]}"}; do
		if ! mv -f "$TMP_DIR/$name" "$DIR/$name"; then
			restore_previous "$DIR" "$PHP_STAGED" "$HAD_OLD_PHP" ${installed[@]+"${installed[@]}"}
			fail "Could not replace $name. The previous files were put back; nothing was changed."
			return 1
		fi
		installed+=("$name")
	done

	# everything is in place: keep the previous versions as .bak and record the PHP source
	for name in ${installed[@]+"${installed[@]}"}; do
		if [ -f "$TMP_DIR/previous/$name" ]; then
			cp -p "$TMP_DIR/previous/$name" "$DIR/$name.bak" && info "Previous $name kept as $name.bak"
		fi
		ok "$name installed"
	done
	[ -f "$DIR/start.sh" ] && chmod +x "$DIR/start.sh"
	if [ "$PHP_STAGED" == "yes" ]; then
		if [ -f "$TMP_DIR/previous/php.ini" ]; then
			cp -p "$TMP_DIR/previous/php.ini" "$DIR/bin/php.ini.bak" && info "Previous php.ini kept as bin/php.ini.bak (local edits to php.ini are not carried over)"
		fi
		printf '%s\n' "$WANTED_SOURCE" > "$SOURCE_FILE"
		rm -rf "$DIR/bin/php7.bak"
		ok "PHP installed in bin/php7"
	fi

	# The phar itself is not run here: running it would unpack a phar cache in the temp folder (and clean up other,
	# unused ones) just to print a version that the release tag above already shows.

	echo ""
	echo "${C_OK}PocketMine-Fenix is ready in $DIR${C_RESET}"
	echo ""
	echo "To start the server, run:"
	echo "${C_WARN}    cd \"$DIR\"${C_RESET}"
	echo "${C_WARN}    ./start.sh${C_RESET}"
	echo ""
	if [ "$SKIP_PHP" == "1" ] && [ ! -f "$DIR/bin/php7/bin/php" ]; then
		# -n: start.sh looks for PHP in its own folder's bin/php7, then on PATH; nothing else
		warn "PHP was not installed (-n). start.sh uses $DIR/bin/php7/bin/php if it exists, otherwise \"php\" on your PATH."
		if [ "$PWD" != "$DIR" ] && [ -f "$PWD/bin/php7/bin/php" ]; then
			warn "Your PHP in $PWD/bin/php7 is not in the server folder: move that bin/php7 folder to $DIR/bin/php7."
		fi
		info "To use a PHP somewhere else, start the server with: ./start.sh -p /path/to/php"
		echo ""
	fi
	echo "The first start asks a few questions (language, server name, ports...)."
	echo "To update later, run this installer again in the same folder."
	echo ""
	return 0
}

step() { echo ""; echo "${C_STEP}==> $1${C_RESET}"; }
ok() { echo "${C_OK}    $1${C_RESET}"; }
info() { echo "    $1"; }
warn() { echo "${C_WARN}    [WARNING] $1${C_RESET}"; }

cleanup() {
	if [ -n "${TMP_DIR:-}" ] && [ -d "$TMP_DIR" ]; then
		rm -rf "$TMP_DIR"
	fi
}

# Prints the error to stderr. Callers return 1 afterwards.
fail() {
	{
		echo ""
		echo "${C_ERR}[ERROR] $1${C_RESET}"
		echo ""
		echo "${C_WARN}Your worlds, players, plugins and settings were not touched.${C_RESET}"
		echo "${C_WARN}Help: https://github.com/$FENIX_REPO/blob/HEAD/INSTALL.md${C_RESET}"
	} >&2
}

check_tools() {
	if command -v curl > /dev/null 2>&1; then
		HTTP_TOOL="curl"
	elif command -v wget > /dev/null 2>&1; then
		HTTP_TOOL="wget"
	else
		fail "curl or wget is needed. Install one of them (for example: sudo apt install curl) and run the installer again."
		return 1
	fi
	if command -v sha256sum > /dev/null 2>&1; then
		SHA_TOOL="sha256sum"
	elif command -v shasum > /dev/null 2>&1; then
		SHA_TOOL="shasum"
	else
		fail "sha256sum or shasum is needed to verify downloads."
		return 1
	fi
	command -v tar > /dev/null 2>&1 || { fail "tar is needed. Install it and run the installer again."; return 1; }
}

sha256_of() {
	if [ "$SHA_TOOL" == "sha256sum" ]; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi
}

file_size() { wc -c < "$1" | tr -d ' '; }

# http_fetch <url> <output file> [api]: downloads over HTTPS only (TLS 1.2+) and prints the HTTP status code
# ("000" when there was no answer at all).
http_fetch() {
	local url="$1" out="$2" accept=() status
	if [ "${3:-}" == "api" ]; then accept=(-H "Accept: application/vnd.github+json"); fi
	if [ "$HTTP_TOOL" == "curl" ]; then
		status="$(curl -q -sS -L --proto '=https' --proto-redir '=https' --tlsv1.2 -A "$USER_AGENT" ${accept[@]+"${accept[@]}"} -o "$out" -w '%{http_code}' "$url" 2> /dev/null)" || true
		printf '%s' "${status:-000}"
	else
		local header=()
		if [ "${3:-}" == "api" ]; then header=(--header="Accept: application/vnd.github+json"); fi
		if wget -q --https-only --secure-protocol=TLSv1_2 -U "$USER_AGENT" ${header[@]+"${header[@]}"} -O "$out" "$url"; then
			printf '200'
		else
			printf '000'
		fi
	fi
}

# release_assets <repo> <tag or empty for latest>: prints "TAG|<tag>" and "name|size|sha256|url" lines.
# On failure prints the reason to stderr and returns 1.
release_assets() {
	local repo="$1" tag="$2" url status json_file="$TMP_DIR/release.json"
	if [ -z "$tag" ]; then
		url="https://api.github.com/repos/$repo/releases/latest"
	else
		url="https://api.github.com/repos/$repo/releases/tags/$tag"
	fi
	status="$(http_fetch "$url" "$json_file" api)"
	case "$status" in
		200) ;;
		403|429) fail "GitHub refused the request because of its rate limit (60 requests per hour per IP address without an account). Wait an hour, or try from another network, and run the installer again."; return 1 ;;
		404) fail "Release not found: $url"; return 1 ;;
		000) fail "Could not reach GitHub ($url). Check your internet connection. With wget, a GitHub rate limit also shows up like this; waiting an hour helps."; return 1 ;;
		*) fail "GitHub answered with HTTP $status for $url. Try again later."; return 1 ;;
	esac
	# One "key":value per line: split on commas and on "{" (start of each asset object), whatever the key order.
	tr ',' '\n' < "$json_file" | tr '{' '\n' | sed 's/^[[:space:]]*//; s/":[[:space:]]*/":/' | awk -F'"' '
		/^"name":/           { name = $4; size = ""; digest = ""; next }
		/^"tag_name":/       { print "TAG|" $4; next }
		/^"size":/           { split($0, a, ":"); size = a[2]; next }
		/^"digest":"sha256:/ { digest = substr($4, 8); next }
		/^"browser_download_url":/ { if(name != "") print name "|" size "|" digest "|" $4; name = "" }
	'
}

asset_field() { # <assets> <name> <field 2..4>
	printf '%s\n' "$1" | awk -F'|' -v n="$2" -v f="$3" '$1 == n { print $f; exit }'
}

# download_verified <assets> <name> <destination> <sha256 or empty> <origin>
download_verified() {
	local assets="$1" name="$2" dest="$3" digest="$4" size url actual status
	url="$(asset_field "$assets" "$name" 4)"
	[ -n "$url" ] || { fail "The release has no file named $name."; return 1; }
	size="$(asset_field "$assets" "$name" 2)"
	status="$(http_fetch "$url" "$dest")"
	[ "$status" == "200" ] || { fail "Download of $name failed (HTTP $status). Nothing was changed; run the installer again."; return 1; }
	actual="$(file_size "$dest")"
	if [ -n "$size" ] && [ "$actual" != "$size" ]; then
		fail "Download of $name is incomplete ($actual of $size bytes). Nothing was changed; run the installer again."
		return 1
	fi
	if [ -n "$digest" ]; then
		actual="$(sha256_of "$dest")"
		[ "$actual" == "$digest" ] || { fail "Checksum mismatch for $name: expected $digest, got $actual. The download is damaged; nothing was changed."; return 1; }
		ok "$name: $size bytes, SHA-256 matches the release"
	else
		warn "$name: the release publishes no checksum; only the size ($size bytes) was checked."
	fi
}

# download_pinned <url> <name> <destination> <sha256>: the expected checksum is built into this script.
download_pinned() {
	local url="$1" name="$2" dest="$3" pinned="$4" status actual
	status="$(http_fetch "$url" "$dest")"
	[ "$status" == "200" ] || { fail "Download of $name failed (HTTP $status). Nothing was changed; run the installer again."; return 1; }
	actual="$(sha256_of "$dest")"
	if [ "$actual" != "$pinned" ]; then
		fail "Checksum mismatch for $name: this installer expects $pinned, the download is $actual. Either the download is damaged or the file on GitHub was replaced. Nothing was changed. Run the installer again; if this keeps happening, please report it."
		return 1
	fi
	ok "$name: SHA-256 $pinned (pinned in this installer)"
}

# set_extension_dir <php.ini> <directory>: rewrites the extension_dir line without interpreting the path.
set_extension_dir() {
	local ini="$1" tmp="$1.new"
	EXT_DIR_VALUE="$2" awk '/^extension_dir/ { print "extension_dir=\"" ENVIRON["EXT_DIR_VALUE"] "\""; next } { print }' "$ini" > "$tmp" && mv "$tmp" "$ini"
}

# check_php <binary> <php.ini or empty> <extension dir or empty> <platform>
check_php() {
	# One call reports the version and the loaded extensions. PHPRC is empty, as in start.sh. The installed copy is
	# run with no extra arguments, exactly like start.sh runs it; the new copy (still in the temporary folder) gets
	# its php.ini and extension folder passed explicitly, because its php.ini already points at the final location.
	local bin="$1" args=() output code=0 report version loaded name missing="" said
	if [ -n "$2" ]; then args+=(-c "$2"); fi
	if [ -n "$3" ]; then args+=(-d "extension_dir=$3"); fi
	output="$(PHPRC="" "$bin" ${args[@]+"${args[@]}"} -r 'echo "FENIX-CHECK|", PHP_VERSION, "|", implode(",", array_filter(["pmmpthread", "chunkutils2", "leveldb", "igbinary", "webrtc"], "extension_loaded")), PHP_EOL;' 2>&1)" || code=$?
	report="$(printf '%s\n' "$output" | grep '^FENIX-CHECK|' | head -n 1)"
	said="$(printf '%s\n' "$output" | grep -v '^FENIX-CHECK|' | grep -v '^[[:space:]]*$' | head -n 5 | tr '\n' ' ')"
	if [ -n "$said" ]; then said=" PHP said: $said"; fi
	if [ "$code" != "0" ] || [ -z "$report" ]; then
		fail "The PHP for this system does not run here ($4, exit code $code).$said Nothing was changed."
		return 1
	fi
	version="$(printf '%s' "$report" | cut -d'|' -f2)"
	loaded=",$(printf '%s' "$report" | cut -d'|' -f3),"
	for name in pmmpthread chunkutils2 leveldb igbinary; do
		case "$loaded" in
			*",$name,"*) ;;
			*) missing="$missing $name" ;;
		esac
	done
	if [ -n "$missing" ]; then
		fail "This PHP is missing extensions that PocketMine-Fenix needs:$missing.$said Nothing was changed. Use the default PHP source."
		return 1
	fi
	ok "PHP $version runs and has the required extensions"
	case "$loaded" in
		*",webrtc,"*) ok "webrtc extension loaded (needed for NetherNet, the connection current Minecraft versions use)" ;;
		*)
			warn "This PHP has no \"webrtc\" extension. Players on current Minecraft versions will NOT be able to join:"
			warn "they connect through NetherNet, which needs it. Only older versions can join over RakNet."
			;;
	esac
}

# server_is_running <dir>: PocketMine writes its process id to server.lock while it runs.
server_is_running() {
	local pid
	[ -f "$1/server.lock" ] || return 1
	pid="$(tr -cd '0-9' < "$1/server.lock")"
	[ -n "$pid" ] || return 1
	kill -0 "$pid" 2> /dev/null || return 1
	ps -p "$pid" -o comm= 2> /dev/null | grep -qi php
}

# restore_previous <dir> <php staged yes/no> <had old php yes/no> <names already replaced...>
restore_previous() {
	local dir="$1" php_staged="$2" had_old_php="$3" name
	shift 3
	for name in "$@"; do
		if [ -f "$TMP_DIR/previous/$name" ]; then
			cp -p "$TMP_DIR/previous/$name" "$dir/$name"
		else
			rm -f "$dir/$name" # the file did not exist before this run
		fi
	done
	if [ "$php_staged" == "yes" ]; then
		rm -rf "$dir/bin/php7"
		if [ "$had_old_php" == "yes" ]; then mv "$dir/bin/php7.bak" "$dir/bin/php7"; fi
	fi
}

main "$@"
