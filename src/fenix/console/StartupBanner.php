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

namespace pocketmine\fenix\console;

use pocketmine\fenix\FenixVersion;
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\fenix\network\AcceptedProtocols;
use pocketmine\fenix\network\SupportedVersions;
use pocketmine\network\mcpe\nethernet\NetherNetInterface;
use pocketmine\network\mcpe\raklib\RakLibInterface;
use pocketmine\Server;
use pocketmine\ServerProperties;
use pocketmine\utils\Internet;
use pocketmine\utils\InternetException;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use function array_slice;
use function count;
use function implode;
use function max;
use function mb_strlen;
use function number_format;
use function str_repeat;
use function str_starts_with;
use const PHP_EOL;

/**
 * Builds the startup banner and the "server is ready" summary shown on the console.
 *
 * Everything here is plain ASCII plus Minecraft formatting codes. The logger strips the formatting codes when the
 * terminal has no ANSI support (or --disable-ansi is used), so the output stays readable everywhere.
 *
 * @internal
 */
final class StartupBanner{
	private const ART = [
		" ___             _      ",
		"| __| ___  _ _  (_)__ __",
		"| _| / -_)| ' \\ | |\\ \\ /",
		"|_|  \\___||_||_||_|/_\\_\\",
	];
	private const ART_COLORS = [TextFormat::YELLOW, TextFormat::GOLD, TextFormat::GOLD, TextFormat::RED];

	private const INDENT = "  ";
	private const RULE_WIDTH = 64;
	/** Maximum number of world/plugin names listed before collapsing the rest into "+N more". */
	private const MAX_LISTED = 6;

	private function __construct(){
		//NOOP
	}

	/**
	 * Logs the banner. Purely cosmetic, so a failure here is only reported at debug level and never stops startup.
	 */
	public static function logBanner(\Logger $logger) : void{
		try{
			$logger->info(self::getBanner());
		}catch(\Throwable $e){
			$logger->debug("Could not show the startup banner: " . $e->getMessage());
		}
	}

	/**
	 * Logs the ready summary. Purely cosmetic, so a failure here is only reported at debug level and never stops startup.
	 */
	public static function logReadySummary(Server $server, float $startupSeconds) : void{
		try{
			$server->getLogger()->info(self::getReadySummary($server, $startupSeconds));
		}catch(\Throwable $e){
			$server->getLogger()->debug("Could not show the startup summary: " . $e->getMessage());
		}
	}

	/**
	 * Banner shown once, as soon as the logger is ready. It does not depend on the configured language, so it can be
	 * shown before the set-up wizard runs.
	 */
	public static function getBanner() : string{
		$release = FenixVersion::RELEASE . (FenixVersion::IS_DEVELOPMENT_BUILD ? " (development build)" : "");
		$versionColor = FenixVersion::IS_DEVELOPMENT_BUILD ? TextFormat::YELLOW : TextFormat::WHITE;
		$info = [
			TextFormat::BOLD . TextFormat::WHITE . VersionInfo::NAME . TextFormat::RESET . " " . $versionColor . $release . TextFormat::RESET,
			TextFormat::AQUA . "Minecraft: Bedrock Edition " . SupportedVersions::describeRange(SupportedVersions::getAllSupported()) . TextFormat::RESET,
			TextFormat::GRAY . "based on NetherGamesMC/PocketMine-MP " . VersionInfo::BASE_VERSION . TextFormat::RESET,
			TextFormat::GRAY . "LGPL-3.0  " . VersionInfo::GITHUB_URL . TextFormat::RESET,
		];

		$lines = [""];
		foreach(self::ART as $row => $art){
			$lines[] = self::INDENT . self::ART_COLORS[$row] . $art . TextFormat::RESET . "   " . $info[$row];
		}
		$lines[] = "";
		return implode(PHP_EOL, $lines);
	}

	/**
	 * Compact summary shown once the network is up (worlds and plugins loaded), just before the "Done" line.
	 */
	public static function getReadySummary(Server $server, float $startupSeconds) : string{
		$lang = new FenixLanguage($server->getLanguage()->getLang());

		/** @phpstan-var list<array{string, string}> $rows */
		$rows = [];

		$accepted = AcceptedProtocols::get();
		$rows[] = [
			$lang->get("pocketmine.fenix.ready.minecraft"),
			$lang->get("pocketmine.fenix.ready.minecraftValue", [
				"versions" => TextFormat::AQUA . SupportedVersions::describeRange($accepted) . TextFormat::RESET,
				"count" => count($accepted)
			])
		];

		$addresses = [TextFormat::AQUA . $server->getIp() . ":" . $server->getPort() . TextFormat::RESET . " (IPv4)"];
		if($server->getConfigGroup()->getConfigBool(ServerProperties::ENABLE_IPV6, true)){
			$addresses[] = TextFormat::AQUA . "[" . $server->getIpV6() . "]:" . $server->getPortV6() . TextFormat::RESET . " (IPv6)";
		}
		$rows[] = [$lang->get("pocketmine.fenix.ready.address"), implode(", ", $addresses)];

		$rows[] = [$lang->get("pocketmine.fenix.ready.transport"), self::describeTransports($server, $lang)];

		$lanIp = self::getLanIp($server);
		if($lanIp !== null){
			$rows[] = [
				$lang->get("pocketmine.fenix.ready.lan"),
				$lang->get("pocketmine.fenix.ready.lanValue", [
					"ip" => TextFormat::AQUA . $lanIp . TextFormat::RESET,
					"port" => $server->getPort()
				])
			];
		}

		$worldManager = $server->getWorldManager();
		$defaultWorld = $worldManager->getDefaultWorld();
		$worldNames = [];
		foreach($worldManager->getWorlds() as $world){
			$name = $world->getFolderName();
			$worldNames[] = $world === $defaultWorld ? $lang->get("pocketmine.fenix.ready.defaultWorld", ["world" => $name]) : $name;
		}
		$rows[] = [$lang->get("pocketmine.fenix.ready.worlds"), self::formatList($lang, $worldNames)];

		$pluginNames = [];
		foreach($server->getPluginManager()->getPlugins() as $plugin){
			if($plugin->isEnabled()){
				$pluginNames[] = $plugin->getName();
			}
		}
		$rows[] = [
			$lang->get("pocketmine.fenix.ready.plugins"),
			count($pluginNames) === 0 ?
				TextFormat::GRAY . $lang->get("pocketmine.fenix.ready.noPlugins") . TextFormat::RESET :
				self::formatList($lang, $pluginNames)
		];

		$labelWidth = 0;
		foreach($rows as [$label, ]){
			$labelWidth = max($labelWidth, mb_strlen($label));
		}

		$versionColor = FenixVersion::IS_DEVELOPMENT_BUILD ? TextFormat::YELLOW : TextFormat::GREEN;
		$rule = self::INDENT . TextFormat::DARK_GRAY . str_repeat("-", self::RULE_WIDTH) . TextFormat::RESET;

		$lines = [""];
		$lines[] = self::INDENT . TextFormat::GREEN . TextFormat::BOLD . $lang->get("pocketmine.fenix.ready.title", [
			"software" => VersionInfo::NAME,
			"version" => $versionColor . FenixVersion::RELEASE . TextFormat::GREEN . TextFormat::BOLD,
			"seconds" => number_format($startupSeconds, 2)
		]) . TextFormat::RESET;
		$lines[] = $rule;
		foreach($rows as [$label, $value]){
			$lines[] = self::INDENT . TextFormat::GRAY . $label . str_repeat(" ", $labelWidth - mb_strlen($label)) . TextFormat::RESET . "   " . $value;
		}
		$lines[] = $rule;
		$lines[] = self::INDENT . TextFormat::YELLOW . $lang->get("pocketmine.fenix.ready.hint") . TextFormat::RESET;
		$lines[] = "";

		return implode(PHP_EOL, $lines);
	}

	/**
	 * NetherNet is what current Minecraft clients use to join; RakNet only serves older ones.
	 */
	private static function describeTransports(Server $server, FenixLanguage $lang) : string{
		$netherNet = false;
		$rakNet = false;
		foreach($server->getNetwork()->getInterfaces() as $interface){
			if($interface instanceof NetherNetInterface){
				$netherNet = true;
			}elseif($interface instanceof RakLibInterface){
				$rakNet = true;
			}
		}
		$names = [];
		if($netherNet){
			$names[] = "NetherNet";
		}
		if($rakNet){
			$names[] = "RakNet";
		}
		$result = TextFormat::AQUA . (count($names) > 0 ? implode(" + ", $names) : "-") . TextFormat::RESET;
		if(!$netherNet){
			$result .= " " . TextFormat::RED . $lang->get("pocketmine.fenix.ready.noNetherNet") . TextFormat::RESET;
		}
		return $result;
	}

	/**
	 * @param string[] $names
	 * @phpstan-param list<string> $names
	 */
	private static function formatList(FenixLanguage $lang, array $names) : string{
		if(count($names) === 0){
			return "-";
		}
		$shown = array_slice($names, 0, self::MAX_LISTED);
		$result = implode(", ", $shown);
		if(count($names) > count($shown)){
			$result .= " " . TextFormat::GRAY . $lang->get("pocketmine.fenix.ready.more", ["count" => count($names) - count($shown)]) . TextFormat::RESET;
		}
		return $result;
	}

	/**
	 * Returns the address other devices on the local network should use, when the server listens on every interface.
	 * This only asks the operating system which local address it would route through; no packet is sent.
	 */
	private static function getLanIp(Server $server) : ?string{
		if($server->getIp() !== "0.0.0.0"){
			return null;
		}
		try{
			$ip = Internet::getInternalIP();
		}catch(InternetException){
			return null;
		}
		if($ip === "" || $ip === "0.0.0.0" || str_starts_with($ip, "127.")){
			return null;
		}
		return $ip;
	}
}
