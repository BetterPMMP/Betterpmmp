<?php

/*
 * BetterPMMP - /tellraw like vanilla (Bedrock rawtext JSON).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\RawText;
use pocketmine\command\utils\TargetSelector;
use pocketmine\entity\Entity;
use pocketmine\permission\DefaultPermissionNames;
use function count;

/**
 * /tellraw <target> <raw json message>
 * {"rawtext":[{"text":"Hello "},{"selector":"@p"},{"translate":"chat.type.announcement","with":["a","b"]}]}
 */
final class TellrawCommand extends VanillaCommand{

	public function __construct(){
		parent::__construct("tellraw", "Sends a JSON message to players.", "/tellraw <target> <raw json message>");
		$this->setPermission(DefaultPermissionNames::COMMAND_TELLRAW);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 2){
			throw new InvalidCommandSyntaxException();
		}
		$data = RawText::argument($args, 1);
		if($data === null){
			$sender->sendMessage("§cInvalid JSON message");
			return true;
		}
		$targets = TargetSelector::selectPlayers($sender, $args[0]);
		if(count($targets) === 0){
			$sender->sendMessage("§cNo targets matched selector");
			return true;
		}
		foreach($targets as $player){
			$player->sendMessage(RawText::render($sender, $data, $player));
		}
		return true;
	}
}
