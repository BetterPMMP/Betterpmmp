<?php

/*
 * BetterPMMP - dialogues of NPCs
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\npc;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\ExecuteContext;
use pocketmine\command\utils\TargetSelector;
use pocketmine\console\ConsoleCommandSender;
use pocketmine\entity\NpcMob;
use pocketmine\form\Form;
use pocketmine\network\JavaBridge;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\StringMetadataProperty;
use pocketmine\player\Player;
use pocketmine\Server;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function array_map;
use function count;
use function file_get_contents;
use function glob;
use function is_array;
use function is_dir;
use function is_int;
use function json_decode;
use function max;
use function min;
use function sort;

/**
 * Shows the scenes of NPCs and runs the commands behind their buttons. The commands come from the files of the server
 * or from operators and run with all rights, so nothing of what they are is taken from the packets of players: those
 * only tell which button of the scene that the server opened was pressed.
 */
final class NpcDialogues{
	private const MAX_DISTANCE = 16;

	/** @var array<string, NpcScene>|null */
	private static ?array $scenes = null;
	/** @var \WeakMap<Player, array{NpcMob, NpcScene}>|null what a player is looking at */
	private static ?\WeakMap $open = null;

	/** Reads dialogue/*.json and behavior_packs/<pack>/dialogue/*.json again; returns the number of scenes. */
	public static function reload(Server $server) : int{
		self::$scenes = [];
		$dirs = [Path::join($server->getDataPath(), "dialogue"), ...(glob(Path::join($server->getDataPath(), "behavior_packs", "*", "dialogue"), \GLOB_ONLYDIR) ?: [])];
		foreach($dirs as $dir){
			$files = [];
			if(is_dir($dir)){
				/** @var \SplFileInfo $file */
				foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file){
					if($file->isFile() && $file->getExtension() === "json"){
						$files[] = $file->getPathname();
					}
				}
			}
			sort($files);
			foreach($files as $file){
				$data = json_decode((string) file_get_contents($file), true);
				$scenes = is_array($data) && is_array($data["minecraft:npc_dialogue"] ?? null) ? $data["minecraft:npc_dialogue"]["scenes"] ?? null : null;
				if(!is_array($scenes)){
					$server->getLogger()->warning("The dialogue file $file is not valid");
					continue;
				}
				foreach($scenes as $scene){
					$scene = is_array($scene) ? NpcScene::fromFile($scene) : null;
					if($scene !== null){
						self::$scenes[$scene->tag] ??= $scene;
					}
				}
			}
		}
		return count(self::$scenes);
	}

	public static function scene(Server $server, string $tag) : ?NpcScene{
		if(self::$scenes === null){
			self::reload($server);
		}
		return self::$scenes[$tag] ?? null;
	}

	/** @return list<string> */
	public static function sceneTags(Server $server) : array{
		if(self::$scenes === null){
			self::reload($server);
		}
		return array_map(strval(...), array_keys(self::$scenes ?? []));
	}

	/** May change what the NPC says and does: operators in creative mode. */
	private static function canEdit(Player $player) : bool{
		return $player->isCreative() && $player->getServer()->isOp($player->getName());
	}

	/**
	 * Opens the dialogue of an NPC.
	 *
	 * @param string|null $tag scene to show; null = the one the NPC has for this player
	 * @return bool false if there is nothing to show
	 */
	public static function open(NpcMob $npc, Player $player, ?string $tag = null) : bool{
		$server = $player->getServer();
		$tag ??= $npc->getSceneTag($player);
		$scene = $tag === "" ? $npc->getOwnScene() : self::scene($server, $tag);
		if($scene === null){
			$server->getLogger()->warning("NPC " . $npc->getNameTag() . " has the unknown dialogue scene $tag");
			return false;
		}
		$editable = $tag === "" && self::canEdit($player);
		if(!$editable && $scene->text === "" && $scene->buttons === [] && $scene->open === [] && $scene->close === []){
			return false;
		}
		self::$open ??= new \WeakMap();
		self::$open[$player] = [$npc, $scene];
		TargetSelector::withInitiator($player, static fn() => self::show($npc, $scene, $player, $editable));
		if(!$editable){
			self::run($npc, $player, $scene->open);
		}
		return true;
	}

	private static function show(NpcMob $npc, NpcScene $scene, Player $player, bool $editable) : void{
		$sender = self::sender($npc);
		$name = $scene->name === null ? $npc->getNameTag() : NpcScene::show($sender, $scene->name, $player);
		$text = NpcScene::show($sender, $scene->text, $player);
		if(JavaBridge::isJavaPlayer($player)){
			$player->sendForm(self::form($npc, $scene, $name, $text, $player));
			return;
		}
		$actions = $scene->actions($sender, $player, $editable);
		//the client reads the text and the buttons from the NPC itself as well
		$npc->sendData([$player], [
			EntityMetadataProperties::INTERACTIVE_TAG => new StringMetadataProperty($text),
			EntityMetadataProperties::NPC_ACTIONS => new StringMetadataProperty($actions),
		]);
		$player->getNetworkSession()->sendDataPacket(NpcDialoguePacket::create($npc->getId(), NpcDialoguePacket::ACTION_OPEN, $text, $scene->tag, $name, $actions));
	}

	/** Java Edition has no NPC screen: the dialogue is a form there. */
	private static function form(NpcMob $npc, NpcScene $scene, string $name, string $text, Player $viewer) : Form{
		$sender = self::sender($npc);
		$buttons = array_map(static fn(array $button) => ["text" => NpcScene::show($sender, $button[0], $viewer)], $scene->buttons);
		return new class($scene, $name, $text, $buttons) implements Form{
			/** @param list<array{text: string}> $buttons */
			public function __construct(private readonly NpcScene $scene, private readonly string $name, private readonly string $text, private readonly array $buttons){}

			public function handleResponse(Player $player, $data) : void{
				NpcDialogues::answer($player, $this->scene, is_int($data) ? $data : null);
			}

			/** @return array<string, mixed> */
			public function jsonSerialize() : array{
				return ["type" => "form", "title" => $this->name, "content" => $this->text, "buttons" => $this->buttons];
			}
		};
	}

	/**
	 * A player pressed a button (null = closed the dialogue).
	 * @internal
	 */
	public static function answer(Player $player, NpcScene $scene, ?int $button) : void{
		$current = self::$open[$player] ?? null;
		if($current === null || $current[1] !== $scene){
			return;
		}
		[$npc] = $current;
		if($button !== null && !isset($scene->buttons[$button])){
			return;
		}
		unset(self::$open[$player]);
		if($npc->isClosed() || $npc->getWorld() !== $player->getWorld() || $npc->getPosition()->distanceSquared($player->getPosition()) > self::MAX_DISTANCE ** 2){
			self::close($npc, $player);
			return;
		}
		if($button !== null){
			self::run($npc, $player, $scene->buttons[$button][1]);
		}
		self::run($npc, $player, $scene->close);
		if($button !== null && !isset(self::$open[$player])){ //a command of the button may have opened the next scene
			self::close($npc, $player);
		}
	}

	private static function close(NpcMob $npc, Player $player) : void{
		if($player->isConnected() && !JavaBridge::isJavaPlayer($player)){
			$player->getNetworkSession()->sendDataPacket(NpcDialoguePacket::create($npc->getId(), NpcDialoguePacket::ACTION_CLOSE, "", "", "", ""));
		}
	}

	public static function handleRequest(Player $player, NpcRequestPacket $packet) : void{
		$current = self::$open[$player] ?? null;
		if($current === null || $current[0]->getId() !== $packet->actorRuntimeId || $current[0]->isClosed()){
			return;
		}
		[$npc, $scene] = $current;
		$editing = $scene === $npc->getOwnScene() && self::canEdit($player);
		switch($packet->requestType){
			case NpcRequestPacket::REQUEST_EXECUTE_ACTION:
				if($packet->sceneName === $scene->tag){
					self::answer($player, $scene, $packet->actionIndex);
				}
				return;
			case NpcRequestPacket::REQUEST_EXECUTE_CLOSING_COMMANDS:
				if($editing){
					unset(self::$open[$player]);
				}elseif($packet->sceneName === $scene->tag){
					self::answer($player, $scene, null);
				}
				return;
			case NpcRequestPacket::REQUEST_SET_ACTIONS:
				$changed = $editing ? $scene->withActions($packet->commandString) : null;
				if($changed !== null){
					self::edit($player, $npc, $changed);
				}
				return;
			case NpcRequestPacket::REQUEST_SET_INTERACTION_TEXT:
				if($editing){
					self::edit($player, $npc, $scene->withText($packet->commandString));
				}
				return;
			case NpcRequestPacket::REQUEST_SET_NAME:
				if($editing){
					$npc->rename($packet->commandString);
				}
				return;
			case NpcRequestPacket::REQUEST_SET_SKIN:
				if($editing){
					$npc->setNpcSkin(max(0, min(255, $packet->actionIndex)));
				}
				return;
		}
	}

	private static function edit(Player $player, NpcMob $npc, NpcScene $scene) : void{
		$npc->setOwnScene($scene);
		self::$open[$player] = [$npc, $scene];
	}

	private static function sender(NpcMob $npc) : CommandSender{
		$server = $npc->getWorld()->getServer();
		$location = $npc->getLocation();
		return ExecuteContext::of(new ConsoleCommandSender($server, $server->getLanguage()))->with($npc, $npc->getPosition(), $location->getYaw(), $location->getPitch());
	}

	/** @param list<string> $commands */
	private static function run(NpcMob $npc, Player $player, array $commands) : void{
		if($commands === []){
			return;
		}
		$sender = self::sender($npc);
		TargetSelector::withInitiator($player, static function() use ($sender, $commands, $player) : void{
			foreach($commands as $command){
				$player->getServer()->dispatchCommand($sender, $command, true);
			}
		});
	}
}
