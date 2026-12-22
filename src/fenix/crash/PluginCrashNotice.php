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

namespace pocketmine\fenix\crash;

use pocketmine\crash\CrashDump;
use pocketmine\crash\CrashDumpData;
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\Server;
use pocketmine\utils\Filesystem;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;

/**
 * PocketMine-Fenix: after the crash dump of an error that comes from a plugin, says in the server's language which
 * plugin it was, what failed and what to do. A crash that does not involve a plugin adds nothing.
 */
final class PluginCrashNotice{

	private function __construct(){
		//NOOP
	}

	public static function log(Server $server, CrashDumpData $data) : void{
		try{
			foreach(self::lines($data, new FenixLanguage($server->getLanguage()->getLang())) as $line){
				$server->getLogger()->emergency($line);
			}
		}catch(\Throwable){
			//a failure to explain the crash must not get in the way of reporting it
		}
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function lines(CrashDumpData $data, FenixLanguage $lang) : array{
		if($data->plugin_involvement === CrashDump::PLUGIN_INVOLVEMENT_NONE){
			return [];
		}
		$message = $data->error["message"] ?? null;
		$file = $data->error["file"] ?? null;
		$line = $data->error["line"] ?? null;
		if(!is_string($message) || !is_string($file) || !is_int($line)){
			return [];
		}
		if(preg_match('/^(?:Allowed memory size of|Out of memory \()/', $message) === 1){
			//the plugin only made the last allocation; what filled the memory may be something else
			return [];
		}
		$plugin = $data->plugin !== "" ? $data->plugin : self::pluginFromPaths([$file, ...$data->trace]);
		if($plugin === null){
			return [];
		}
		//direct: the failing line is the plugin's own; indirect: the plugin was only further up the call stack
		$title = $data->plugin_involvement === CrashDump::PLUGIN_INVOLVEMENT_DIRECT ? "title" : "titleIndirect";
		return [
			$lang->get("pocketmine.fenix.crash.plugin.$title", ["plugin" => $plugin]),
			$lang->get("pocketmine.fenix.crash.plugin.error", ["error" => $message]),
			$lang->get("pocketmine.fenix.crash.plugin.where", ["file" => $file, "line" => $line]),
			$lang->get("pocketmine.fenix.crash.plugin.action", ["plugin" => $plugin])
		];
	}

	/**
	 * A plugin that crashes while it is being loaded is not in the plugin list yet, so the crash dump has no name for
	 * it: take the name of its file or folder in the plugins folder. Can go if CrashDump starts naming such plugins.
	 *
	 * @param string[] $entries the failing file, then the printed stack frames
	 */
	private static function pluginFromPaths(array $entries) : ?string{
		$pattern = '~^(?:#\d+ )?' . preg_quote(Filesystem::CLEAN_PATH_PLUGINS_PREFIX, '~') . '/(.+?)(?:/|\(\d*\): |$)~';
		foreach($entries as $entry){
			if(preg_match($pattern, $entry, $matches) === 1){
				return $matches[1];
			}
		}
		return null;
	}
}
