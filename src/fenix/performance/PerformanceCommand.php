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

namespace pocketmine\fenix\performance;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\fenix\performance\diagnosis\DiagnosisReport;
use pocketmine\fenix\performance\diagnosis\DiagnosisSampler;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function count;
use function ctype_digit;
use function date;
use function explode;
use function file_put_contents;
use function implode;
use function in_array;
use function is_dir;
use function mkdir;
use function strtolower;
use function trim;
use const PHP_EOL;

/**
 * /performance (alias /perf): performance profiles and the built-in performance check.
 *
 *   /perf check [seconds]   measure for a while and print a plain-language report (also saved under timings/)
 *   /perf profiles          list the profiles
 *   /perf profile           show the active profile and what each setting does
 *   /perf profile <name>    select a profile (server.properties, applied at next start)
 *   /perf profile none      remove the selection
 */
final class PerformanceCommand extends Command{
	public const PERMISSION = "pocketmine.command.performance";

	public function __construct(){
		$lang = self::serverLang();
		parent::__construct("performance", Messages::get($lang, "cmd.description"), Messages::get($lang, "cmd.usage"), ["perf"]);
		$this->setPermission(self::PERMISSION);
	}

	private static function serverLang() : string{
		try{
			return Messages::langFromCode(Server::getInstance()->getLanguage()->getLang());
		}catch(\Throwable){
			return Messages::FALLBACK_LANG;
		}
	}

	private static function senderLang(CommandSender $sender) : string{
		return Messages::langFromCode($sender->getLanguage()->getLang());
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(!$this->testPermission($sender)){
			return true;
		}
		$lang = self::senderLang($sender);
		$sub = strtolower($args[0] ?? "");
		switch($sub){
			case "check":
			case "diagnose":
			case "report":
				$this->check($sender, $lang, $args[1] ?? null);
				break;
			case "profiles":
				$this->listProfiles($sender, $lang);
				break;
			case "profile":
				if(isset($args[1])){
					$this->selectProfile($sender, $lang, $args[1]);
				}else{
					$this->showProfile($sender, $lang);
				}
				break;
			default:
				$this->showProfileLine($sender, $lang);
				foreach(explode("\n", Messages::get($lang, "cmd.help"), 32) as $line){
					$sender->sendMessage(TextFormat::GRAY . $line);
				}
		}
		return true;
	}

	private function check(CommandSender $sender, string $lang, ?string $secondsArg) : void{
		$seconds = DiagnosisSampler::DEFAULT_SECONDS;
		if($secondsArg !== null){
			if(!ctype_digit($secondsArg) || (int) $secondsArg < DiagnosisSampler::MIN_SECONDS || (int) $secondsArg > DiagnosisSampler::MAX_SECONDS){
				$sender->sendMessage(TextFormat::RED . Messages::get($lang, "diag.badSeconds", (string) DiagnosisSampler::MIN_SECONDS, (string) DiagnosisSampler::MAX_SECONDS));
				return;
			}
			$seconds = (int) $secondsArg;
		}
		$server = $sender->getServer();
		$deliver = function(array $lines) use ($sender, $server) : void{
			$online = !($sender instanceof Player) || $sender->isOnline();
			foreach($lines as $line){
				if($online){
					$sender->sendMessage($line);
				}else{
					$server->getLogger()->info($line);
				}
			}
		};
		$started = DiagnosisSampler::begin($server, $seconds, function(DiagnosisReport $report) use ($sender, $lang, $server, $deliver) : void{
			$file = self::saveReport($server, $report);
			$lines = $report->render($lang);
			if($file !== null){
				$lines[] = TextFormat::GRAY . Messages::get($lang, "diag.saved", self::shownPath($file, $server->getDataPath(), $sender instanceof Player));
			}
			$deliver($lines);
		}, function(string $reason) use ($sender, $lang, $server, $deliver) : void{
			$known = Messages::has(Messages::FALLBACK_LANG, $reason);
			// the full reason (it may contain file paths) goes to the console only
			$server->getLogger()->warning($known ? Messages::get(self::serverLang(), $reason) : Messages::get(self::serverLang(), "diag.failed", $reason));
			$deliver([TextFormat::RED . ($known ? Messages::get($lang, $reason) : ($sender instanceof Player ? Messages::get($lang, "diag.failedSeeConsole") : Messages::get($lang, "diag.failed", $reason)))]);
		});
		if(!$started){
			$sender->sendMessage(TextFormat::RED . Messages::get($lang, "diag.running"));
			return;
		}
		$sender->sendMessage(TextFormat::YELLOW . Messages::get($lang, "diag.started", (string) $seconds));
	}

	/**
	 * Writes the detailed report (in the server language) to <data>/timings/performance_<date>.txt.
	 */
	public static function saveReport(Server $server, DiagnosisReport $report) : ?string{
		$dir = Path::join($server->getDataPath(), "timings");
		if(!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)){
			return null;
		}
		$file = Path::join($dir, "performance_" . date("Y-m-d_H.i.s") . ".txt");
		$lines = $report->render(self::serverLang(), true);
		return @file_put_contents($file, TextFormat::clean(implode(PHP_EOL, $lines)) . PHP_EOL) !== false ? $file : null;
	}

	private function listProfiles(CommandSender $sender, string $lang) : void{
		$sender->sendMessage(TextFormat::GOLD . Messages::get($lang, "cmd.profiles.header"));
		$active = ProfileOverlay::getActive()?->getProfile()?->getName();
		foreach(PerformanceProfiles::getAll() as $profile){
			$name = $profile->getName();
			$marker = $name === $active ? TextFormat::GREEN . "* " : "  ";
			$sender->sendMessage($marker . TextFormat::AQUA . $name . TextFormat::RESET . " - " . $profile->getDescription($lang));
		}
	}

	private function showProfileLine(CommandSender $sender, string $lang) : void{
		foreach(self::statusLines(ProfileOverlay::getActive(), self::selectedOnDisk($sender->getServer()), $lang) as $line){
			$sender->sendMessage($line);
		}
	}

	/**
	 * What /perf says about the profile: the active one, and what server.properties selects now if that differs.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function statusLines(?ProfileOverlay $overlay, ?string $onDisk, string $lang) : array{
		$lines = [];
		$profile = $overlay?->getProfile();
		if($profile === null){
			$lines[] = TextFormat::GOLD . Messages::get($lang, "cmd.profile.none");
		}else{
			$lines[] = TextFormat::GOLD . Messages::get($lang, "cmd.profile.current", $profile->getName(), $profile->getDescription($lang));
		}
		if($overlay !== null && $overlay->isSelectedOnCommandLine()){
			// --performance-profile wins over the file, so there is nothing "pending"
			$lines[] = TextFormat::GRAY . Messages::get($lang, "cmd.profile.fromCommandLine");
		}elseif($onDisk !== null && PerformanceProfiles::get($onDisk) === null){
			$lines[] = TextFormat::RED . Messages::get($lang, "cmd.profile.unknownOnDisk", $onDisk, implode(", ", array_keys(PerformanceProfiles::getAll())));
		}elseif($onDisk !== ($profile?->getName())){
			$lines[] = TextFormat::YELLOW . Messages::get($lang, "cmd.profile.pending", $onDisk ?? Messages::get($lang, "diag.profileNone"));
		}
		$keep = $overlay?->getKeepList() ?? [];
		if(count($keep) > 0){
			$lines[] = TextFormat::GRAY . Messages::get($lang, "cmd.profile.keepList", implode(", ", $keep));
		}
		return $lines;
	}

	/** Path of a saved report as shown to a sender: players see it relative to the server folder. */
	public static function shownPath(string $file, string $dataPath, bool $toPlayer) : string{
		return $toPlayer ? Path::makeRelative($file, $dataPath) : $file;
	}

	/**
	 * Selects a profile (null = none) for the server in $dataPath: changes only the performance-profile line of its
	 * server.properties and the running server's in-memory copy (without marking it changed). Returns the selection
	 * that was on disk before.
	 *
	 * @throws \InvalidArgumentException unknown profile
	 * @throws \RuntimeException         the file cannot be written
	 */
	public static function applySelection(string $dataPath, ?string $name) : ?string{
		$file = Path::join($dataPath, "server.properties");
		$before = ProfileSelectionFile::read($file);
		PerformanceProfiles::selectInFile($file, $name);
		ProfileOverlay::syncSelection($name === null || in_array(strtolower(trim($name)), ProfileOverlay::NONE, true) ? null : strtolower(trim($name)));
		return $before;
	}

	private static function propertiesFile(Server $server) : string{
		return Path::join($server->getDataPath(), "server.properties");
	}

	/** The selection as it is in the file now (it may have been changed since the server started). */
	private static function selectedOnDisk(Server $server) : ?string{
		return ProfileSelectionFile::read(self::propertiesFile($server));
	}

	private function showProfile(CommandSender $sender, string $lang) : void{
		$this->showProfileLine($sender, $lang);
		$selected = self::selectedOnDisk($sender->getServer());
		$overlay = $selected !== null && PerformanceProfiles::get($selected) !== null && $selected !== ProfileOverlay::getActive()?->getProfile()?->getName() ?
			ProfileOverlay::preview($sender->getServer()->getDataPath(), $selected) :
			ProfileOverlay::getActive();
		if($overlay === null || $overlay->getProfile() === null){
			return;
		}
		foreach(self::describeDecisions($overlay, $lang) as $line){
			$sender->sendMessage($line);
		}
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function describeDecisions(ProfileOverlay $overlay, string $lang) : array{
		$lines = [];
		foreach($overlay->getDecisions() as $decision){
			$setting = $decision->getSetting();
			$status = match($decision->getStatus()){
				ProfileDecision::APPLIED => TextFormat::GREEN . Messages::get($lang, "cmd.profile.applied"),
				ProfileDecision::KEPT => TextFormat::YELLOW . Messages::get($lang, "cmd.profile.kept", ProfileSetting::display($decision->getFileValue())),
				ProfileDecision::EXCLUDED => TextFormat::YELLOW . Messages::get($lang, "cmd.profile.excluded", ProfileSetting::display($decision->getFileValue())),
				default => TextFormat::YELLOW . Messages::get($lang, "cmd.profile.commandline"),
			};
			$value = ProfileKeys::isWorkersCap($setting->getFile(), $setting->getKey()) ?
				Messages::get($lang, "cmd.profile.cap", $setting->getDisplayValue(), ProfileSetting::display($decision->getEffectiveValue())) :
				$setting->getDisplayValue();
			$lines[] = TextFormat::AQUA . $setting->getFile() . " " . $setting->getKey() . " = " . $value . TextFormat::RESET . " (" . $status . TextFormat::RESET . ")";
			$lines[] = TextFormat::GRAY . "    " . $setting->getReason($lang);
		}
		return $lines;
	}

	private function selectProfile(CommandSender $sender, string $lang, string $name) : void{
		$name = strtolower(trim($name));
		$clear = in_array($name, ProfileOverlay::NONE, true);
		if(!$clear && PerformanceProfiles::get($name) === null){
			$sender->sendMessage(TextFormat::RED . Messages::get($lang, "cmd.profile.unknown", $name, implode(", ", array_keys(PerformanceProfiles::getAll()))));
			return;
		}
		$server = $sender->getServer();
		try{
			// only the performance-profile line changes on disk, and the server's in-memory copy follows
			$before = self::applySelection($server->getDataPath(), $clear ? null : $name);
		}catch(\RuntimeException $e){
			$server->getLogger()->warning(Messages::get(self::serverLang(), "cmd.profile.writeFailed", $e->getMessage()));
			$sender->sendMessage(TextFormat::RED . Messages::get($lang, "cmd.profile.writeFailed", $sender instanceof Player ? Messages::get($lang, "diag.seeConsole") : $e->getMessage()));
			return;
		}
		// audit trail: operators and the console log see who changed it
		$serverLang = self::serverLang();
		Command::broadcastCommandMessage($sender, Messages::get($serverLang, "cmd.profile.changed", $before ?? Messages::get($serverLang, "diag.profileNone"), $clear ? Messages::get($serverLang, "diag.profileNone") : $name));
		if($clear){
			$sender->sendMessage(TextFormat::GREEN . Messages::get($lang, "cmd.profile.cleared"));
			return;
		}
		$sender->sendMessage(TextFormat::GREEN . Messages::get($lang, "cmd.profile.set", $name));
		foreach(self::describeDecisions(ProfileOverlay::preview($sender->getServer()->getDataPath(), $name), $lang) as $line){
			$sender->sendMessage($line);
		}
	}
}
