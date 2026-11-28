<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix\updater;

use function fclose;
use function flock;
use function fopen;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * PocketMine-Fenix: one lock file per installed phar, shared by the background pre-download and /updatepm, so that
 * only one of them touches the pending and installed files at a time. The operating system releases the lock if the
 * process dies.
 */
final class UpdateLock{
	/**
	 * @param resource $handle
	 */
	private function __construct(
		private $handle
	){}

	public static function pathFor(string $installedPhar) : string{
		return $installedPhar . ".update.lock";
	}

	/**
	 * @throws UpdateException if another update operation holds the lock
	 */
	public static function acquire(string $installedPhar) : self{
		$handle = @fopen(self::pathFor($installedPhar), "c");
		if($handle === false){
			throw new UpdateException("Could not create the update lock file next to $installedPhar (check folder permissions)");
		}
		if(!flock($handle, LOCK_EX | LOCK_NB)){
			fclose($handle);
			throw new UpdateException("Another update download or install is in progress");
		}
		return new self($handle);
	}

	public function release() : void{
		flock($this->handle, LOCK_UN);
		fclose($this->handle);
	}

	/**
	 * Runs $operation while holding the lock.
	 *
	 * @phpstan-template T
	 * @phpstan-param \Closure() : T $operation
	 * @phpstan-return T
	 * @throws UpdateException
	 */
	public static function run(string $installedPhar, \Closure $operation) : mixed{
		$lock = self::acquire($installedPhar);
		try{
			return $operation();
		}finally{
			$lock->release();
		}
	}
}
