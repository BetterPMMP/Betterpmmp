<?php

/*
 * BetterPMMP - /controlscheme
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\network\mcpe\protocol\ClientboundControlSchemeSetPacket;
use pocketmine\network\mcpe\protocol\types\ControlScheme;
use pocketmine\permission\DefaultPermissionNames;
use function array_keys;
use function count;
use function implode;
use function strtolower;

final class ControlschemeCommand extends WorldEditingCommand{
	private const SCHEMES = [
		"locked_player_relative_strafe" => ControlScheme::LOCKED_PLAYER_RELATIVE_STRAFE,
		"camera_relative" => ControlScheme::CAMERA_RELATIVE,
		"camera_relative_strafe" => ControlScheme::CAMERA_RELATIVE_STRAFE,
		"player_relative" => ControlScheme::PLAYER_RELATIVE,
		"player_relative_strafe" => ControlScheme::PLAYER_RELATIVE_STRAFE,
	];

	public function __construct(){
		parent::__construct("controlscheme", "Sets or clears control schemes.", "/controlscheme <players: target> <set <control scheme>|clear>");
		$this->setPermission(DefaultPermissionNames::COMMAND_CONTROLSCHEME);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[1] ?? "");
		if($action === "set" && isset($args[2])){
			$scheme = self::SCHEMES[strtolower($args[2])] ?? null;
			if($scheme === null){
				return $this->error($sender, "Unknown control scheme: " . $args[2] . " (" . implode(", ", array_keys(self::SCHEMES)) . ")");
			}
		}elseif($action === "clear"){
			$scheme = ControlScheme::LOCKED_PLAYER_RELATIVE_STRAFE; //the normal way to walk
		}else{
			throw new InvalidCommandSyntaxException();
		}
		$players = TargetSelector::selectPlayers($sender, $args[0]);
		if($players === []){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($players as $player){
			$player->getNetworkSession()->sendDataPacket(ClientboundControlSchemeSetPacket::create($scheme));
		}
		$sender->sendMessage(($action === "set" ? "Set control scheme " . strtolower($args[2]) : "Cleared the control scheme") . " for " . count($players) . " player(s)");
		return true;
	}
}
