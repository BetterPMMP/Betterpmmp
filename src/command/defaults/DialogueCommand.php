<?php

/*
 * BetterPMMP - /dialogue
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\entity\NpcMob;
use pocketmine\entity\npc\NpcDialogues;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function implode;
use function strtolower;

final class DialogueCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("dialogue", "Opens or changes the dialogue of an NPC.", "/dialogue <open <npc: target> <player: target> [sceneName] | change <npc: target> <sceneName> [players: target]>");
		$this->setPermission(DefaultPermissionNames::COMMAND_DIALOGUE);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[0] ?? "");
		if(count($args) < 3 || count($args) > 4 || ($action !== "open" && $action !== "change")){
			throw new InvalidCommandSyntaxException();
		}
		$npcs = [];
		foreach(TargetSelector::select($sender, $args[1]) as $entity){
			if($entity instanceof NpcMob){
				$npcs[] = $entity;
			}
		}
		if($npcs === []){
			return $this->error($sender, "No NPC matched selector");
		}
		$server = $sender->getServer();
		$scene = $action === "open" ? $args[3] ?? null : $args[2];
		if($scene !== null && $scene !== "" && NpcDialogues::scene($server, $scene) === null){
			$tags = NpcDialogues::sceneTags($server);
			return $this->error($sender, "Unknown scene: $scene" . ($tags === [] ? " (there are no dialogue files; see /reload)" : " (" . implode(", ", $tags) . ")"));
		}
		$target = $action === "open" ? $args[2] : $args[3] ?? null;
		$players = $target === null ? [] : TargetSelector::selectPlayers($sender, $target);
		if($target !== null && $players === []){
			return $this->error($sender, "No targets matched selector");
		}
		if($action === "open"){
			$opened = 0;
			foreach($players as $player){
				$opened += NpcDialogues::open($npcs[0], $player, $scene) ? 1 : 0;
			}
			if($opened === 0){
				return $this->error($sender, "This NPC has nothing to say");
			}
			$sender->sendMessage("Opened the dialogue for $opened player(s)");
			return true;
		}
		foreach($npcs as $npc){
			if($target === null){
				$npc->setSceneTag((string) $scene);
			}
			foreach($players as $player){
				$npc->setSceneTag((string) $scene, $player);
			}
		}
		$sender->sendMessage("Changed the dialogue of " . count($npcs) . " NPC(s) to $scene");
		return true;
	}
}
