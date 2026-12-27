<?php

/*
 * BetterPMMP - /camerashake
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\network\mcpe\protocol\CameraShakePacket;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function count;
use function strtolower;

final class CamerashakeCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("camerashake", "Applies shaking to the players' camera.", "/camerashake <add|stop> [player: target] [intensity: 0-4] [seconds] [positional|rotational]");
		$this->setPermission(DefaultPermissionNames::COMMAND_CAMERASHAKE);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[0] ?? "");
		if(($action !== "add" && $action !== "stop") || ($action === "add" && !isset($args[1]))){
			throw new InvalidCommandSyntaxException();
		}
		$players = isset($args[1]) ? TargetSelector::selectPlayers($sender, $args[1]) : ($sender instanceof Player ? [$sender] : $sender->getServer()->getOnlinePlayers());
		if(count($players) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		if($action === "stop"){
			$packet = CameraShakePacket::create(0.0, 0.0, CameraShakePacket::TYPE_POSITIONAL, CameraShakePacket::ACTION_STOP);
		}else{
			$type = match(strtolower($args[4] ?? "positional")){
				"positional" => CameraShakePacket::TYPE_POSITIONAL,
				"rotational" => CameraShakePacket::TYPE_ROTATIONAL,
				default => throw new InvalidCommandSyntaxException(),
			};
			$packet = CameraShakePacket::create($this->boundedFloat($args[2] ?? "0.5", 0, 4), $this->boundedFloat($args[3] ?? "1", 0, 86400), $type, CameraShakePacket::ACTION_ADD);
		}
		foreach($players as $player){
			$player->getNetworkSession()->sendDataPacket($packet);
		}
		$sender->sendMessage(($action === "add" ? "Added camera shake for " : "Stopped camera shake for ") . count($players) . " player(s)");
		return true;
	}
}
