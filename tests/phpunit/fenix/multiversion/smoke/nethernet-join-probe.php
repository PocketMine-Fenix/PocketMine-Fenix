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

/**
 * NetherNet join probe: joins a running server the way a Bedrock client does over HTTP signaling
 * (POST /v1/join/<network id> with an SDP offer, then both data channels over WebRTC) and reports how long each step
 * took, so join reliability can be measured without the game. It stops once both data channels are open; it does
 * not log in.
 *
 * Usage (from the repository root, with a PHP binary that has ext-webrtc):
 *   php tests/phpunit/fenix/multiversion/smoke/nethernet-join-probe.php [--host=127.0.0.1] [--port=19132]
 *       [--attempts=10] [--wait=10] [--pause=1] [--bind=IP] [--delay-answer=S] [--verbose]
 *
 *   --wait          seconds to wait for both data channels after the answer arrived (default 10)
 *   --delay-answer  apply the server's answer this many seconds late, as a slow client would; with more than the
 *                   server's data channel timeout (5 s) the server gives up, which shows how a failed join is logged
 *   --verbose       print the ICE candidates of both sides
 *
 * The server must accept the probe's self-signed identity, which it does unless a plugin verifies tokens.
 * Exit code 0 when every attempt opened both data channels, 1 otherwise.
 */

namespace pocketmine\fenix\smoke\nethernet_join_probe;

use pmmp\webrtc\DataChannelOptions;
use pmmp\webrtc\GatheringState;
use pmmp\webrtc\PeerConnection;
use pmmp\webrtc\PeerConnectionOptions;
use pocketmine\nethernet\identity\SelfSignedIdentityProvider;
use pocketmine\nethernet\identity\ServerIdentity;
use pocketmine\nethernet\protocol\Reliability;
use pocketmine\nethernet\sdp\SessionDescription;
use function array_slice;
use function dirname;
use function explode;
use function extension_loaded;
use function fclose;
use function fwrite;
use function getopt;
use function implode;
use function is_string;
use function microtime;
use function preg_match;
use function preg_match_all;
use function random_int;
use function str_contains;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function trim;
use function usleep;
use const PHP_EOL;
use const PHP_INT_MAX;

require_once dirname(__DIR__, 5) . "/vendor/autoload.php";

/**
 * @phpstan-return array{int, string} status code (0 when there was no HTTP response) and body or error
 */
function post(string $host, int $port, string $path, string $body) : array{
	$socket = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 5);
	if($socket === false){
		return [0, "connect failed: $errstr"];
	}
	stream_set_timeout($socket, 20);
	fwrite($socket, "POST $path HTTP/1.1\r\nHost: $host:$port\r\nContent-Type: application/sdp\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
	$response = stream_get_contents($socket);
	fclose($socket);
	if($response === false || !str_contains($response, "\r\n\r\n")){
		return [0, "no response"];
	}
	[$head, $payload] = explode("\r\n\r\n", $response, 2);
	return [preg_match('/^HTTP\/1\.\d (\d{3})/', $head, $m) === 1 ? (int) $m[1] : 0, $payload];
}

/**
 * @return string[] "<address> <port> typ <type>" of each candidate
 * @phpstan-return list<string>
 */
function candidates(string $sdp) : array{
	preg_match_all('/^a=candidate:(.*)$/m', $sdp, $m);
	$result = [];
	foreach($m[1] as $candidate){
		$result[] = implode(" ", array_slice(explode(" ", trim($candidate), 9), 4, 4));
	}
	return $result;
}

function option(string $name, string $default) : string{
	$options = getopt("", ["host:", "port:", "attempts:", "wait:", "pause:", "bind:", "delay-answer:", "verbose"]);
	$value = $options[$name] ?? $default;
	return is_string($value) ? $value : $default;
}

if(!extension_loaded("webrtc")){
	echo "This PHP binary has no ext-webrtc (use the axolotl-pm/PHP-Binaries build)" . PHP_EOL;
	exit(1);
}

$host = option("host", "127.0.0.1");
$port = (int) option("port", "19132");
$attempts = (int) option("attempts", "10");
$wait = (float) option("wait", "10");
$pause = (float) option("pause", "1");
$bind = option("bind", "");
$delayAnswer = (float) option("delay-answer", "0");
$verbose = isset(getopt("", ["verbose"])["verbose"]);

$identity = new SelfSignedIdentityProvider(ServerIdentity::generate(), "nethernet-join-probe");

$succeeded = 0;
for($i = 1; $i <= $attempts; $i++){
	$options = PeerConnectionOptions::create()->setIceTcpEnabled(false);
	if($bind !== ""){
		$options->setBindAddress($bind);
	}
	$client = new PeerConnection($options);
	$reliable = $client->createDataChannel(Reliability::RELIABLE->getChannelLabel());
	$unreliable = $client->createDataChannel(Reliability::UNRELIABLE->getChannelLabel(), DataChannelOptions::create()->setUnordered(true)->setMaxRetransmits(0));

	$start = microtime(true);
	while($client->getGatheringState() !== GatheringState::COMPLETE && microtime(true) - $start < 15){
		usleep(10_000);
	}
	$offer = $client->getLocalDescription();
	if($offer === null){
		echo "#$i FAIL the client gathered no offer" . PHP_EOL;
		$client->close();
		continue;
	}
	$sdp = SessionDescription::parse($offer);
	$offer = $sdp->withIdentity($identity->issue($sdp->getFingerprint())->encode())->toString();

	$posted = microtime(true);
	[$status, $answer] = post($host, $port, "/v1/join/" . random_int(1, PHP_INT_MAX), $offer);
	$answered = microtime(true);
	$answerMs = (int) (($answered - $posted) * 1000);
	if($status !== 200){
		echo "#$i FAIL HTTP $status " . trim($answer) . PHP_EOL;
		$client->close();
		usleep((int) ($pause * 1_000_000));
		continue;
	}
	if($verbose){
		echo "#$i client candidates: " . implode(" | ", candidates($offer)) . PHP_EOL;
		echo "#$i server candidates: " . implode(" | ", candidates($answer)) . PHP_EOL;
	}
	if($delayAnswer > 0){
		usleep((int) ($delayAnswer * 1_000_000));
	}
	$client->setRemoteAnswer($answer);

	$open = false;
	while(microtime(true) - $answered < $delayAnswer + $wait){
		$client->pollDataChannels();
		if($reliable->isOpen() && $unreliable->isOpen()){
			$open = true;
			break;
		}
		usleep(5_000);
	}
	$openMs = (int) ((microtime(true) - $answered) * 1000);
	if($open){
		$succeeded++;
		echo "#$i OK   answer after $answerMs ms, both data channels open $openMs ms after the answer" . PHP_EOL;
		usleep(500_000); //let the server take the channels over before closing
	}else{
		echo "#$i FAIL answer after $answerMs ms, data channels not open $openMs ms after the answer (peer connection " . $client->getState()->name . ")" . PHP_EOL;
	}
	$client->close();
	usleep((int) ($pause * 1_000_000));
}

echo "RESULT $succeeded/$attempts joins opened both data channels" . PHP_EOL;
exit($succeeded === $attempts && $attempts > 0 ? 0 : 1);
