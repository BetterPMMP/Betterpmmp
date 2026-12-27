<?php

/*
 * BetterPMMP - /setmaxplayers
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function max;

final class SetmaxplayersCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("setmaxplayers", "Sets the maximum number of players for this game session.", "/setmaxplayers <maxPlayers>");
		$this->setPermission(DefaultPermissionNames::COMMAND_SETMAXPLAYERS);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) !== 1){
			throw new InvalidCommandSyntaxException();
		}
		$server = $sender->getServer();
		$wanted = $this->getBoundedInt($sender, $args[0], 1, 100000);
		if($wanted === null){
			return true;
		}
		//nobody who is online loses the place, like in the game
		$limit = max($wanted, count($server->getOnlinePlayers()));
		$server->setMaxPlayers($limit);
		$sender->sendMessage("Set max players to $limit" . ($limit !== $wanted ? " (as many are online)" : "") . ". server.properties is unchanged.");
		return true;
	}
}
