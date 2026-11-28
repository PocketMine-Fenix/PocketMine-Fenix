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

namespace pocketmine\fenix\network;

final class CapturingLogger extends \SimpleLogger{
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public array $warnings = [];
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public array $debug = [];
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public array $other = [];

	public function log($level, $message){
		match($level){
			\LogLevel::WARNING => $this->warnings[] = (string) $message,
			\LogLevel::DEBUG => $this->debug[] = (string) $message,
			default => $this->other[] = (string) $message
		};
	}

	public function logException(\Throwable $e, $trace = null){
		$this->other[] = "exception: " . $e->getMessage();
	}
}
