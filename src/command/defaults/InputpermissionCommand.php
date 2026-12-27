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
use pocketmine\network\mcpe\protocol\UpdateClientInputLocksPacket;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function array_keys;
use function count;
use function implode;
use function strtolower;

/** /inputpermission query|set <targets> <permission> [enabled|disabled] */
final class InputpermissionCommand extends WorldEditingCommand{
	/** Bits of UpdateClientInputLocksPacket */
	private const PERMISSIONS = [
		"camera" => 1 << 1,
		"movement" => 1 << 2,
		"lateral_movement" => 1 << 4,
		"sneak" => 1 << 5,
		"jump" => 1 << 6,
		"mount" => 1 << 7,
		"dismount" => 1 << 8,
		"move_forward" => 1 << 9,
		"move_backward" => 1 << 10,
		"move_left" => 1 << 11,
		"move_right" => 1 << 12,
	];

	/** @var \WeakMap<Player, int> locks a player has until the server is left */
	private \WeakMap $locks;

	public function __construct(){
		parent::__construct("inputpermission", "Sets whether or not a player's input can affect their character.", "/inputpermission <query|set> <targets: target> <permission> [enabled|disabled]");
		$this->setPermission(DefaultPermissionNames::COMMAND_INPUTPERMISSION);
		$this->locks = new \WeakMap();
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 3){
			throw new InvalidCommandSyntaxException();
		}
		$action = strtolower($args[0]);
		$permission = strtolower($args[2]);
		$bit = self::PERMISSIONS[$permission] ?? null;
		if($bit === null){
			return $this->error($sender, "Unknown permission: $permission (" . implode(", ", array_keys(self::PERMISSIONS)) . ")");
		}
		$players = TargetSelector::selectPlayers($sender, $args[1]);
		if(count($players) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		$state = strtolower($args[3] ?? "");
		if(($action !== "query" && $action !== "set") || ($action === "set" && $state !== "enabled" && $state !== "disabled") || ($state !== "" && $state !== "enabled" && $state !== "disabled")){
			throw new InvalidCommandSyntaxException();
		}
		foreach($players as $player){
			$locks = $this->locks[$player] ?? 0;
			if($action === "query"){
				$sender->sendMessage($player->getName() . ": $permission is " . (($locks & $bit) === 0 ? "enabled" : "disabled"));
				continue;
			}
			$locks = $state === "disabled" ? $locks | $bit : $locks & ~$bit;
			$this->locks[$player] = $locks;
			$player->getNetworkSession()->sendDataPacket(UpdateClientInputLocksPacket::create($locks));
			$sender->sendMessage("Input permission $permission is now $state for " . $player->getName());
		}
		return true;
	}
}
