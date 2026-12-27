<?php

/*
 * BetterPMMP - /scriptevent
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\SimpleCommandMap;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\event\server\ScriptMessageEvent;
use pocketmine\permission\DefaultPermissionNames;
use function array_slice;
use function count;
use function implode;
use function preg_match;
use function str_starts_with;

final class ScripteventCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("scriptevent", "Triggers a script event with an ID and message.", "/scriptevent <messageId> <message>");
		$this->setPermission(DefaultPermissionNames::COMMAND_SCRIPTEVENT);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 1){
			throw new InvalidCommandSyntaxException();
		}
		$id = $args[0];
		if(preg_match('/^[A-Za-z0-9_.\-]+:[A-Za-z0-9_.\-\/]+$/', $id) !== 1 || str_starts_with($id, "minecraft:")){
			return $this->error($sender, "The message ID needs a namespace of your own, such as myplugin:start");
		}
		$message = SimpleCommandMap::rawArgumentsAfter(1) ?? implode(" ", array_slice($args, 1));
		$event = new ScriptMessageEvent($sender, $id, $message);
		$event->call();
		$sender->sendMessage(ScriptMessageEvent::hasHandlers() ? "Script event $id has been sent" : "Script event $id has been sent, but no plugin listens to script events");
		return true;
	}
}
