#!/bin/bash

set -e

# Detect unowned files (this is a common docker issue)
BAD_COUNT=$(find /data /plugins ! -user pocketmine | wc -l)
if [ "$BAD_COUNT" -gt 0 ]; then
	echo "=== WARNING ==="
	echo "Detected $BAD_COUNT files in /data or /plugins not owned by the user \"pocketmine\"!"
	echo "For example:"
	find /data /plugins ! -user pocketmine | head
	echo "This may cause problems when running the server."
	echo "If you mount /data and /plugins from a local directory, consider running \`chown -R 1000:1000 \$MOUNT\` (replace \$MOUNT with your local directory) (you may need sudo to run this)"
	echo "==============="
	# Continue running the server since this is not necessarily fatal
fi

# Install plugins from separated-separated env var $POCKETMINE_PLUGINS
# Versions can be appended to plugin name separated by a colon
# Example: POCKETMINE_PLUGINS="EconomyAPI:5.7.2 PurePerms PureChat:1.4.11"
if [ ! -z "$POCKETMINE_PLUGINS" ]; then
	for PLUGIN in $(echo "$POCKETMINE_PLUGINS" | tr " " "\n"); do
		PLUGIN_NAME=$(echo "$PLUGIN::" | cut -d: -f1)
		PLUGIN_VERSION=$(echo "$PLUGIN::" | cut -d: -f2) # The trailing :: ensures that `cut` won't take the first field as the second field

		if [ ! -f "/plugins/$PLUGIN_NAME.phar" ]; then
			echo "Installing $PLUGIN_NAME:$PLUGIN_VERSION from Poggit"
			#Poggit is archived and may redirect to an HTML page; only keep the file if it is a phar
			if ! wget -O "/plugins/$PLUGIN_NAME.phar" "https://poggit.pmmp.io/get/$PLUGIN_NAME/$PLUGIN_VERSION" || [ "$(head -c 5 "/plugins/$PLUGIN_NAME.phar")" != "<?php" ]; then
				rm -f "/plugins/$PLUGIN_NAME.phar"
				echo "Could not download $PLUGIN_NAME from Poggit; put the plugin phar in /plugins yourself" >&2
			fi
		fi
	done
fi

# Run the server
cd /opt/pocketmine
read -ra pm_args <<<"$POCKETMINE_ARGS"
exec php PocketMine-Fenix.phar --no-wizard --enable-ansi --data=/data --plugins=/plugins "${pm_args[@]}"
