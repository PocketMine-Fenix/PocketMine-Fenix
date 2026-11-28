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

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\updater\UpdateInfo;
use pocketmine\VersionInfo;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_match;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtotime;
use function substr;
use const PHP_VERSION;

/**
 * PocketMine-Fenix: one published GitHub release of this project, as returned by the GitHub Releases API.
 */
final class GitHubRelease{
	/** The only release asset the updater installs. */
	public const PHAR_ASSET_NAME = "PocketMine-Fenix.phar";
	/** Release tags are plain X.Y.Z (see FenixVersion::RELEASE). */
	public const TAG_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+$/';

	public function __construct(
		public readonly string $tag,
		public readonly bool $prerelease,
		public readonly string $htmlUrl,
		public readonly int $publishedAt,
		public readonly string $body,
		public readonly ?string $pharUrl,
		public readonly ?string $pharSha256
	){}

	public static function latestApiUrl(string $githubUrl) : string{
		return str_replace("https://github.com/", "https://api.github.com/repos/", $githubUrl) . "/releases/latest";
	}

	public static function listApiUrl(string $githubUrl) : string{
		return str_replace("https://github.com/", "https://api.github.com/repos/", $githubUrl) . "/releases?per_page=20";
	}

	/**
	 * Fetches the newest published release. With $includePrereleases (preferred-channel other than stable) the newest
	 * release of any kind is used, because /releases/latest never returns prereleases.
	 *
	 * @throws UpdateException
	 */
	public static function fetchLatest(ReleaseHttp $http, string $githubUrl, string $userAgent, bool $includePrereleases = false) : self{
		$headers = [
			"Accept: application/vnd.github+json",
			"X-GitHub-Api-Version: 2022-11-28",
			"User-Agent: $userAgent",
		];
		if(!$includePrereleases){
			return self::fromApiResponse($http->get(self::latestApiUrl($githubUrl), $headers, 15, 2 * 1024 * 1024));
		}
		$list = json_decode($http->get(self::listApiUrl($githubUrl), $headers, 15, 8 * 1024 * 1024), true);
		if(!is_array($list)){
			throw new UpdateException("Invalid response from the GitHub Releases API");
		}
		foreach($list as $entry){
			if(!is_array($entry) || ($entry["draft"] ?? false) === true){
				continue;
			}
			try{
				return self::fromApiData($entry);
			}catch(UpdateException){
				continue; //e.g. a tag that is not X.Y.Z: skip it and look at the next release
			}
		}
		throw new UpdateException("No usable published releases found");
	}

	/**
	 * @throws UpdateException
	 */
	public static function fromApiResponse(string $json) : self{
		$data = json_decode($json, true);
		if(!is_array($data)){
			throw new UpdateException("Invalid response from the GitHub Releases API");
		}
		return self::fromApiData($data);
	}

	/**
	 * @param mixed[] $data one release object of the GitHub Releases API
	 * @throws UpdateException
	 */
	public static function fromApiData(array $data) : self{
		if(!isset($data["tag_name"]) || !is_string($data["tag_name"])){
			throw new UpdateException("Invalid response from the GitHub Releases API");
		}
		$tag = ltrim($data["tag_name"], "v");
		if(preg_match(self::TAG_PATTERN, $tag) !== 1){
			throw new UpdateException("Unexpected release tag \"$tag\"");
		}

		$pharUrl = null;
		$pharSha256 = null;
		$assets = $data["assets"] ?? null;
		foreach(is_array($assets) ? $assets : [] as $asset){
			if(!is_array($asset) || ($asset["name"] ?? null) !== self::PHAR_ASSET_NAME || !is_string($asset["browser_download_url"] ?? null)){
				continue;
			}
			$pharUrl = $asset["browser_download_url"];
			$digest = $asset["digest"] ?? null;
			if(is_string($digest) && str_starts_with($digest, "sha256:")){
				$hex = strtolower(substr($digest, 7));
				if(preg_match('/^[0-9a-f]{64}$/', $hex) === 1){
					$pharSha256 = $hex;
				}
			}
			break;
		}

		$publishedAt = 0;
		if(is_string($data["published_at"] ?? null)){
			$time = strtotime($data["published_at"]);
			$publishedAt = $time === false ? 0 : $time;
		}

		return new self(
			$tag,
			is_bool($data["prerelease"] ?? null) ? $data["prerelease"] : false,
			is_string($data["html_url"] ?? null) ? $data["html_url"] : VersionInfo::GITHUB_URL . "/releases",
			$publishedAt,
			is_string($data["body"] ?? null) ? $data["body"] : "",
			$pharUrl,
			$pharSha256
		);
	}

	/**
	 * Converts the release to the upstream UpdateInfo model used by UpdateChecker and UpdateNotifyEvent.
	 */
	public function toUpdateInfo() : UpdateInfo{
		$info = new UpdateInfo();
		$info->php_version = PHP_VERSION;
		$info->base_version = $this->tag;
		$info->is_dev = false;
		$info->channel = $this->prerelease ? "beta" : "stable";
		$info->git_commit = "";
		$info->mcpe_version = ProtocolInfo::MINECRAFT_VERSION_NETWORK;
		$info->build = 0;
		$info->date = $this->publishedAt;
		$info->details_url = $this->htmlUrl;
		$info->download_url = $this->pharUrl ?? "";
		$info->source_url = VersionInfo::GITHUB_URL;
		return $info;
	}
}
