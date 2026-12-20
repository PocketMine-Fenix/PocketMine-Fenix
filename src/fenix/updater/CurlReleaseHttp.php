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

use function constant;
use function curl_error;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function defined;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function in_array;
use function ini_get;
use function is_file;
use function is_int;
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

	/** @phpstan-var non-empty-string */
	private string $userAgent;

	/**
	 * @throws UpdateException if the user agent is empty (every caller of the updater already handles UpdateException)
	 */
	public function __construct(string $userAgent){
		if($userAgent === ""){
			throw new UpdateException("The user agent must not be empty");
		}
		$this->userAgent = $userAgent;
	}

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

	/**
	 * The error for a final response other than 200. GitHub answers 403 or 429 when the API rate limit (60 requests
	 * per hour per IP address without an account, shared by every server and program behind that address) is used up.
	 */
	public static function statusError(int $status, string $url) : string{
		$host = parse_url($url, PHP_URL_HOST);
		$host = is_string($host) ? $host : "?";
		if(($status === 403 || $status === 429) && $host === "api.github.com"){
			return "GitHub refused the request (HTTP $status), most likely because of its rate limit: 60 requests per hour per IP address, shared with every other server or program on the same address. Try again in an hour";
		}
		return "HTTP $status from $host";
	}

	public function get(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : string{
		$body = "";
		$this->fetch($url, $headers, $timeoutSeconds, $maxBytes, static function(string $chunk) use (&$body) : void{
			$body .= $chunk;
		});
		return $body;
	}

	public function download(string $url, $handle, int $timeoutSeconds, int $maxBytes) : string{
		$hash = hash_init("sha256");
		$this->fetch($url, [], $timeoutSeconds, $maxBytes, static function(string $chunk) use ($handle, $hash) : void{
			if(fwrite($handle, $chunk) !== strlen($chunk)){
				throw new UpdateException("Could not write the download to disk (disk full?)");
			}
			hash_update($hash, $chunk);
		});
		return hash_final($hash);
	}

	/**
	 * Follows redirects by hand (every hop must pass checkUrl()) and passes the body of the final 200 response to
	 * $sink in chunks.
	 *
	 * @param string[] $headers
	 * @phpstan-param list<string> $headers
	 * @phpstan-param \Closure(string) : void $sink
	 * @throws UpdateException
	 */
	private function fetch(string $url, array $headers, int $timeoutSeconds, int $maxBytes, \Closure $sink) : void{
		for($redirects = 0; $redirects <= self::MAX_REDIRECTS; ++$redirects){
			self::checkUrl($url);
			[$status, $location] = $this->request($url, $headers, $timeoutSeconds, $maxBytes, $sink);
			if($status >= 300 && $status < 400){
				if($location === null){
					throw new UpdateException("Redirect without a location from $url");
				}
				$url = $location;
				continue;
			}
			if($status !== 200){
				throw new UpdateException(self::statusError($status, $url));
			}
			return;
		}
		throw new UpdateException("Too many redirects");
	}

	/**
	 * @param string[] $headers
	 * @phpstan-param list<string> $headers
	 * @phpstan-param \Closure(string) : void $sink
	 * @return array{int, string|null}
	 * @throws UpdateException
	 */
	private function request(string $url, array $headers, int $timeoutSeconds, int $maxBytes, \Closure $sink) : array{
		if($url === ""){
			throw new UpdateException("Refusing an empty update URL");
		}
		$ch = curl_init();
		if($ch === false){
			throw new UpdateException("Unable to create a curl handle");
		}
		$received = 0;
		$tooLarge = false;
		$sinkError = null;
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
			CURLOPT_WRITEFUNCTION => static function($ch, string $data) use (&$received, &$tooLarge, &$sinkError, $maxBytes, $sink) : int{
				//every body counts against the cap, also the ones that are thrown away (redirects, errors)
				$received += strlen($data);
				if($received > $maxBytes){
					$tooLarge = true;
					return 0; //aborts the transfer
				}
				//the status line has been parsed before any body arrives: only the final 200 response is kept
				if((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200){
					return strlen($data);
				}
				try{
					$sink($data);
				}catch(UpdateException $e){
					$sinkError = $e;
					return 0;
				}
				return strlen($data);
			},
		];
		$caInfo = ini_get("curl.cainfo");
		if($caInfo === false || $caInfo === ""){
			//CURLSSLOPT_NATIVE_CA only exists from PHP 8.2
			$nativeCa = PHP_OS_FAMILY === "Windows" && defined('CURLSSLOPT_NATIVE_CA') ? constant('CURLSSLOPT_NATIVE_CA') : null;
			if(is_int($nativeCa)){
				$options[CURLOPT_SSL_OPTIONS] = $nativeCa;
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
			if($sinkError !== null){
				throw $sinkError;
			}
			if($tooLarge){
				throw new UpdateException("Download is larger than $maxBytes bytes");
			}
			throw new UpdateException("Request to " . (parse_url($url, PHP_URL_HOST) ?? "?") . " failed: " . curl_error($ch) .
				" (if this is a certificate error, set curl.cainfo in php.ini to a CA bundle)");
		}
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		return [$status, is_string($location) && $location !== "" ? $location : null];
	}
}
