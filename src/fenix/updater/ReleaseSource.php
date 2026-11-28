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

namespace pocketmine\fenix\updater;

use pmmp\thread\ThreadSafe;
use function is_a;

/**
 * PocketMine-Fenix: how the updater tasks reach releases. Thread-safe, so a task can carry it to its worker. The
 * default is GitHub over CurlReleaseHttp; tests pass another ReleaseHttp class (constructed with the user agent and
 * $config) to run the tasks end to end without the network.
 */
final class ReleaseSource extends ThreadSafe{

	/**
	 * @phpstan-param class-string<ReleaseHttp> $httpClass
	 */
	public function __construct(
		private string $httpClass = CurlReleaseHttp::class,
		private string $config = "",
		private int $minPharSize = ReleaseDownloader::MIN_PHAR_SIZE
	){
		if(!is_a($httpClass, ReleaseHttp::class, true)){
			throw new \InvalidArgumentException("$httpClass does not implement " . ReleaseHttp::class);
		}
	}

	public function createHttp(string $userAgent) : ReleaseHttp{
		if($this->httpClass === CurlReleaseHttp::class){
			return new CurlReleaseHttp($userAgent);
		}
		//test servers take the user agent and $config
		$http = (new \ReflectionClass($this->httpClass))->newInstance($userAgent, $this->config);
		if(!$http instanceof ReleaseHttp){
			throw new \LogicException($this->httpClass . " does not implement " . ReleaseHttp::class);
		}
		return $http;
	}

	public function createDownloader(ReleaseHttp $http) : ReleaseDownloader{
		return new ReleaseDownloader($http, $this->minPharSize);
	}
}
