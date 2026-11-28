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
 * PocketMine-Fenix: downloads and verifies a new release next to the installed phar in the background, so that
 * /updatepm can install it without downloading again.
 *
 * Only scalars are kept in properties: an AsyncTask is thread-safe and cannot hold ordinary objects.
 */
final class AutoUpdateDownloadTask extends AsyncTask{
	private const TLS_KEY_CHECKER = "checker";

	private string $error = "";
	/** Set when nothing was downloaded because the installed file already has this release or a newer one. */
	private string $installedRelease = "";

	public function __construct(
		GitHubUpdateChecker $checker,
		private string $tag,
		private string $pharUrl,
		private string $pharSha256,
		private string $installedPhar,
		private ?ReleaseSource $source = null
	){
		$this->storeLocal(self::TLS_KEY_CHECKER, $checker);
	}

	public static function forRelease(GitHubUpdateChecker $checker, GitHubRelease $release, string $installedPhar, ?ReleaseSource $source = null) : ?self{
		if($release->pharUrl === null || $release->pharSha256 === null){
			return null;
		}
		return new self($checker, $release->tag, $release->pharUrl, $release->pharSha256, $installedPhar, $source);
	}

	public function onRun() : void{
		try{
			$release = new GitHubRelease($this->tag, false, "", 0, "", $this->pharUrl, $this->pharSha256);
			$source = $this->source ?? new ReleaseSource();
			$this->installedRelease = (new PendingUpdate($this->installedPhar))->predownload($source->createDownloader($source->createHttp(GitHubReleaseCheckTask::userAgent())), $release) ?? "";
		}catch(UpdateException $e){
			$this->error = $e->getMessage();
		}catch(\ErrorException $e){
			//PocketMine turns PHP warnings from file operations into ErrorException
			$this->error = UpdateException::fromIoError($e)->getMessage();
		}
	}

	public function onCompletion() : void{
		/** @var GitHubUpdateChecker $checker */
		$checker = $this->fetchLocal(self::TLS_KEY_CHECKER);
		$checker->onPredownloadFinished($this->tag, $this->error !== "" ? $this->error : null, $this->installedRelease !== "" ? $this->installedRelease : null);
	}

	public function onError() : void{
		/** @var GitHubUpdateChecker $checker */
		$checker = $this->fetchLocal(self::TLS_KEY_CHECKER);
		$checker->onPredownloadFinished($this->tag, "the download task crashed");
	}
}
