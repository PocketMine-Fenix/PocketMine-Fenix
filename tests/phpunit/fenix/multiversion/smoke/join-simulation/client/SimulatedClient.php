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

namespace fenixtest\joinsim;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\block\VanillaBlocks;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\JwtUtils;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\PacketSender;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\ModalFormRequestPacket;
use pocketmine\network\mcpe\protocol\ModalFormResponsePacket;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\Packet;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\protocol\types\login\clientdata\ClientData;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use pocketmine\network\mcpe\protocol\types\ServerTelemetryData;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\format\PalettedBlockArray;
use Ramsey\Uuid\Uuid;
use function array_fill_keys;
use function base64_encode;
use function chr;
use function get_class;
use function implode;
use function json_encode;
use function ord;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr;
use function time;
use const JSON_THROW_ON_ERROR;

/**
 * The client side of one simulated player. There is no network: it is the PacketSender of a real NetworkSession, so it
 * receives exactly the bytes a transport would send, and hands its own packets to NetworkSession::handleEncoded().
 * It logs in without Xbox authentication and encryption, and decodes every packet with its own protocol.
 */
final class SimulatedClient implements PacketSender{
	private ?NetworkSession $session = null;
	/** @var string[] */
	private array $inbox = [];
	/** @var int[] */
	private array $ackReceipts = [];
	private bool $compressed = false;
	private bool $loggedIn = false;

	/** @var string[] what went wrong => details of the first time it happened */
	private array $failures = [];

	public bool $spawnStatusReceived = false;
	public int $chunksReceived = 0;
	/** @var int[] "x:y:z" => block runtime ID of the latest UpdateBlockPacket for that position */
	public array $blockUpdates = [];
	/** @var string[] message and parameters of every TextPacket */
	public array $texts = [];
	/** @var true[] user names of the players it was shown */
	public array $seenPlayers = [];

	/**
	 * @param int $announcedProtocol what the client sends before login
	 * @param int $protocol          what the session uses from login on; almost always the same
	 */
	public function __construct(
		private int $announcedProtocol,
		public readonly int $protocol,
		public readonly string $gameVersion,
		public readonly string $name,
		private \OpenSSLAsymmetricKey $key
	){}

	public function connect(Server $server, int $port) : void{
		$typeConverter = TypeConverter::getInstance();
		$broadcaster = $server->getPacketBroadcaster(ProtocolInfo::CURRENT_PROTOCOL);
		$this->session = new NetworkSession(
			$server,
			$server->getNetwork()->getSessionManager(),
			PacketPool::getInstance(),
			$this,
			$broadcaster,
			$server->getEntityEventBroadcaster($broadcaster, $typeConverter),
			ZlibCompressor::getInstance(),
			$typeConverter,
			"127.0.0.1",
			$port
		);
		$this->sendPacket(RequestNetworkSettingsPacket::create($this->announcedProtocol));
	}

	public function getPlayer() : ?Player{
		return $this->session?->getPlayer();
	}

	public function isConnected() : bool{
		return $this->session?->isConnected() === true;
	}

	/**
	 * Whether it connected and has been disconnected since.
	 */
	public function isGone() : bool{
		return $this->session !== null && !$this->session->isConnected();
	}

	/**
	 * @return string[]
	 */
	public function getFailures() : array{
		return $this->failures;
	}

	public function fail(string $failure, string $details = "") : void{
		$this->failures[$failure] ??= $details;
	}

	public function send(string $payload, bool $immediate, ?int $receiptId) : void{
		//only queued here: answering while the server is still sending would re-enter the session
		$this->inbox[] = $payload;
		if($receiptId !== null){
			$this->ackReceipts[] = $receiptId;
		}
	}

	public function close(string $reason = "unknown reason") : void{
		//NOOP: the session passes no reason here, the DisconnectPacket has it
	}

	/**
	 * Reads what the server sent since the last call and answers what a game would answer by itself.
	 */
	public function tick() : void{
		$inbox = $this->inbox;
		$this->inbox = [];
		foreach($inbox as $payload){
			try{
				foreach(PacketBatch::decodeRaw(new ByteBufferReader($this->decompress($payload))) as $buffer){
					$this->receive($buffer);
				}
			}catch(\Throwable $e){
				$this->fail("unreadable packet batch", self::describe($e));
			}
		}

		$receipts = $this->ackReceipts;
		$this->ackReceipts = [];
		foreach($receipts as $receiptId){
			$this->session?->handleAckReceipt($receiptId);
		}
	}

	private function protocolNow() : int{
		return $this->loggedIn ? $this->protocol : $this->announcedProtocol;
	}

	private function decompress(string $payload) : string{
		if(!$this->compressed){
			return $payload;
		}
		if($this->protocolNow() >= ProtocolInfo::PROTOCOL_1_20_60){
			$algorithm = ord($payload[0]);
			$payload = substr($payload, 1);
			if($algorithm === CompressionAlgorithm::NONE->value){
				return $payload;
			}
		}
		return ZlibCompressor::getInstance()->decompress($payload);
	}

	private function compress(string $payload) : string{
		if(!$this->compressed){
			return $payload;
		}
		if($this->protocolNow() >= ProtocolInfo::PROTOCOL_1_20_60){
			return chr(CompressionAlgorithm::NONE->value) . $payload;
		}
		return ZlibCompressor::getInstance()->compress($payload);
	}

	private function receive(string $buffer) : void{
		$packet = PacketPool::getInstance()->getPacket($buffer);
		if($packet === null){
			$this->fail("unknown packet");
			return;
		}

		if($packet instanceof StartGamePacket){
			//the library passes this property by reference before it has a value, and so could decode nothing after it
			//(see KnownPacketBugs.php)
			$packet->serverTelemetryData = new ServerTelemetryData("", "", "", "");
		}

		$decoded = false;
		try{
			$in = new ByteBufferReader($buffer);
			$packet->decode($in, $this->protocolNow());
			if($in->getUnreadLength() > 0){
				$this->fail("decode " . $packet->getName(), $in->getUnreadLength() . " bytes left unread");
			}else{
				$decoded = true;
			}
		}catch(\Throwable $e){
			$this->fail("decode " . $packet->getName(), self::describe($e));
		}

		//go on joining even if it did not decode, so that one broken packet does not hide the rest
		$this->answerJoin($packet);
		if($decoded){
			$this->handle($packet);
		}
	}

	/**
	 * The answers that need nothing from inside the packet.
	 */
	private function answerJoin(Packet $packet) : void{
		if($packet instanceof NetworkSettingsPacket){
			$this->compressed = true;
			$this->login();
		}elseif($packet instanceof ResourcePacksInfoPacket){
			$this->sendPacket(ResourcePackClientResponsePacket::create(ResourcePackClientResponseStatus::HAVE_ALL_PACKS, []));
		}elseif($packet instanceof ResourcePackStackPacket){
			$this->sendPacket(ResourcePackClientResponsePacket::create(ResourcePackClientResponseStatus::COMPLETED, []));
		}elseif($packet instanceof StartGamePacket){
			$this->sendPacket(RequestChunkRadiusPacket::create(4, 4));
		}
	}

	private function handle(Packet $packet) : void{
		if($packet instanceof PlayStatusPacket && $packet->status === PlayStatusPacket::PLAYER_SPAWN){
			$this->spawnStatusReceived = true;
			$player = $this->getPlayer();
			if($player !== null){
				$this->sendPacket(SetLocalPlayerAsInitializedPacket::create($player->getId()));
			}
		}elseif($packet instanceof LevelChunkPacket){
			$this->chunksReceived++;
			try{
				$this->readChunk($packet);
			}catch(\Throwable $e){
				$this->fail("chunk contents", self::describe($e));
			}
		}elseif($packet instanceof UpdateBlockPacket){
			$position = $packet->blockPosition;
			$this->blockUpdates[$position->getX() . ":" . $position->getY() . ":" . $position->getZ()] = $packet->blockRuntimeId;
		}elseif($packet instanceof TextPacket){
			$this->texts[] = $packet->message . " " . implode(" ", $packet->parameters);
		}elseif($packet instanceof AddPlayerPacket){
			$this->seenPlayers[$packet->username] = true;
		}elseif($packet instanceof ModalFormRequestPacket){
			//press the first button
			$this->sendPacket(ModalFormResponsePacket::response($packet->formId, "0"));
		}elseif($packet instanceof DisconnectPacket){
			$this->fail("disconnected", (string) $packet->message);
		}
	}

	/**
	 * Reads the payload of a chunk the way a game has to, and throws if it cannot: the packet carries it as an opaque
	 * string, so nothing else notices. The format is the one of ChunkSerializer.
	 */
	private function readChunk(LevelChunkPacket $packet) : void{
		$payload = $packet->getExtraPayload();
		$in = new ByteBufferReader($payload);

		$blocks = [];
		for($i = 0; $i < $packet->getSubChunkCount(); ++$i){
			$version = Byte::readUnsigned($in);
			if($version !== 8){
				throw new \UnexpectedValueException("unknown subchunk version $version");
			}
			for($layers = Byte::readUnsigned($in); $layers > 0; --$layers){
				$blocks += array_fill_keys(self::readPalette($in), true);
			}
		}
		//one biome palette for every subchunk of the dimension, filled or not
		[$minY, $maxY] = ChunkSerializer::getDimensionChunkBounds(DimensionIds::OVERWORLD);
		for($y = $minY; $y <= $maxY; ++$y){
			self::readPalette($in);
		}
		$in->readByteArray(Byte::readUnsigned($in)); //border blocks

		//block entities, up to the end of the payload
		$offset = $in->getOffset();
		$nbt = new NetworkNbtSerializer();
		while($offset < strlen($payload)){
			$nbt->read($payload, $offset)->mustGetCompoundTag();
		}

		//the flat ground, in this protocol's block IDs
		$translator = TypeConverter::getInstance($this->protocol)->getBlockTranslator();
		foreach([VanillaBlocks::BEDROCK(), VanillaBlocks::GRASS()] as $block){
			$runtimeId = $translator->internalIdToNetworkId($block->getStateId());
			if(!isset($blocks[$runtimeId])){
				throw new \UnexpectedValueException("no " . $block->getName() . " (block $runtimeId) in the chunk");
			}
		}
	}

	/**
	 * @return int[]
	 */
	private static function readPalette(ByteBufferReader $in) : array{
		$bitsPerBlock = Byte::readUnsigned($in) >> 1;
		$in->readByteArray(PalettedBlockArray::getExpectedWordArraySize($bitsPerBlock));
		$count = $bitsPerBlock === 0 ? 1 : VarInt::readSignedInt($in);
		if($count < 1 || $count > 4096){
			throw new \UnexpectedValueException("palette of $count entries");
		}
		$palette = [];
		for($i = 0; $i < $count; ++$i){
			$palette[] = VarInt::readSignedInt($in);
		}
		return $palette;
	}

	public function sendPacket(ServerboundPacket $packet) : void{
		try{
			$out = new ByteBufferWriter();
			$packet->encode($out, $this->protocolNow());
			$batch = new ByteBufferWriter();
			PacketBatch::encodeRaw($batch, [$out->getData()]);
			$payload = $this->compress($batch->getData());
		}catch(\Throwable $e){
			$this->fail("client encode " . $packet->getName(), self::describe($e));
			return;
		}
		if($packet instanceof LoginPacket){
			//the server settles the session's protocol while handling the login, so answers are read with it
			$this->loggedIn = true;
		}
		try{
			$this->session?->handleEncoded($payload);
		}catch(\Throwable $e){
			$this->fail("server rejected " . $packet->getName(), self::describe($e));
		}
		if($packet instanceof LoginPacket && $this->session?->getProtocolId() !== $this->protocol){
			$this->fail("session protocol", "the server uses protocol " . $this->session?->getProtocolId() . " for this client");
		}
	}

	private function login() : void{
		$publicKey = base64_encode(JwtUtils::emitDerPublicKey($this->key));
		$header = ["alg" => "ES384", "x5u" => $publicKey];
		$uuid = Uuid::uuid4()->toString();
		$validity = ["nbf" => time() - 60, "iat" => time(), "exp" => time() + 3600];

		//each protocol sends the identity in its own shape, see LoginPacketHandler::handleLogin()
		$chain = json_encode(["chain" => [JwtUtils::create($header, $validity + [
			"identityPublicKey" => $publicKey,
			"extraData" => ["displayName" => $this->name, "identity" => $uuid, "XUID" => "", "titleId" => "896928775", "sandboxId" => "RETAIL"]
		], $this->key)]], JSON_THROW_ON_ERROR);
		if($this->protocol < ProtocolInfo::PROTOCOL_1_21_90){
			$authInfo = $chain;
		}else{
			$token = $this->protocol < ProtocolInfo::PROTOCOL_1_26_20 ? "" : JwtUtils::create($header, $validity + [
				"cpk" => $publicKey, "leguuid" => $uuid, "xname" => $this->name, "mid" => "m", "iss" => "self",
				"aud" => "api://auth-minecraft-services/multiplayer"
			], $this->key);
			$authInfo = json_encode(["AuthenticationType" => 2, "Certificate" => $chain, "Token" => $token], JSON_THROW_ON_ERROR);
		}

		$this->sendPacket(LoginPacket::create($this->announcedProtocol, $authInfo, JwtUtils::create($header, $this->clientData($uuid), $this->key)));
	}

	/**
	 * @return mixed[]
	 */
	private function clientData(string $uuid) : array{
		$data = [
			"GameVersion" => $this->gameVersion,
			"LanguageCode" => "en_US",
			"SelfSignedId" => $uuid,
			"ThirdPartyName" => $this->name,
			"SkinId" => $this->name,
			"SkinImageWidth" => 64,
			"SkinImageHeight" => 64,
			"SkinData" => base64_encode(str_repeat("\x10\x20\x30\xff", 64 * 64)),
			"SkinResourcePatch" => base64_encode('{"geometry":{"default":"geometry.humanoid.custom"}}'),
			"SkinGeometryData" => base64_encode('{"format_version":"1.12.0","minecraft:geometry":[]}'),
		];
		//everything else the server requires gets an empty value, so that a new required field needs no change here
		foreach((new \ReflectionClass(ClientData::class))->getProperties() as $property){
			$type = $property->getType();
			if(!str_contains((string) $property->getDocComment(), "@required") || !$type instanceof \ReflectionNamedType){
				continue;
			}
			$data[$property->getName()] ??= match($type->getName()){
				"string" => "",
				"int" => 0,
				"bool" => false,
				default => []
			};
		}
		return $data;
	}

	private static function describe(\Throwable $e) : string{
		return get_class($e) . ": " . $e->getMessage();
	}
}
