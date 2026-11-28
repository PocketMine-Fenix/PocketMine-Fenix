#!/usr/bin/env bash
#
# PocketMine-Fenix installer for Linux and macOS. No root needed:
#
#     curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | bash
#
# What it does:
#   1. Picks the server folder: the current folder if it already contains a server, otherwise ./PocketMine-Fenix
#   2. Downloads PocketMine-Fenix.phar and start.sh from the latest GitHub release
#   3. Downloads a PHP build made for PocketMine (see "PHP binary source" below) into bin/php7
#   4. Checks the size and SHA-256 checksum of every download against what GitHub publishes
#   5. Fixes the php.ini extension path, checks that PHP works, then says how to start the server
#
# It is safe to run again: it only replaces PocketMine-Fenix.phar, start.sh and bin/php7.
# worlds/, players/, plugins/, plugin_data/, server.properties, pocketmine.yml and every other file are never touched.
# A replaced start.sh or phar is kept as <name>.bak.
# The only network traffic is to api.github.com (release information) and github.com (the downloads).
#
# Options (or environment variables, handy with "curl | bash"):
#   -d DIR      / FENIX_DIR           Server folder
#   -v TAG      / FENIX_VERSION       Release tag to install, e.g. 5.48.0 (default: latest release)
#   -s SOURCE   / FENIX_PHP_SOURCE    PHP binaries release, "owner/repo@tag"
#   -p VERSION  / FENIX_PHP_VERSION   PHP version, e.g. 8.4
#   -n          / FENIX_SKIP_PHP=1    Do not install or update PHP
#
# Example: curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | FENIX_DIR=~/mc bash

# ============================================================================================
#  PHP binary source -- the one setting to change when switching PHP providers.
#  Format: "<GitHub owner>/<repository>@<release tag>". The release must contain assets named
#  PHP-<version>-Linux-x86_64-PM5.tar.gz / PHP-<version>-MacOS-<arch>-PM5.tar.gz / PHP-<version>-Windows-x64-PM5.zip
#  (the naming used by pmmp/PHP-Binaries and its continuations). Keep install.ps1 in sync.
#  Pinned to an immutable build so every install gets the same, tested binary.
# ============================================================================================
FENIX_DEFAULT_PHP_SOURCE="axolotl-pm/PHP-Binaries@php-build-42"
FENIX_DEFAULT_PHP_VERSION="8.4"

FENIX_REPO="PocketMine-Fenix/PocketMine-Fenix"
USER_AGENT="PocketMine-Fenix-installer"

set -u

DIR="${FENIX_DIR:-}"
VERSION="${FENIX_VERSION:-}"
PHP_SOURCE="${FENIX_PHP_SOURCE:-$FENIX_DEFAULT_PHP_SOURCE}"
PHP_VERSION="${FENIX_PHP_VERSION:-$FENIX_DEFAULT_PHP_VERSION}"
SKIP_PHP="${FENIX_SKIP_PHP:-0}"

while getopts "d:v:s:p:n" OPTION; do
	case ${OPTION} in
		d) DIR="$OPTARG" ;;
		v) VERSION="$OPTARG" ;;
		s) PHP_SOURCE="$OPTARG" ;;
		p) PHP_VERSION="$OPTARG" ;;
		n) SKIP_PHP=1 ;;
		*) echo "Unknown option. See the top of install.sh for usage."; exit 1 ;;
	esac
done

if [ -t 1 ]; then
	C_STEP=$'\033[36m'; C_OK=$'\033[32m'; C_ERR=$'\033[31m'; C_WARN=$'\033[33m'; C_RESET=$'\033[0m'
else
	C_STEP=""; C_OK=""; C_ERR=""; C_WARN=""; C_RESET=""
fi

step() { echo ""; echo "${C_STEP}==> $1${C_RESET}"; }
ok() { echo "${C_OK}    $1${C_RESET}"; }
info() { echo "    $1"; }

TMP_DIR=""
cleanup() {
	if [ -n "$TMP_DIR" ] && [ -d "$TMP_DIR" ]; then
		rm -rf "$TMP_DIR"
	fi
}
trap cleanup EXIT

fail() {
	echo ""
	echo "${C_ERR}[ERROR] $1${C_RESET}"
	echo ""
	echo "${C_WARN}Nothing in your worlds, players, plugins or settings was changed.${C_RESET}"
	echo "${C_WARN}Help: https://github.com/$FENIX_REPO/blob/stable/INSTALL.md${C_RESET}"
	exit 1
}

# ---------------------------------------------------------------- tools
if command -v curl > /dev/null 2>&1; then
	http_get() { curl -fsSL -A "$USER_AGENT" -H "Accept: application/vnd.github+json" "$1"; }
	http_download() { curl -fsSL -A "$USER_AGENT" -o "$2" "$1"; }
elif command -v wget > /dev/null 2>&1; then
	http_get() { wget -q -O - -U "$USER_AGENT" --header="Accept: application/vnd.github+json" "$1"; }
	http_download() { wget -q -O "$2" -U "$USER_AGENT" "$1"; }
else
	fail "curl or wget is needed. Install one of them (for example: sudo apt install curl) and run the installer again."
fi

if command -v sha256sum > /dev/null 2>&1; then
	sha256_of() { sha256sum "$1" | cut -d' ' -f1; }
elif command -v shasum > /dev/null 2>&1; then
	sha256_of() { shasum -a 256 "$1" | cut -d' ' -f1; }
else
	fail "sha256sum or shasum is needed to verify downloads."
fi

command -v tar > /dev/null 2>&1 || fail "tar is needed. Install it and run the installer again."

file_size() { wc -c < "$1" | tr -d ' '; }

# ---------------------------------------------------------------- GitHub release metadata
# Prints "name|size|sha256|url" for every asset of a release, without needing jq.
release_assets() {
	local repo="$1" tag="$2" url json
	if [ -z "$tag" ]; then
		url="https://api.github.com/repos/$repo/releases/latest"
	else
		url="https://api.github.com/repos/$repo/releases/tags/$tag"
	fi
	json="$(http_get "$url")" || fail "Could not get release information from $url. Check your internet connection (GitHub allows 60 requests per hour without an account)."
	printf '%s' "$json" | tr ',' '\n' | sed 's/^[[:space:]]*//; s/":[[:space:]]*/":/' | awk -F'"' '
		/^\{?"name":/        { name = $4; size = ""; digest = ""; next }
		/^"tag_name":/       { print "TAG|" $4; next }
		/^"size":/           { split($0, a, ":"); size = a[2]; next }
		/^"digest":"sha256:/ { digest = substr($4, 8); next }
		/^"browser_download_url":/ { if(name != "") print name "|" size "|" digest "|" $4; name = "" }
	'
}

asset_field() { # <assets> <name> <field 2..4>
	printf '%s\n' "$1" | awk -F'|' -v n="$2" -v f="$3" '$1 == n { print $f; exit }'
}

# download_verified <assets> <name> <destination>
download_verified() {
	local assets="$1" name="$2" dest="$3" size digest url actual
	url="$(asset_field "$assets" "$name" 4)"
	[ -n "$url" ] || fail "The release has no file named $name."
	size="$(asset_field "$assets" "$name" 2)"
	digest="$(asset_field "$assets" "$name" 3)"
	http_download "$url" "$dest" || fail "Download of $name failed. Run the installer again."
	actual="$(file_size "$dest")"
	if [ -n "$size" ] && [ "$actual" != "$size" ]; then
		fail "Download of $name is incomplete ($actual of $size bytes). Run the installer again."
	fi
	if [ -n "$digest" ]; then
		actual="$(sha256_of "$dest")"
		[ "$actual" == "$digest" ] || fail "Checksum mismatch for $name: expected $digest, got $actual. The download was damaged or tampered with; nothing was installed."
		ok "$name: $size bytes, SHA-256 $digest verified"
	else
		ok "$name: $size bytes verified (this release publishes no checksum)"
	fi
}

# ---------------------------------------------------------------- folder
if [ -z "$DIR" ]; then
	if [ -f ./PocketMine-Fenix.phar ] || [ -f ./server.properties ] || [ -f ./pocketmine.yml ] || [ -f ./start.sh ]; then
		DIR="$PWD"
	else
		DIR="$PWD/PocketMine-Fenix"
	fi
fi
mkdir -p "$DIR" || fail "Could not create the folder $DIR."
DIR="$(cd "$DIR" && pwd)"
TMP_DIR="$(mktemp -d "$DIR/.fenix-installer-tmp.XXXXXX")" || fail "Could not create a temporary folder in $DIR."

echo ""
echo "${C_WARN}PocketMine-Fenix installer${C_RESET}"
info "Server folder: $DIR"

# ---------------------------------------------------------------- platform
OS="$(uname -s)"
ARCH="$(uname -m)"
case "$OS" in
	Linux)
		if [ "$ARCH" == "x86_64" ] || [ "$ARCH" == "amd64" ]; then
			PHP_PLATFORM="Linux-x86_64"
		else
			fail "There is no prebuilt PHP for Linux on $ARCH yet. Build one with build/php/compile.sh from the PocketMine-Fenix repository, put it in $DIR/bin/php7, and run this installer with -n."
		fi
		;;
	Darwin)
		if [ "$ARCH" == "arm64" ]; then PHP_PLATFORM="MacOS-arm64"; else PHP_PLATFORM="MacOS-x86_64"; fi
		;;
	*)
		fail "Unsupported system: $OS. On Windows, use install.ps1 instead."
		;;
esac

# ---------------------------------------------------------------- server files
step "Downloading PocketMine-Fenix"
ASSETS="$(release_assets "$FENIX_REPO" "$VERSION")"
info "Release $(asset_field "$ASSETS" TAG 2)"
for name in PocketMine-Fenix.phar start.sh; do
	target="$DIR/$name"
	digest="$(asset_field "$ASSETS" "$name" 3)"
	if [ -n "$digest" ] && [ -f "$target" ] && [ "$(sha256_of "$target")" == "$digest" ]; then
		ok "$name is already up to date"
		continue
	fi
	download_verified "$ASSETS" "$name" "$TMP_DIR/$name"
	if [ -f "$target" ]; then
		cp -p "$target" "$target.bak"
		info "Previous $name kept as $name.bak"
	fi
	mv -f "$TMP_DIR/$name" "$target" || fail "Could not replace $name."
done
chmod +x "$DIR/start.sh"

# ---------------------------------------------------------------- PHP
PHP_BIN="$DIR/bin/php7/bin/php"
SOURCE_FILE="$DIR/bin/.php-source"
PHP_ASSET="PHP-$PHP_VERSION-$PHP_PLATFORM-PM5.tar.gz"
WANTED_SOURCE="$PHP_SOURCE $PHP_ASSET"
PHP_REPO="${PHP_SOURCE%@*}"
PHP_TAG="${PHP_SOURCE#*@}"
if [ "$PHP_REPO" == "$PHP_SOURCE" ] || [ -z "$PHP_TAG" ]; then
	fail "Invalid PHP source '$PHP_SOURCE'. Expected owner/repo@tag."
fi

if [ "$SKIP_PHP" == "1" ]; then
	step "Skipping PHP (-n)"
else
	step "Getting PHP $PHP_VERSION"
	INSTALLED_SOURCE=""
	if [ -f "$SOURCE_FILE" ]; then INSTALLED_SOURCE="$(cat "$SOURCE_FILE")"; fi
	if [ -x "$PHP_BIN" ] && [ "$INSTALLED_SOURCE" == "$WANTED_SOURCE" ]; then
		ok "PHP from $PHP_SOURCE is already installed"
	else
		info "Source: https://github.com/$PHP_REPO/releases/tag/$PHP_TAG"
		PHP_ASSETS="$(release_assets "$PHP_REPO" "$PHP_TAG")"
		download_verified "$PHP_ASSETS" "$PHP_ASSET" "$TMP_DIR/$PHP_ASSET"
		mkdir -p "$TMP_DIR/php"
		tar -xzf "$TMP_DIR/$PHP_ASSET" -C "$TMP_DIR/php" || fail "Could not unpack $PHP_ASSET."
		[ -x "$TMP_DIR/php/bin/php7/bin/php" ] || fail "$PHP_ASSET does not contain bin/php7/bin/php."
		mkdir -p "$DIR/bin"
		if [ -d "$DIR/bin/php7" ]; then
			mv "$DIR/bin/php7" "$TMP_DIR/php7-old" || fail "Could not replace bin/php7. Stop the server first."
		fi
		mv "$TMP_DIR/php/bin/php7" "$DIR/bin/php7" || fail "Could not install bin/php7."
		printf '%s\n' "$WANTED_SOURCE" > "$SOURCE_FILE"
		ok "PHP installed in bin/php7"
	fi

	# The binaries are built with a hard-coded extension directory; point php.ini at the real one.
	PHP_INI="$DIR/bin/php7/bin/php.ini"
	EXTENSION_DIR="$(find "$DIR/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" 2> /dev/null | head -n 1)"
	if [ -f "$PHP_INI" ] && [ -n "$EXTENSION_DIR" ] && grep -q '^extension_dir' "$PHP_INI"; then
		sed -i.bak "s{^extension_dir=.*{extension_dir=\"$EXTENSION_DIR\"{" "$PHP_INI" && rm -f "$PHP_INI.bak"
	fi
fi

# ---------------------------------------------------------------- checks
step "Checking that everything works"
if [ "$SKIP_PHP" != "1" ]; then
	PHP_VERSION_TEXT="$(PHPRC="" "$PHP_BIN" -r 'echo PHP_VERSION;' 2> /dev/null)" || fail "The downloaded PHP does not run on this system ($OS $ARCH)."
	PHPRC="" "$PHP_BIN" -r 'exit(extension_loaded("pmmpthread") && extension_loaded("chunkutils2") && extension_loaded("leveldb") && extension_loaded("igbinary") ? 0 : 4);' 2> /dev/null \
		|| fail "The downloaded PHP is missing extensions that PocketMine-Fenix needs. Try another PHP source (-s)."
	ok "PHP $PHP_VERSION_TEXT runs and has the required extensions"
	if PHPRC="" "$PHP_BIN" -r 'exit(extension_loaded("webrtc") ? 0 : 5);' 2> /dev/null; then
		ok "webrtc extension loaded (needed for NetherNet, the connection current Minecraft versions use)"
	else
		echo "${C_WARN}    [WARNING] This PHP has no \"webrtc\" extension. Current Minecraft versions connect through NetherNet,${C_RESET}"
		echo "${C_WARN}              which needs it. On a PocketMine-Fenix version that uses NetherNet, players on those${C_RESET}"
		echo "${C_WARN}              Minecraft versions will not be able to join. Use the default PHP source (no -s).${C_RESET}"
	fi
	if SERVER_VERSION="$(PHPRC="" "$PHP_BIN" "$DIR/PocketMine-Fenix.phar" --version 2> /dev/null | head -n 1)" && [ -n "$SERVER_VERSION" ]; then
		ok "$SERVER_VERSION"
	fi
fi

echo ""
echo "${C_OK}PocketMine-Fenix is ready in $DIR${C_RESET}"
echo ""
echo "To start the server, run:"
echo "${C_WARN}    cd \"$DIR\"${C_RESET}"
echo "${C_WARN}    ./start.sh${C_RESET}"
echo ""
echo "The first start asks a few questions (language, server name, ports...)."
echo "To update later, run this installer again in the same folder."
echo ""
