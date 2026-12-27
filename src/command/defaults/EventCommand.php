<?php

/*
 * BetterPMMP - /event
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\entity\EntityEvents;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function strtolower;

final class EventCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("event", "Triggers an event for the specified object(s).", "/event entity <target> <eventName>");
		$this->setPermission(DefaultPermissionNames::COMMAND_EVENT);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) !== 3 || strtolower($args[0]) !== "entity"){
			throw new InvalidCommandSyntaxException();
		}
		$targets = TargetSelector::select($sender, $args[1]);
		if($targets === []){
			return $this->error($sender, "No targets matched selector");
		}
		$count = 0;
		foreach($targets as $entity){
			$count += EntityEvents::trigger($entity, $args[2]) ? 1 : 0;
		}
		if($count === 0){
			return $this->error($sender, "The event " . $args[2] . " does nothing for the selected entities");
		}
		$sender->sendMessage("Triggered " . $args[2] . " for $count entit" . ($count === 1 ? "y" : "ies"));
		return true;
	}
}
