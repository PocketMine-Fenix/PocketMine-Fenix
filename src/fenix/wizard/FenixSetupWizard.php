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

namespace pocketmine\fenix\wizard;

use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\fenix\performance\Messages;
use pocketmine\fenix\performance\PerformanceProfiles;
use pocketmine\fenix\performance\ProfileDecision;
use pocketmine\fenix\performance\ProfileOverlay;
use pocketmine\lang\KnownTranslationFactory as l10n;
use pocketmine\lang\Language;
use pocketmine\lang\LanguageNotFoundException;
use pocketmine\lang\Translatable;
use pocketmine\player\GameMode;
use pocketmine\Server;
use pocketmine\ServerProperties;
use pocketmine\utils\Config;
use pocketmine\utils\Internet;
use pocketmine\utils\InternetException;
use pocketmine\utils\Terminal;
use pocketmine\utils\TextFormat;
use pocketmine\utils\Utils;
use pocketmine\VersionInfo;
use Symfony\Component\Filesystem\Path;
use function count;
use function ctype_digit;
use function fgets;
use function implode;
use function is_resource;
use function preg_match;
use function sleep;
use function str_pad;
use function stream_isatty;
use function strlen;
use function strtolower;
use function trim;
use const STDIN;

/**
 * First-run set-up wizard used by PocketMine-Fenix. It writes the same files as the upstream {@link \pocketmine\wizard\SetupWizard}
 * (server.properties and ops.txt), with clearer wording, input validation and colours.
 *
 * Wording comes from resources/fenix-translations/ (English and Spanish). For other languages the upstream
 * translation of the equivalent question is used when one exists, so nobody loses the wizard in their language.
 *
 * Can be disabled with --no-wizard.
 *
 * @internal
 */
final class FenixSetupWizard{
	/**
	 * Answer of the "what is this server for?" question => performance profile. 0 (the default) means "not sure /
	 * skip" and selects nothing.
	 */
	public const PROFILE_ANSWERS = [1 => "survival", 2 => "minigames", 3 => "lobby", 4 => "low-resources"];

	private Language $lang;
	private FenixLanguage $fenix;
	private int $port = Server::DEFAULT_PORT_IPV4;
	/** @var resource */
	private mixed $input;
	private bool $interactive;
	/** @phpstan-var \Closure() : (string|false) */
	private \Closure $publicIpLookup;

	/**
	 * @param resource|null $input              where answers are read from (default STDIN; tests pass a memory stream)
	 * @param bool|null     $lowResourceMachine overrides the machine check (tests); null = check this machine
	 * @param string        $langCode           language of the questions until the user picks one in run()
	 * @param bool|null     $interactive        whether a person types the answers; null = an injected stream counts as
	 *                                          interactive, STDIN only when it is a terminal
	 * @phpstan-param (\Closure() : (string|false))|null $publicIpLookup looks up the public IP (default Internet::getIP(); tests pass a fake)
	 */
	public function __construct(
		private string $dataPath,
		mixed $input = null,
		private ?bool $lowResourceMachine = null,
		string $langCode = FenixLanguage::FALLBACK_LANGUAGE,
		?\Closure $publicIpLookup = null,
		?bool $interactive = null
	){
		$this->input = is_resource($input) ? $input : STDIN;
		$this->interactive = $interactive ?? (is_resource($input) || stream_isatty(STDIN));
		$this->fenix = new FenixLanguage($langCode);
		$this->publicIpLookup = $publicIpLookup ?? fn() : string|false => Internet::getIP();
	}

	public function run() : bool{
		$this->title($this->t("pocketmine.fenix.wizard.title", ["software" => VersionInfo::NAME]));

		try{
			$langs = Language::getLanguageList();
		}catch(LanguageNotFoundException $e){
			$this->warn("No language files found, please use provided builds or clone the repository recursively.");
			return false;
		}

		//the language is not known yet, so this one prompt is bilingual
		$this->info($this->fenix->get("pocketmine.fenix.wizard.chooseLanguage") . " / " . (new FenixLanguage("spa"))->get("pocketmine.fenix.wizard.chooseLanguage"));
		foreach(Utils::stringifyKeys($langs) as $short => $native){
			$this->writeLine("   " . TextFormat::AQUA . str_pad($short, 5) . TextFormat::RESET . $native);
		}

		do{
			$lang = strtolower($this->ask($this->fenix->get("pocketmine.fenix.wizard.language"), "eng"));
			if(!isset($langs[$lang])){
				$this->warn($this->fenix->get("pocketmine.fenix.wizard.unknownLanguage"));
				$lang = null;
			}
		}while($lang === null);

		$this->lang = new Language($lang);
		$this->fenix = new FenixLanguage($lang);

		$this->info($this->t("pocketmine.fenix.wizard.languageSelected", [], l10n::language_has_been_selected()));

		if(!$this->showLicense()){
			return false;
		}

		//This has to happen here to prevent user avoiding agreeing to license
		$config = new Config(Path::join($this->dataPath, "server.properties"), Config::PROPERTIES);
		$config->set(ServerProperties::LANGUAGE, $lang);
		$config->save();

		if($this->askYesNo($this->t("pocketmine.fenix.wizard.skip", [], l10n::skip_installer()), false)){
			$this->printIpDetails();
			return true;
		}

		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.intro", [], l10n::default_values_info()));
		$this->info($this->t("pocketmine.fenix.wizard.editLater", [], l10n::server_properties()));
		$this->writeLine();

		$this->askBaseConfig($config);
		$this->askUserFiles($config);
		$this->askNetworkFunctions($config);
		$config->save();

		//after saving: the profile is written to server.properties on disk the same way "/perf profile" does it
		$this->askPerformanceProfile();

		$this->printIpDetails();

		$this->endWizard();

		return true;
	}

	/**
	 * Translates a Fenix string, falling back to the upstream translation of the same text when the chosen language
	 * has no Fenix translation yet.
	 *
	 * @param string[]|int[] $params
	 * @phpstan-param array<string, string|int> $params
	 */
	private function t(string $key, array $params = [], ?Translatable $upstream = null) : string{
		if($upstream !== null && isset($this->lang) && !$this->fenix->hasOwn($key)){
			return $this->lang->translate($upstream);
		}
		return $this->fenix->get($key, $params);
	}

	private function showLicense() : bool{
		$this->writeLine();
		$this->title($this->t("pocketmine.fenix.wizard.welcome", ["software" => VersionInfo::NAME]));
		$this->info($this->t("pocketmine.fenix.wizard.licenseIntro", ["software" => VersionInfo::NAME]));
		$this->info($this->t("pocketmine.fenix.wizard.licenseLink"));
		$this->writeLine();
		if(!$this->askYesNo($this->t("pocketmine.fenix.wizard.acceptLicense", [], l10n::accept_license()), false)){
			$this->warn($this->t("pocketmine.fenix.wizard.licenseRejected", ["software" => VersionInfo::NAME], l10n::you_have_to_accept_the_license(VersionInfo::NAME)));
			sleep(5);

			return false;
		}

		return true;
	}

	private function askBaseConfig(Config $config) : void{
		$config->set(ServerProperties::MOTD, $this->ask($this->t("pocketmine.fenix.wizard.serverName", [], l10n::name_your_server()), Server::DEFAULT_SERVER_NAME));

		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.portHint", [], l10n::port_warning()));
		$config->set(ServerProperties::SERVER_PORT_IPV4, $this->port = $this->askInt($this->t("pocketmine.fenix.wizard.portV4", [], l10n::server_port_v4()), Server::DEFAULT_PORT_IPV4, 1, 65535));
		$config->set(ServerProperties::SERVER_PORT_IPV6, $this->askInt($this->t("pocketmine.fenix.wizard.portV6", [], l10n::server_port_v6()), Server::DEFAULT_PORT_IPV6, 1, 65535));

		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.gamemodeHint", [], l10n::gamemode_info()));
		$gamemode = match($this->askInt($this->t("pocketmine.fenix.wizard.gamemode", [], l10n::default_gamemode()), 0, 0, 1)){
			1 => GameMode::CREATIVE,
			default => GameMode::SURVIVAL,
		};
		//TODO: this probably shouldn't use the enum name directly
		$config->set(ServerProperties::GAME_MODE, $gamemode->name);

		$config->set(ServerProperties::MAX_PLAYERS, $this->askInt($this->t("pocketmine.fenix.wizard.maxPlayers", [], l10n::max_players()), Server::DEFAULT_MAX_PLAYERS, 1, 1000));
		$config->set(ServerProperties::VIEW_DISTANCE, $this->askInt($this->t("pocketmine.fenix.wizard.viewDistance", [], l10n::view_distance()), Server::DEFAULT_MAX_VIEW_DISTANCE, 2, 64));
	}

	private function askUserFiles(Config $config) : void{
		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.opHint", [], l10n::op_info()));
		$op = strtolower($this->ask($this->t("pocketmine.fenix.wizard.op", [], l10n::op_who()), ""));
		if($op === ""){
			$this->info($this->t("pocketmine.fenix.wizard.opLater", [], l10n::op_warning()));
		}else{
			$ops = new Config(Path::join($this->dataPath, "ops.txt"), Config::ENUM);
			$ops->set($op, true);
			$ops->save();
		}

		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.whitelistHint", [], l10n::whitelist_info()));
		if($this->askYesNo($this->t("pocketmine.fenix.wizard.whitelist", [], l10n::whitelist_enable()), false)){
			$this->info($this->t("pocketmine.fenix.wizard.whitelistLater", [], l10n::whitelist_warning()));
			$config->set(ServerProperties::WHITELIST, true);
		}else{
			$config->set(ServerProperties::WHITELIST, false);
		}
	}

	private function askNetworkFunctions(Config $config) : void{
		$this->writeLine();
		$this->info($this->t("pocketmine.fenix.wizard.queryHint", [], l10n::query_warning1()));
		if($this->fenix->hasOwn("pocketmine.fenix.wizard.query")){
			$enable = $this->askYesNo($this->fenix->get("pocketmine.fenix.wizard.query"), true);
		}else{
			//upstream asks the opposite question ("disable Query?")
			$enable = !$this->askYesNo($this->lang->translate(l10n::query_disable()), false);
		}
		$config->set(ServerProperties::ENABLE_QUERY, $enable);
	}

	/**
	 * Prints the addresses players use to join. The public IP is only looked up (a request to api.ipify.org or one of
	 * Internet::getIP()'s fallbacks) when the operator says yes on a terminal; the default is no, and when nobody is
	 * typing the question is not asked at all. The LAN address is read locally (no packet is sent).
	 *
	 * @internal public so the step can be tested on its own
	 */
	public function printIpDetails() : void{
		$port = (string) $this->port;
		$this->writeLine();

		$unknown = $this->t("pocketmine.fenix.wizard.unknown");
		$externalIP = false;
		//nobody can answer when stdin is not a terminal (piped input, a panel console): do not ask, treat it as "no"
		if($this->interactive && $this->askYesNo($this->fenix->get("pocketmine.fenix.wizard.publicIpAsk"), false)){
			$this->info($this->t("pocketmine.fenix.wizard.ipLookup", [], l10n::ip_get()));
			$externalIP = ($this->publicIpLookup)();
			if($externalIP === false){
				$externalIP = $unknown;
			}
		}
		try{
			$internalIP = Internet::getInternalIP();
		}catch(InternetException $e){
			$internalIP = $unknown;
		}

		if($this->fenix->hasOwn("pocketmine.fenix.wizard.lanAddress")){
			$this->info($this->fenix->get("pocketmine.fenix.wizard.lanAddress", ["ip" => TextFormat::AQUA . $internalIP . TextFormat::RESET, "port" => $port]));
			if($externalIP !== false){
				$this->info($this->fenix->get("pocketmine.fenix.wizard.internetAddress", [
					"publicIp" => TextFormat::AQUA . $externalIP . TextFormat::RESET,
					"port" => $port,
					"lanIp" => $internalIP
				]));
			}else{
				$this->info($this->fenix->get("pocketmine.fenix.wizard.internetAddressNotLookedUp", [
					"port" => $port,
					"lanIp" => $internalIP
				]));
			}
			Terminal::write(TextFormat::GREEN . "[?] " . TextFormat::RESET . $this->fenix->get("pocketmine.fenix.wizard.pressEnter") . " ");
			$this->readLine();
		}else{
			$this->warn($this->lang->translate(l10n::ip_warning($externalIP !== false ? $externalIP : $unknown, $internalIP)));
			$this->warn($this->lang->translate(l10n::ip_confirm()));
			$this->readLine();
		}
	}

	private function endWizard() : void{
		$this->writeLine();
		$this->title($this->t("pocketmine.fenix.wizard.done", [], l10n::you_have_finished()));
		$this->info($this->t("pocketmine.fenix.wizard.plugins", [], l10n::pocketmine_plugins()));
		$this->info($this->t("pocketmine.fenix.wizard.starting", ["software" => VersionInfo::NAME], l10n::pocketmine_will_start(VersionInfo::NAME)));
		$this->writeLine();

		sleep(2);
	}

	private function writeLine(string $line = "") : void{
		Terminal::writeLine($line);
	}

	/**
	 * The profile for an answer of the "what is this server for?" question, null for "not sure / skip".
	 *
	 * On a small machine (PerformanceProfiles::isLowResourceMachine(): at most 2 cores, or at most 2 GB when known)
	 * the open-world answer gets low-resources instead of survival: survival only lowers the view distance there, and
	 * "/perf check" suggests low-resources (or lobby/minigames when nothing must grow) for such machines, never
	 * survival. Crops still grow with low-resources.
	 */
	public static function profileForAnswer(int $answer, bool $lowResourceMachine) : ?string{
		$profile = self::PROFILE_ANSWERS[$answer] ?? null;
		if($profile === "survival" && $lowResourceMachine){
			return "low-resources";
		}
		return $profile;
	}

	/**
	 * Optional step: asks in plain words what the server is for and selects the matching performance profile in the
	 * server.properties on disk with PerformanceProfiles::selectInFile(), exactly like "/perf profile". The default
	 * answer ("not sure / skip") changes nothing. Returns the selected profile, or null.
	 *
	 * @internal public so the step can be tested on its own
	 */
	public function askPerformanceProfile() : ?string{
		$lowMachine = $this->lowResourceMachine ?? PerformanceProfiles::isLowResourceMachine();
		$this->writeLine();
		$this->info($this->fenix->get("pocketmine.fenix.wizard.profileHint"));
		foreach([1 => "profileOpenWorld", 2 => "profileMinigames", 3 => "profileLobby", 4 => "profileSmall", 0 => "profileSkip"] as $answer => $key){
			$this->writeLine("   " . TextFormat::AQUA . $answer . TextFormat::RESET . "  " . $this->fenix->get("pocketmine.fenix.wizard.$key"));
		}
		if($lowMachine){
			$this->info($this->fenix->get("pocketmine.fenix.wizard.profileSmallMachine"));
		}

		$profile = self::profileForAnswer($this->askInt($this->fenix->get("pocketmine.fenix.wizard.profile"), 0, 0, 4), $lowMachine);
		if($profile === null){
			$this->info($this->fenix->get("pocketmine.fenix.wizard.profileSkipped"));
			return null;
		}
		try{
			PerformanceProfiles::selectInFile(Path::join($this->dataPath, "server.properties"), $profile);
		}catch(\InvalidArgumentException | \RuntimeException $e){
			$this->warn($this->fenix->get("pocketmine.fenix.wizard.profileFailed", ["error" => $e->getMessage()]));
			return null;
		}
		foreach(self::describeChoice($this->dataPath, $profile, $this->fenix) as $line){
			$this->info($line);
		}
		return $profile;
	}

	/**
	 * One or two lines about a selected profile: what it is for, and what it changes in this server's files (from
	 * ProfileOverlay::preview(), so values the owner set by hand are reported as kept).
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function describeChoice(string $dataPath, string $profileName, FenixLanguage $fenix) : array{
		$profile = PerformanceProfiles::get($profileName);
		if($profile === null){
			return [];
		}
		$lang = Messages::langFromCode($fenix->getLangCode());
		$changed = [];
		$kept = [];
		foreach(ProfileOverlay::preview($dataPath, $profileName)->getDecisions() as $decision){
			$setting = $decision->getSetting();
			if($decision->isApplied()){
				$changed[] = $setting->getKey() . " " . $setting->getDisplayValue();
			}elseif($decision->getStatus() === ProfileDecision::KEPT){
				$kept[] = $setting->getKey();
			}
		}
		$second = $fenix->get("pocketmine.fenix.wizard.profileChanges", ["changes" => count($changed) > 0 ? implode(", ", $changed) : "-"]);
		if(count($kept) > 0){
			$second .= " " . $fenix->get("pocketmine.fenix.wizard.profileKept", ["settings" => implode(", ", $kept)]);
		}
		return [
			$fenix->get("pocketmine.fenix.wizard.profileSelected", ["profile" => TextFormat::AQUA . $profileName . TextFormat::RESET, "description" => $profile->getDescription($lang)]),
			$second,
		];
	}

	private function readLine() : string{
		return trim((string) fgets($this->input));
	}

	private function title(string $message) : void{
		$this->writeLine(TextFormat::GOLD . TextFormat::BOLD . "== " . $message . " ==");
	}

	private function info(string $message) : void{
		$this->writeLine(TextFormat::AQUA . "[*] " . TextFormat::RESET . $message);
	}

	private function warn(string $message) : void{
		$this->writeLine(TextFormat::YELLOW . "[!] " . $message);
	}

	private function ask(string $message, string $default) : string{
		$prompt = TextFormat::GREEN . "[?] " . TextFormat::RESET . $message;
		if($default !== ""){
			$prompt .= TextFormat::GRAY . " (" . $default . ")" . TextFormat::RESET;
		}
		Terminal::write($prompt . ": ");

		$input = $this->readLine();

		return $input === "" ? $default : $input;
	}

	private function askYesNo(string $message, bool $default) : bool{
		$prompt = TextFormat::GREEN . "[?] " . TextFormat::RESET . $message . TextFormat::GRAY . " (" . $this->fenix->get($default ? "pocketmine.fenix.wizard.yesNoDefaultYes" : "pocketmine.fenix.wizard.yesNoDefaultNo") . ")" . TextFormat::RESET . ": ";
		Terminal::write($prompt);
		$input = strtolower($this->readLine());
		if($input === ""){
			return $default;
		}
		//accept "s", "si" and "sí" too, since most users of this wizard answer in Spanish. A Windows console in an
		//OEM code page sends "í" as a single non-UTF-8 byte (0xA1 in CP850), so any "s" + one non-ASCII character counts.
		if($input === "y" || $input === "yes" || $input === "s" || $input === "si" || $input === "sí"){
			return true;
		}
		return strlen($input) >= 2 && strlen($input) <= 3 && $input[0] === "s" && preg_match('/^s[\x80-\xff]+$/', $input) === 1;
	}

	private function askInt(string $message, int $default, int $min, int $max) : int{
		while(true){
			$input = $this->ask($message, (string) $default);
			if(ctype_digit($input) && (int) $input >= $min && (int) $input <= $max){
				return (int) $input;
			}
			$this->warn($this->fenix->get("pocketmine.fenix.wizard.invalidNumber", ["min" => $min, "max" => $max]));
		}
	}
}
