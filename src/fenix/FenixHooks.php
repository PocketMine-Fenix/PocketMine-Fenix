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

use pocketmine\crash\CrashDumpData;
use pocketmine\fenix\console\StartupBanner;
use pocketmine\fenix\crash\PluginCrashNotice;
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\fenix\network\AcceptedProtocols;
use pocketmine\fenix\network\MultiversionInfo;
use pocketmine\fenix\network\NetherNetCheck;
use pocketmine\fenix\performance\diagnosis\DiagnosisSampler;
use pocketmine\fenix\privacy\ExternalReports;
use pocketmine\fenix\privacy\TimezoneFallback;
use pocketmine\fenix\updater\GitHubUpdateChecker;
use pocketmine\fenix\world\ChunkMemoryGuard;
use pocketmine\fenix\world\JavaWorldFormats;
use pocketmine\Server;
use pocketmine\updater\UpdateChecker;
use pocketmine\world\format\io\WorldProviderManager;
use pocketmine\YmlServerProperties;
use function microtime;

/**
 * PocketMine-Fenix: every call that upstream's Server makes into Fenix code. Keeping them here means src/Server.php
 * only carries one-line hooks, which keeps upstream merges simple (see UPSTREAM.md).
 */
final class FenixHooks{

	private function __construct(){
		//NOOP
	}

	/**
	 * After pocketmine.yml and server.properties are loaded.
	 */
	public static function onConfigLoaded(Server $server) : void{
		$logger = $server->getLogger();
		AcceptedProtocols::configure($server->getConfigGroup(), $logger);
		foreach(MultiversionInfo::describeLines() as $line){
			$logger->info($line);
		}

		$fenixLang = new FenixLanguage($server->getLanguage()->getLang());
		$timezoneNotice = TimezoneFallback::getNotice($fenixLang);
		if($timezoneNotice !== null){
			$logger->warning($timezoneNotice);
		}

		$config = $server->getConfigGroup();
		// reading these goes through ExternalReports (the pocketmine.yml value through ProfileOverlay::property(), a
		// command-line value through ExternalReports::commandLineProperty()), which forces them off without the opt-in
		$statistics = $config->getPropertyBool(YmlServerProperties::ANONYMOUS_STATISTICS_ENABLED, false);
		$autoReport = $config->getPropertyBool(YmlServerProperties::AUTO_REPORT_ENABLED, false);
		$notice = ExternalReports::getActive()?->getNotice($fenixLang);
		if($notice !== null){
			$logger->warning($notice);
		}
		$logger->debug("External reports: anonymous statistics " . ($statistics ? "on" : "off") . ", crash auto-report " . ($autoReport ? "on" : "off"));
		if($autoReport){
			$logger->warning("auto-report.enabled is true: crash dumps (including parts of your code and settings) are sent to " .
				$config->getPropertyString(YmlServerProperties::AUTO_REPORT_HOST, "crash.axolotl-pm.org") .
				", a service PocketMine-Fenix does not run. Set it to false unless you mean to share crash dumps with that host.");
		}
	}

	/**
	 * After the core commands are registered.
	 */
	public static function onCommandMapReady(Server $server) : void{
		FenixCommands::register($server);
	}

	public static function onWorldProvidersReady(Server $server, WorldProviderManager $providerManager) : void{
		JavaWorldFormats::register($providerManager, $server->getConfigGroup()->getPropertyBool(JavaWorldFormats::CONFIG_EXPERIMENTAL_IMPORT, false));
	}

	public static function createUpdateChecker(Server $server) : UpdateChecker{
		return new GitHubUpdateChecker($server);
	}

	/**
	 * After the network transports were started (worlds and plugins are loaded by then).
	 */
	public static function onNetworkStarted(Server $server) : void{
		NetherNetCheck::warnIfUnavailable($server);
		StartupBanner::logReadySummary($server, microtime(true) - $server->getStartTime());
	}

	/**
	 * After the crash dump of a server that is going down has been written to disk.
	 */
	public static function onCrashDumpWritten(Server $server, CrashDumpData $data) : void{
		PluginCrashNotice::log($server, $data);
	}

	public static function onTick(Server $server) : void{
		DiagnosisSampler::tickRunning();
		ChunkMemoryGuard::tick($server);
		$updater = $server->getUpdater();
		if($updater instanceof GitHubUpdateChecker){
			$updater->tick();
		}
	}
}
