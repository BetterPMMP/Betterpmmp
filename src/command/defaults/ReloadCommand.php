<?php

/*
 * BetterPMMP - /reload
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\entity\npc\NpcDialogues;
use pocketmine\permission\DefaultPermissionNames;
use function count;

final class ReloadCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("reload", "Reloads function and dialogue files.", "/reload");
		$this->setPermission(DefaultPermissionNames::COMMAND_RELOAD);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) > 0){
			throw new InvalidCommandSyntaxException();
		}
		//functions are read from the file on every call; plugins cannot be reloaded without a restart
		$scenes = NpcDialogues::reload($sender->getServer());
		$sender->sendMessage("Function files and $scenes dialogue scene(s) have been reloaded. Plugins and server settings need a restart.");
		return true;
	}
}
