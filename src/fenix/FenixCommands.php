<?php

/*
 *
 * This file is part of PocketMine-Fenix.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine-Fenix contributors
 * @link https://github.com/PocketMine-Fenix/PocketMine-Fenix
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix;

use pocketmine\fenix\command\UpdatePmCommand;
use pocketmine\fenix\command\WhatsNewCommand;
use pocketmine\fenix\performance\PerformanceCommand;
use pocketmine\fenix\updater\GitHubUpdateChecker;
use pocketmine\permission\DefaultPermissions;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionManager;
use pocketmine\Server;

/**
 * PocketMine-Fenix: registers the permissions and commands that PocketMine-Fenix adds on top of upstream.
 * Called once from Server::__construct(), right after the core commands are registered.
 */
final class FenixCommands{

	private function __construct(){
		//NOOP
	}

	public static function register(Server $server) : void{
		$permissionManager = PermissionManager::getInstance();
		$operatorRoot = $permissionManager->getPermission(DefaultPermissions::ROOT_OPERATOR);
		$userRoot = $permissionManager->getPermission(DefaultPermissions::ROOT_USER);
		if($operatorRoot === null || $userRoot === null){
			throw new \LogicException("Core permissions must be registered before PocketMine-Fenix permissions");
		}
		DefaultPermissions::registerPermission(new Permission(GitHubUpdateChecker::PERMISSION_UPDATEPM, "Allows the user to update the server to the latest version"), [$operatorRoot]);
		DefaultPermissions::registerPermission(new Permission(GitHubUpdateChecker::PERMISSION_WHATSNEW, "Allows the user to view the latest release notes"), [$userRoot]);
		DefaultPermissions::registerPermission(new Permission(PerformanceCommand::PERMISSION, "Allows the user to use /performance (profiles and performance check)"), [$operatorRoot]);

		$server->getCommandMap()->registerAll("pocketmine", [
			new UpdatePmCommand(),
			new WhatsNewCommand(),
			new PerformanceCommand(),
		]);
	}
}
