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

use pocketmine\scheduler\AsyncTask;
use pocketmine\VersionInfo;

/**
 * PocketMine-Fenix: fetches the latest published release of this project from the GitHub Releases API.
 */
final class GitHubReleaseCheckTask extends AsyncTask{
	private const TLS_KEY_UPDATER = "updater";

	private string $error = "Unknown error";

	public function __construct(GitHubUpdateChecker $updater){
		$this->storeLocal(self::TLS_KEY_UPDATER, $updater);
	}

	public static function userAgent() : string{
		return VersionInfo::NAME . "/" . VersionInfo::VERSION()->getFullVersion(true);
	}

	public function onRun() : void{
		try{
			$this->setResult(GitHubRelease::fetchLatest(new CurlReleaseHttp(self::userAgent()), VersionInfo::GITHUB_URL, self::userAgent()));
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
