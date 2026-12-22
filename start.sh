#!/usr/bin/env bash
#PocketMine-Fenix: "sh start.sh" runs dash on Debian and Ubuntu, which fails on the bash syntax below with a
#misleading "PHP does not run on this system"; this check is plain sh
if [ -z "${BASH_VERSION:-}" ]; then
	echo "[ERROR] start.sh needs bash. Start the server with: ./start.sh (or: bash start.sh)" >&2
	exit 1
fi
DIR="$(cd -P "$( dirname "${BASH_SOURCE[0]}" )" && pwd)"
cd "$DIR" || { echo "Couldn't change directory to $DIR"; exit 1; }

while getopts "p:f:l" OPTION 2> /dev/null; do
	case ${OPTION} in
		p)
			PHP_BINARY="$OPTARG"
			;;
		f)
			POCKETMINE_FILE="$OPTARG"
			;;
		l)
			DO_LOOP="yes"
			;;
		\?)
			break
			;;
	esac
done
#PocketMine-Fenix: pass the server only what is left; PHP stops reading its options at the path after -p or -f, so
#"-p php --data=folder" silently lost --data. Can go when upstream's start.sh does this.
shift $((OPTIND - 1))

INSTALL_HELP="https://github.com/PocketMine-Fenix/PocketMine-Fenix/blob/HEAD/INSTALL.md"
INSTALL_CMD="curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | bash"

fail_with_help() {
	echo ""
	for line in "$@"; do
		echo "$line"
	done
	echo ""
	echo "        To download everything automatically, run this inside this folder:"
	echo "            $INSTALL_CMD"
	echo "        Step-by-step instructions: $INSTALL_HELP"
	echo ""
	exit 1
}

#PocketMine-Fenix: an update on Windows moves the running phar aside and then moves the new one in; if the server
#stopped in between, put a phar back in place (the verified new one, or else the one that was moved aside). Runs
#before every start, so that a restart loop recovers too.
recover_interrupted_update() {
	local name="$1" candidate replaced=""
	[ -e "./$name" ] && return
	#newest moved-aside phar; a glob keeps any character of the folder path intact (an unmatched pattern stays
	#literal and fails the -f test)
	for candidate in "./$name".replaced-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]; do
		if [ -f "$candidate" ] && { [ -z "$replaced" ] || [ "$candidate" -nt "$replaced" ]; }; then
			replaced="$candidate"
		fi
	done
	[ -z "$replaced" ] && return
	if [ -f "./$name.new" ]; then
		mv -f "./$name.new" "./$name" && echo "[NOTICE] Finished an interrupted update: $name.new is now $name."
	else
		mv -f "$replaced" "./$name" && echo "[NOTICE] Restored $name from ${replaced#./} after an interrupted update."
	fi
}

recover_interrupted_updates() {
	if [ "$CUSTOM_POCKETMINE_FILE" != "yes" ]; then
		recover_interrupted_update PocketMine-Fenix.phar
		recover_interrupted_update PocketMine-MP.phar
	fi
}

CUSTOM_POCKETMINE_FILE="no"
if [ "$POCKETMINE_FILE" != "" ]; then
	CUSTOM_POCKETMINE_FILE="yes"
fi
recover_interrupted_updates

PHP_FROM_PATH="no"
if [ "$PHP_BINARY" == "" ]; then
	if [ -f ./bin/php7/bin/php ]; then
		export PHPRC=""
		PHP_BINARY="./bin/php7/bin/php"
	elif [[ -n $(type php 2> /dev/null) ]]; then
		PHP_BINARY=$(type -p php)
		PHP_FROM_PATH="yes"
	else
		fail_with_help "[ERROR] PHP was not found." \
			"        PocketMine-Fenix needs its own PHP build in $PWD/bin/php7."
	fi
fi

if [ "$POCKETMINE_FILE" == "" ]; then
	if [ -f ./PocketMine-Fenix.phar ]; then
		POCKETMINE_FILE="./PocketMine-Fenix.phar"
	elif [ -f ./PocketMine-MP.phar ]; then
		POCKETMINE_FILE="./PocketMine-MP.phar"
		echo "[NOTICE] Using PocketMine-MP.phar (old file name). New releases are called PocketMine-Fenix.phar; the installer downloads it."
	else
		fail_with_help "[ERROR] PocketMine-Fenix.phar was not found in $PWD."
	fi
fi

if ! "$PHP_BINARY" -r 'exit(0);' > /dev/null 2>&1; then
	fail_with_help "[ERROR] The PHP program at $PHP_BINARY does not run on this system." \
		"        It may be built for another operating system or CPU (for example x86_64 vs arm64)."
fi

CHECK_RESULT=0
"$PHP_BINARY" -r 'exit(version_compare(PHP_VERSION, "8.1.0") >= 0 ? 0 : 3);' > /dev/null 2>&1 || CHECK_RESULT=$?
if [ "$CHECK_RESULT" -eq 3 ]; then
	fail_with_help "[ERROR] PocketMine-Fenix needs PHP 8.1 or newer, but $PHP_BINARY is PHP $("$PHP_BINARY" -r 'echo PHP_VERSION;')."
fi

"$PHP_BINARY" -r 'exit(extension_loaded("pmmpthread") && extension_loaded("chunkutils2") && extension_loaded("leveldb") ? 0 : 4);' > /dev/null 2>&1 || CHECK_RESULT=$?
if [ "$CHECK_RESULT" -eq 4 ]; then
	if [ "$PHP_FROM_PATH" == "yes" ]; then
		WHERE="The PHP found in your PATH ($PHP_BINARY)"
	else
		WHERE="The PHP at $PHP_BINARY"
	fi
	# show what PHP itself says when it starts (for example "Unable to load dynamic library ... opcache.so")
	PHP_STARTUP_MESSAGES="$("$PHP_BINARY" -r '' 2>&1 | head -n 5)"
	if [ -n "$PHP_STARTUP_MESSAGES" ]; then
		echo ""
		echo "PHP says:"
		echo "$PHP_STARTUP_MESSAGES"
	fi
	fail_with_help "[ERROR] $WHERE is missing extensions that PocketMine-Fenix needs (pmmpthread, chunkutils2, leveldb...)." \
		"        If PHP says it cannot load extensions (for example opcache.so), the php.ini extension_dir is wrong; running the installer again fixes it."
fi

# webrtc is needed for NetherNet, the connection current Minecraft clients use; warn but keep starting
if ! "$PHP_BINARY" -r 'exit(extension_loaded("webrtc") ? 0 : 5);' > /dev/null 2>&1; then
	echo ""
	echo "[WARNING] The PHP at $PHP_BINARY has no \"webrtc\" extension."
	echo "          Players on current Minecraft versions will NOT be able to join: they connect through NetherNet,"
	echo "          which needs this extension. Only older Minecraft versions can still join (over RakNet)."
	echo "          To update PHP, run this inside this folder:"
	echo "              $INSTALL_CMD"
	echo ""
fi

LOOPS=0

handle_exit_code() {
	local exitcode=$1
	if [ "$exitcode" -eq 134 ] || [ "$exitcode" -eq 139 ]; then #SIGABRT/SIGSEGV
		echo ""
		echo "ERROR: The server process was killed due to a critical error (code $exitcode) which could indicate a problem with PHP."
		echo "Updating your PHP binary is recommended."
		echo "If this keeps happening, please open a bug report."
		echo ""
	elif [ "$exitcode" -eq 137 ]; then #SIGKILL #PocketMine-Fenix: 137 and 143 were swapped; can go when upstream fixes it
		echo ""
		echo "WARNING: Server was forcibly killed! (code 137)"
		#PocketMine-Fenix: the server kills itself this way too, so the OOM Killer is not the only explanation
		echo "The server also ends like this after a crash, or when stopping takes too long: if you see a crash report or an error above, that is the cause (crash reports are kept in the crashdumps folder)."
		echo "If not, and you didn't kill the server manually, this probably means the server used too much memory and was killed by the system's OOM Killer."
		echo "Please ensure your system has enough available RAM."
		echo ""
	elif [ "$exitcode" -ne 0 ] && [ "$exitcode" -ne 143 ]; then #normal exit / SIGTERM #PocketMine-Fenix: see above
		echo ""
		echo "WARNING: Server did not shut down correctly! (code $exitcode)"
		echo ""
	fi
}

set +e

if [ "$DO_LOOP" == "yes" ]; then
	while true; do
		if [ ${LOOPS} -gt 0 ]; then
			echo "Restarted $LOOPS times"
		fi
		recover_interrupted_updates
		"$PHP_BINARY" "$POCKETMINE_FILE" "$@"
		handle_exit_code $?
		echo "To escape the loop, press CTRL+C now. Otherwise, wait 5 seconds for the server to restart."
		echo ""
		sleep 5
		((LOOPS++))
	done
else
	"$PHP_BINARY" "$POCKETMINE_FILE" "$@"
	exitcode=$?
	handle_exit_code $exitcode
	exit $exitcode
fi
