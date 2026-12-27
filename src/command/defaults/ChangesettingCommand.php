<?php

/*
 * BetterPMMP - /changesetting
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\world\World;
use function count;
use function strtolower;

final class ChangesettingCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("changesetting", "Changes a setting on the server while it is running.", "/changesetting difficulty <peaceful|easy|normal|hard|0-3>");
		$this->setPermission(DefaultPermissionNames::COMMAND_CHANGESETTING);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) !== 2){
			throw new InvalidCommandSyntaxException();
		}
		if(strtolower($args[0]) === "allow-cheats"){
			return $this->error($sender, "Commands are always on here; permissions decide who may use them");
		}
		$difficulty = World::getDifficultyFromString($args[1]);
		if(strtolower($args[0]) !== "difficulty" || $difficulty === -1){
			throw new InvalidCommandSyntaxException();
		}
		//unlike /difficulty this is not written to server.properties
		foreach($sender->getServer()->getWorldManager()->getWorlds() as $world){
			$world->setDifficulty($difficulty);
		}
		$sender->sendMessage("difficulty has been changed to " . $args[1]);
		return true;
	}
}
