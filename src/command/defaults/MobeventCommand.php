<?php

/*
 * BetterPMMP - /mobevent
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\world\MobEvents;
use function array_keys;
use function count;
use function implode;
use function str_contains;
use function strtolower;

final class MobeventCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("mobevent", "Controls what mob events are allowed to run.", "/mobevent <event> [value: true|false]");
		$this->setPermission(DefaultPermissionNames::COMMAND_MOBEVENT);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 1 || count($args) > 2){
			throw new InvalidCommandSyntaxException();
		}
		$event = strtolower($args[0]);
		if($event !== MobEvents::ALL && !str_contains($event, ":")){
			$event = "minecraft:" . $event;
		}
		if(!MobEvents::exists($event)){
			return $this->error($sender, "Unknown mob event: " . $args[0] . " (" . implode(", ", MobEvents::NAMES) . ")");
		}
		$server = $sender->getServer();
		if(isset($args[1])){
			$value = match(strtolower($args[1])){
				"true" => true,
				"false" => false,
				default => throw new InvalidCommandSyntaxException(),
			};
			if(!MobEvents::set($server, $event, $value)){
				return $this->error($sender, "The default world cannot store this setting");
			}
		}else{
			$value = MobEvents::get($server, $event);
		}
		$sender->sendMessage("Mob event $event is " . ($value ? "enabled" : "disabled") . ($event !== MobEvents::ALL && !MobEvents::get($server, MobEvents::ALL) ? ", but all mob events are switched off (events_enabled)" : ""));
		return true;
	}
}
