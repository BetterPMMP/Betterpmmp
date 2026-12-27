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
use pocketmine\entity\Entity;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function array_map;
use function count;
use function implode;

/** /testfor <target> */
final class TestforCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("testfor", "Counts entities matching a selector.", "/testfor <victim: target>");
		$this->setPermission(DefaultPermissionNames::COMMAND_TESTFOR);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) !== 1){
			throw new InvalidCommandSyntaxException();
		}
		$found = TargetSelector::select($sender, $args[0]);
		if(count($found) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		$sender->sendMessage("Found " . implode(", ", array_map(fn(Entity $e) : string => $e instanceof Player ? $e->getName() : ($e->getNameTag() !== "" ? $e->getNameTag() : $e::getNetworkTypeId()), $found)));
		return true;
	}
}
