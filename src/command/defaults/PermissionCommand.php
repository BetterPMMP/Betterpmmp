<?php

/*
 * BetterPMMP - /permission
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\permission\DefaultPermissionNames;
use function array_keys;
use function count;
use function implode;
use function strtolower;

final class PermissionCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("permission", "Lists, reloads or sets operator permissions.", "/permission <list|reload|set <player: target> <member|operator>>");
		$this->setPermission(DefaultPermissionNames::COMMAND_PERMISSION);
		$this->setAliases(["ops"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$server = $sender->getServer();
		$action = strtolower($args[0] ?? "");
		if($action === "list" && count($args) === 1){
			$names = array_keys($server->getOps()->getAll());
			$sender->sendMessage($names === [] ? "There are no operators" : "Operators: " . implode(", ", $names));
			return true;
		}
		if($action === "reload" && count($args) === 1){
			$server->getOps()->reload();
			foreach($server->getOnlinePlayers() as $player){
				$player->setBasePermission(\pocketmine\permission\DefaultPermissions::ROOT_OPERATOR, $server->isOp($player->getName()));
			}
			$sender->sendMessage("Operators have been reloaded from the file");
			return true;
		}
		$level = strtolower($args[2] ?? "");
		if($action !== "set" || count($args) !== 3 || ($level !== "member" && $level !== "operator")){
			throw new InvalidCommandSyntaxException();
		}
		$players = TargetSelector::selectPlayers($sender, $args[1]);
		if($players === []){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($players as $player){
			$level === "operator" ? $server->addOp($player->getName()) : $server->removeOp($player->getName());
			$sender->sendMessage($player->getName() . " is now " . $level);
		}
		return true;
	}
}
