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

use pocketmine\scheduler\AsyncTask;
use pocketmine\VersionInfo;

/**
 * PocketMine-Fenix: fetches the latest published release of this project from the GitHub Releases API.
 */
final class GitHubReleaseCheckTask extends AsyncTask{
	private const TLS_KEY_UPDATER = "updater";

	private string $error = "Unknown error";

	public function __construct(
		GitHubUpdateChecker $updater,
		private bool $includePrereleases
	){
		$this->storeLocal(self::TLS_KEY_UPDATER, $updater);
	}

	public static function userAgent() : string{
		return VersionInfo::NAME . "/" . VersionInfo::VERSION()->getFullVersion(true);
	}

	public function onRun() : void{
		try{
			$this->setResult(GitHubRelease::fetchLatest(new CurlReleaseHttp(self::userAgent()), VersionInfo::GITHUB_URL, self::userAgent(), $this->includePrereleases));
		}catch(UpdateException $e){
			$this->error = $e->getMessage();
		}
	}

	public function onCompletion() : void{
		/** @var GitHubUpdateChecker $updater */
		$updater = $this->fetchLocal(self::TLS_KEY_UPDATER);
		$result = $this->hasResult() ? $this->getResult() : null;
		if($result instanceof GitHubRelease){
			$updater->onReleaseFetched($result);
		}else{
			$updater->checkUpdateError($this->error);
		}
	}
}
