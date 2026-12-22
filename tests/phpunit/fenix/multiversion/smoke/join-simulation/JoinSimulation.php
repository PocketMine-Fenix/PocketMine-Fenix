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

/**
 * Script plugin for join-simulation-test.php: one simulated client for every protocol the server accepts joins, plays
 * for a few seconds (see client/PlayerScript.php), and the result is written to result.json in the plugin's data
 * folder before the server shuts down.
 *
 * @name FenixJoinSimulation
 * @main fenixtest\joinsim\JoinSimulation
 * @version 1.0.0
 * @api 5.0.0
 */

namespace fenixtest\joinsim;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\Utils;
use function count;
use function file_put_contents;
use function is_int;
use function json_encode;
use function microtime;
use function openssl_pkey_new;
use function preg_match;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

require_once __DIR__ . "/client/SimulatedClient.php";
require_once __DIR__ . "/client/PlayerScript.php";

final class JoinSimulation extends PluginBase{
	private const TICKS_BETWEEN_JOINS = 2;
	private const TIME_LIMIT_SECONDS = 180;
	/** how long every client is still watched after the last one finished, for late disconnects */
	private const TICKS_AFTER_LAST_FINISHED = 100;

	/**
	 * Protocols no client announces: the server switches to them at login, from the client's game version.
	 * Session protocol => announced protocol. See LoginPacketHandler::handleLogin().
	 */
	private const SWITCHED_AT_LOGIN = [
		ProtocolInfo::PROTOCOL_1_26_40 => ProtocolInfo::PROTOCOL_1_26_44,
	];

	/** @var PlayerScript[] */
	private array $players = [];
	private int $ticks = 0;
	private int $joined = 0;
	private int $ticksAllFinished = 0;
	private float $deadline = 0;

	protected function onEnable() : void{
		$key = openssl_pkey_new(["ec" => ["curve_name" => "secp384r1"]]);
		if($key === false){
			throw new \RuntimeException("Could not create the login key");
		}

		$versions = [];
		foreach(Utils::stringifyKeys((new \ReflectionClass(ProtocolInfo::class))->getConstants()) as $constant => $value){
			if(is_int($value) && preg_match('/^PROTOCOL_(\d+)_(\d+)_(\d+)$/', $constant, $m) === 1){
				$versions[$value] = "$m[1].$m[2].$m[3]";
			}
		}
		$protocols = [];
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocol){
			$protocols[$protocol] = $protocol;
		}
		foreach(self::SWITCHED_AT_LOGIN as $protocol => $announced){
			$protocols[$protocol] = $announced;
		}
		foreach(Utils::promoteKeys($protocols) as $protocol => $announced){
			$protocol = (int) $protocol;
			$client = new SimulatedClient($announced, $protocol, $versions[$protocol], "Sim$protocol", $key);
			$this->players[] = new PlayerScript($client, count($this->players));
		}

		$this->deadline = microtime(true) + self::TIME_LIMIT_SECONDS;
		$this->getScheduler()->scheduleDelayedRepeatingTask(new ClosureTask($this->tick(...)), 1, 1);
	}

	private function tick() : void{
		if($this->ticks++ % self::TICKS_BETWEEN_JOINS === 0 && $this->joined < count($this->players)){
			$client = $this->players[$this->joined]->client;
			try{
				$client->connect($this->getServer(), 40000 + $this->joined);
			}catch(\Throwable $e){
				$client->fail("could not connect", $e->getMessage());
			}
			$this->joined++;
		}

		$finished = 0;
		foreach($this->players as $player){
			try{
				$player->tick();
			}catch(\Throwable $e){
				$this->getLogger()->logException($e);
				$player->client->fail("simulation error", $e->getMessage());
			}
			if($player->isFinished()){
				$finished++;
			}
		}

		if($finished === count($this->players)){
			$this->ticksAllFinished++;
		}
		if($this->ticksAllFinished > self::TICKS_AFTER_LAST_FINISHED || microtime(true) > $this->deadline){
			$this->finish();
		}
	}

	private function finish() : void{
		$results = [];
		foreach($this->players as $player){
			$client = $player->client;
			if(!$client->spawnStatusReceived){
				$client->fail("no spawn status");
			}
			if(!$player->isFinished()){
				$client->fail("did not finish", "within " . self::TIME_LIMIT_SECONDS . " seconds");
			}
			if(!$client->isConnected()){
				$client->fail("disconnected", "no longer connected at the end");
			}
			$results[] = ["protocol" => $client->protocol, "version" => $client->gameVersion, "failures" => $client->getFailures()];
		}
		file_put_contents($this->getDataFolder() . "result.json", json_encode($results, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
		$this->getServer()->shutdown();
	}
}
