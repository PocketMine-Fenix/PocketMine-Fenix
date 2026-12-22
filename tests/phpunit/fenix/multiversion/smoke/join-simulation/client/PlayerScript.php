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

use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\form\Form;
use pocketmine\math\Facing;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\command\CommandOriginData;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use pocketmine\network\mcpe\protocol\types\inventory\TriggerType;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayerBlockAction;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\utils\AssumptionFailedError;
use Ramsey\Uuid\Uuid;
use function count;
use function str_contains;

/**
 * What one simulated player does after spawning, and what has to be true at the end. It walks, breaks a block, places
 * a block, chats, runs a command and answers a form, in its own 4x4 cell so that players do not get in each other's way.
 * Steps are counted in ticks since the player spawned.
 */
final class PlayerScript implements Form{
	private const PREPARE = 5;
	private const WALK_FROM = 10;
	private const WALK_TO = 70; //3 seconds
	private const BREAK = 75;
	private const PLACE = 80;
	private const CHAT = 85;
	private const COMMAND = 90;
	private const FORM = 95;
	private const CHECK = 120;
	private const BLOCKS_PER_TICK = 0.05;

	private int $step = 0;
	private int $inputTick = 0;
	private bool $formAnswered = false;
	private bool $finished = false;
	/** where the player stands, at its feet */
	private ?Vector3 $position = null;
	/** the block it breaks and the spot where it places one */
	private ?Vector3 $breakAt = null;
	private ?Vector3 $placeAt = null;

	public function __construct(
		public readonly SimulatedClient $client,
		private int $index
	){}

	public function isFinished() : bool{
		return $this->finished;
	}

	public function tick() : void{
		$this->client->tick();
		if($this->client->isGone()){
			$this->finished = true; //nothing more to wait for
		}
		$player = $this->client->getPlayer();
		if($this->finished || $player === null || !$player->spawned || !$this->client->spawnStatusReceived){
			return;
		}

		$step = ++$this->step;
		if($step === self::PREPARE){
			$this->prepare($player);
		}elseif($step >= self::WALK_FROM && $step < self::WALK_TO){
			$this->position = $this->here()->add(self::BLOCKS_PER_TICK, 0, 0);
			$this->sendInput();
		}elseif($step === self::BREAK){
			$position = self::blockPosition($this->breakAt);
			$this->sendInput([
				new PlayerBlockAction(PlayerAction::START_BREAK, $position, Facing::UP),
				new PlayerBlockAction(PlayerAction::PREDICT_DESTROY_BLOCK, $position, Facing::UP)
			]);
		}elseif($step === self::PLACE){
			$this->placeBlock($player);
		}elseif($step === self::CHAT){
			$this->chat();
		}elseif($step === self::COMMAND){
			$this->runCommand();
		}elseif($step === self::FORM){
			$player->sendForm($this);
		}elseif($step === self::CHECK){
			$this->check($player);
			$this->finished = true;
		}
	}

	private function prepare(Player $player) : void{
		$world = $player->getWorld();
		$spawn = $world->getSpawnLocation();
		$x = $spawn->getFloorX() - 12 + 4 * ($this->index % 6);
		$z = $spawn->getFloorZ() - 12 + 4 * ((int) ($this->index / 6));
		$ground = $world->getHighestBlockAt($x, $z) ?? throw new AssumptionFailedError("No ground at $x, $z");

		$player->setGamemode(GameMode::CREATIVE); //blocks break at once
		$player->getInventory()->clearAll();
		$player->getInventory()->setItem(0, VanillaBlocks::COBBLESTONE()->asItem()->setCount(8));
		$this->position = new Vector3($x + 0.5, $ground + 1, $z + 0.5);
		$player->teleport($this->position);

		$this->breakAt = new Vector3($x + 1, $ground + 1, $z + 2);
		$world->setBlock($this->breakAt, VanillaBlocks::DIRT());
		$this->placeAt = new Vector3($x + 2, $ground + 1, $z + 2);
	}

	private function here() : Vector3{
		return $this->position ?? throw new AssumptionFailedError("Not prepared");
	}

	private static function blockPosition(?Vector3 $position) : BlockPosition{
		if($position === null){
			throw new AssumptionFailedError("Not prepared");
		}
		return new BlockPosition($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
	}

	/**
	 * @param PlayerBlockAction[]|null $blockActions
	 * @phpstan-param list<PlayerBlockAction>|null $blockActions
	 */
	private function sendInput(?array $blockActions = null) : void{
		$this->client->sendPacket(PlayerAuthInputPacket::create(
			position: $this->here()->add(0, 1.62, 0), //the client sends where its eyes are
			pitch: 30.0, //looking down at the blocks in front, towards +z
			yaw: 0.0,
			headYaw: 0.0,
			moveVecX: 0.0,
			moveVecZ: 0.0,
			inputFlags: new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS),
			inputMode: InputMode::MOUSE_KEYBOARD,
			playMode: PlayMode::NORMAL,
			interactionMode: InteractionMode::CROSSHAIR,
			vrGazeDirection: null,
			interactRotation: new Vector2(0, 0),
			tick: ++$this->inputTick,
			delta: new Vector3(0, 0, 0),
			itemInteractionData: null,
			itemStackRequest: null,
			blockActions: $blockActions,
			vehicleInfo: null,
			analogMoveVecX: 0.0,
			analogMoveVecZ: 0.0,
			cameraOrientation: new Vector3(0, 0, 1),
			rawMove: new Vector2(0, 0)
		));
	}

	private function placeBlock(Player $player) : void{
		$held = TypeConverter::getInstance($this->client->protocol)->coreItemStackToNet($player->getInventory()->getItem(0));
		//click the top face of the ground block under the spot
		$this->client->sendPacket(InventoryTransactionPacket::create(0, null, UseItemTransactionData::new(
			actions: [],
			actionType: UseItemTransactionData::ACTION_CLICK_BLOCK,
			triggerType: TriggerType::PLAYER_INPUT,
			blockPosition: self::blockPosition($this->placeAt?->subtract(0, 1, 0)),
			face: Facing::UP,
			hotbarSlot: 0,
			hand: HandSlot::MAINHAND,
			itemInHand: new ItemStackWrapper(0, $held),
			playerPosition: $this->here()->add(0, 1.62, 0),
			clickPosition: new Vector3(0.5, 1, 0.5),
			blockRuntimeId: 0,
			clientInteractPrediction: PredictedResult::SUCCESS,
			clientCooldownState: 0
		)));
	}

	private function chat() : void{
		$packet = new TextPacket();
		$packet->type = TextPacket::TYPE_CHAT;
		$packet->sourceName = $this->client->name;
		$packet->message = "hello from " . $this->client->name;
		$packet->xboxUserId = "";
		$this->client->sendPacket($packet);
	}

	private function runCommand() : void{
		$origin = new CommandOriginData();
		$origin->type = CommandOriginData::ORIGIN_PLAYER;
		$origin->uuid = Uuid::uuid4();
		$origin->requestId = "";
		$origin->playerActorUniqueId = 0;
		$this->client->sendPacket(CommandRequestPacket::create("/me waves at " . $this->client->name, $origin, false, "latest", 0));
	}

	/**
	 * @return mixed[]
	 */
	public function jsonSerialize() : array{
		return ["type" => "form", "title" => "Join simulation", "content" => "", "buttons" => [["text" => "OK"]]];
	}

	public function handleResponse(Player $player, $data) : void{
		$this->formAnswered = $data === 0;
	}

	private function check(Player $player) : void{
		$client = $this->client;
		if($client->chunksReceived === 0){
			$client->fail("no chunks received");
		}
		if($player->getPosition()->distanceSquared($this->here()) > 0.01){
			$client->fail("did not move", "the server has it at " . $player->getPosition()->asVector3() . " instead of " . $this->here());
		}
		$this->checkBlock($player, $this->breakAt, VanillaBlocks::AIR(), "break a block");
		$this->checkBlock($player, $this->placeAt, VanillaBlocks::COBBLESTONE(), "place a block");
		$this->checkText("hello from " . $client->name, "chat");
		$this->checkText("waves at " . $client->name, "command");
		if(!$this->formAnswered){
			$client->fail("form", "the answer did not arrive");
		}
		$others = $client->seenPlayers;
		unset($others[$client->name]);
		if(count($others) === 0){
			$client->fail("no other player seen");
		}
	}

	private function checkBlock(Player $player, ?Vector3 $position, Block $expected, string $failure) : void{
		if($position === null){
			throw new AssumptionFailedError("Not prepared");
		}
		$actual = $player->getWorld()->getBlock($position);
		if($actual->getStateId() !== $expected->getStateId()){
			$this->client->fail($failure, "the server has " . $actual->getName() . " there");
			return;
		}
		$runtimeId = TypeConverter::getInstance($this->client->protocol)->getBlockTranslator()->internalIdToNetworkId($expected->getStateId());
		$shown = $this->client->blockUpdates[$position->getFloorX() . ":" . $position->getFloorY() . ":" . $position->getFloorZ()] ?? null;
		if($shown !== $runtimeId){
			$this->client->fail($failure, "the client was told " . ($shown === null ? "nothing" : "block $shown") . " instead of block $runtimeId");
		}
	}

	private function checkText(string $expected, string $failure) : void{
		foreach($this->client->texts as $text){
			if(str_contains($text, $expected)){
				return;
			}
		}
		$this->client->fail($failure, "\"$expected\" never came back");
	}
}
