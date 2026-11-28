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
use function is_array;
use function is_string;

/**
 * PocketMine-Fenix: fetches the latest published release of this project from the GitHub Releases API, and reads
 * which release the installed phar contains (it may differ from the running one after /updatepm). All file and
 * network work happens in the worker.
 */
final class GitHubReleaseCheckTask extends AsyncTask{
	private const TLS_KEY_UPDATER = "updater";

	private string $error = "Unknown error";

	public function __construct(
		GitHubUpdateChecker $updater,
		private bool $includePrereleases,
		private string $installedPhar = "",
		private string $githubUrl = VersionInfo::GITHUB_URL,
		private ?ReleaseSource $source = null
	){
		$this->storeLocal(self::TLS_KEY_UPDATER, $updater);
	}

	public static function userAgent() : string{
		return VersionInfo::NAME . "/" . VersionInfo::VERSION()->getFullVersion(true);
	}

	public function onRun() : void{
		try{
			$http = ($this->source ?? new ReleaseSource())->createHttp(self::userAgent());
			$release = GitHubRelease::fetchLatest($http, $this->githubUrl, self::userAgent(), $this->includePrereleases);
			$installed = $this->installedPhar !== "" ? (new PendingUpdate($this->installedPhar))->installedRelease() : null;
			$this->setResult(["release" => $release, "installed" => $installed]);
		}catch(UpdateException $e){
			$this->error = $e->getMessage();
		}catch(\ErrorException $e){
			//PocketMine turns PHP warnings from file operations into ErrorException
			$this->error = UpdateException::fromIoError($e)->getMessage();
		}
	}

	public function onCompletion() : void{
		/** @var GitHubUpdateChecker $updater */
		$updater = $this->fetchLocal(self::TLS_KEY_UPDATER);
		$result = $this->hasResult() ? $this->getResult() : null;
		if(is_array($result) && ($result["release"] ?? null) instanceof GitHubRelease){
			$installed = $result["installed"] ?? null;
			$updater->onReleaseFetched($result["release"], is_string($installed) ? $installed : null);
		}else{
			$updater->checkUpdateError($this->error);
		}
	}

	public function onError() : void{
		/** @var GitHubUpdateChecker $updater */
		$updater = $this->fetchLocal(self::TLS_KEY_UPDATER);
		$updater->checkUpdateError("the update check task crashed");
	}
}
