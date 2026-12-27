<?php

/*
 * BetterPMMP - vanilla command.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function array_map;
use function count;
use function implode;

/** /clearspawnpoint [player] */
final class ClearspawnpointCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("clearspawnpoint", "Removes the spawn point for a player.", "/clearspawnpoint [player: target]");
		$this->setPermission(DefaultPermissionNames::COMMAND_CLEARSPAWNPOINT);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) > 1){
			throw new InvalidCommandSyntaxException();
		}
		$players = isset($args[0]) ? TargetSelector::selectPlayers($sender, $args[0]) : ($sender instanceof Player ? [$sender] : []);
		if(count($players) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($players as $player){
			$player->setSpawn(null);
		}
		$sender->sendMessage("Removed spawn point of " . implode(", ", array_map(fn(Player $p) : string => $p->getName(), $players)));
		return true;
	}
}
