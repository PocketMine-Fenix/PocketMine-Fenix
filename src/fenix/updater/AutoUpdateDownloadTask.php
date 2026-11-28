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

/**
 * PocketMine-Fenix: silently downloads and verifies a new release next to the installed phar, so that /updatepm can
 * apply it without downloading again.
 */
final class AutoUpdateDownloadTask extends AsyncTask{
	private const TLS_KEY_LOGGER = "logger";

	private string $error = "";

	public function __construct(
		\Logger $logger,
		private GitHubRelease $release,
		private string $installedPhar
	){
		$this->storeLocal(self::TLS_KEY_LOGGER, $logger);
	}

	public function onRun() : void{
		try{
			$http = new CurlReleaseHttp(GitHubReleaseCheckTask::userAgent());
			(new PendingUpdate($this->installedPhar))->predownload(new ReleaseDownloader($http), $this->release);
		}catch(UpdateException $e){
			$this->error = $e->getMessage();
		}
	}

	public function onCompletion() : void{
		/** @var \Logger $logger */
		$logger = $this->fetchLocal(self::TLS_KEY_LOGGER);
		if($this->error !== ""){
			$logger->warning("Background download of release " . $this->release->tag . " failed: " . $this->error);
		}else{
			$logger->info("Release " . $this->release->tag . " was downloaded and verified; run /updatepm to install it.");
		}
	}
}
