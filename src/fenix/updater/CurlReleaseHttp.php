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

use function curl_error;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function defined;
use function in_array;
use function ini_get;
use function is_file;
use function is_string;
use function parse_url;
use function strlen;
use function strtolower;
use const CURLINFO_REDIRECT_URL;
use const CURLINFO_RESPONSE_CODE;
use const CURLOPT_CAINFO;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_FOLLOWLOCATION;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_PROTOCOLS;
use const CURLOPT_REDIR_PROTOCOLS;
use const CURLOPT_SSL_OPTIONS;
use const CURLOPT_SSL_VERIFYHOST;
use const CURLOPT_SSL_VERIFYPEER;
use const CURLOPT_TIMEOUT;
use const CURLOPT_URL;
use const CURLOPT_USERAGENT;
use const CURLOPT_WRITEFUNCTION;
use const CURLPROTO_HTTPS;
use const CURLSSLOPT_NATIVE_CA;
use const PHP_OS_FAMILY;
use const PHP_URL_HOST;

/**
 * PocketMine-Fenix: the updater's own curl client. Unlike pocketmine\utils\Internet it verifies TLS certificates,
 * speaks HTTPS only and follows redirects manually so that every hop must be one of the GitHub hosts that serve
 * releases.
 */
final class CurlReleaseHttp implements ReleaseHttp{
	/** Hosts serving the GitHub Releases API, release pages and release asset downloads. */
	public const ALLOWED_HOSTS = [
		"api.github.com",
		"github.com",
		"objects.githubusercontent.com",
		"release-assets.githubusercontent.com",
	];
	private const MAX_REDIRECTS = 5;

	/** System CA bundles tried when PHP has no curl.cainfo configured (Linux/BSD/macOS). */
	private const CA_BUNDLES = [
		"/etc/ssl/certs/ca-certificates.crt",
		"/etc/pki/tls/certs/ca-bundle.crt",
		"/etc/ssl/ca-bundle.pem",
		"/etc/ssl/cert.pem",
		"/usr/local/etc/openssl/cert.pem",
	];

	public function __construct(
		private string $userAgent
	){}

	/**
	 * @throws UpdateException if the URL is not HTTPS on an allowed host
	 */
	public static function checkUrl(string $url) : void{
		$parts = parse_url($url);
		if($parts === false || !isset($parts["scheme"], $parts["host"]) || strtolower($parts["scheme"]) !== "https"){
			throw new UpdateException("Refusing non-HTTPS update URL");
		}
		if(isset($parts["user"]) || isset($parts["pass"]) || (isset($parts["port"]) && $parts["port"] !== 443)){
			throw new UpdateException("Refusing update URL with credentials or a custom port");
		}
		$host = strtolower($parts["host"]);
		if(!in_array($host, self::ALLOWED_HOSTS, true)){
			throw new UpdateException("Refusing update download from untrusted host $host");
		}
	}

	public function get(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : string{
		for($redirects = 0; $redirects <= self::MAX_REDIRECTS; ++$redirects){
			self::checkUrl($url);
			[$status, $body, $location] = $this->request($url, $headers, $timeoutSeconds, $maxBytes);
			if($status >= 300 && $status < 400){
				if($location === null){
					throw new UpdateException("Redirect without a location from $url");
				}
				$url = $location;
				continue;
			}
			if($status !== 200){
				throw new UpdateException("HTTP $status from " . (parse_url($url, PHP_URL_HOST) ?? "?"));
			}
			return $body;
		}
		throw new UpdateException("Too many redirects");
	}

	/**
	 * @param string[] $headers
	 * @phpstan-param list<string> $headers
	 * @return array{int, string, string|null}
	 */
	private function request(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : array{
		$ch = curl_init();
		if($ch === false){
			throw new UpdateException("Unable to create a curl handle");
		}
		$body = "";
		$tooLarge = false;
		$options = [
			CURLOPT_URL => $url,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => $timeoutSeconds,
			CURLOPT_USERAGENT => $this->userAgent,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEFUNCTION => static function($ch, string $data) use (&$body, &$tooLarge, $maxBytes) : int{
				if(strlen($body) + strlen($data) > $maxBytes){
					$tooLarge = true;
					return 0; //aborts the transfer
				}
				$body .= $data;
				return strlen($data);
			},
		];
		$caInfo = ini_get("curl.cainfo");
		if($caInfo === false || $caInfo === ""){
			if(PHP_OS_FAMILY === "Windows" && defined('CURLSSLOPT_NATIVE_CA')){
				$options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
			}else{
				foreach(self::CA_BUNDLES as $bundle){
					if(is_file($bundle)){
						$options[CURLOPT_CAINFO] = $bundle;
						break;
					}
				}
			}
		}
		curl_setopt_array($ch, $options);
		if(curl_exec($ch) === false){
			if($tooLarge){
				throw new UpdateException("Download is larger than $maxBytes bytes");
			}
			throw new UpdateException("Request to " . (parse_url($url, PHP_URL_HOST) ?? "?") . " failed: " . curl_error($ch) .
				" (if this is a certificate error, set curl.cainfo in php.ini to a CA bundle)");
		}
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		return [$status, $body, is_string($location) && $location !== "" ? $location : null];
	}
}
