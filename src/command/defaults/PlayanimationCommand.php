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
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\AnimateEntityPacket;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function count;
use function max;

/** /playanimation <entity> <animation> [next_state] [blend_out_time] [stop_expression] [controller] */
final class PlayanimationCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("playanimation", "Makes one or more entities play a one-off animation.", "/playanimation <entity: target> <animation> [next_state] [blend_out_time] [stop_expression] [controller]");
		$this->setPermission(DefaultPermissionNames::COMMAND_PLAYANIMATION);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 2 || count($args) > 6){
			throw new InvalidCommandSyntaxException();
		}
		$targets = TargetSelector::select($sender, $args[0]);
		if(count($targets) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($targets as $entity){
			$viewers = $entity->getViewers();
			if($entity instanceof Player){
				$viewers[] = $entity;
			}
			NetworkBroadcastUtils::broadcastPackets($viewers, [AnimateEntityPacket::create($args[1], $args[2] ?? "default", $args[4] ?? "query.any_animation_finished", 0, $args[5] ?? "__runtime_controller", max(0.0, (float) ($args[3] ?? 0)), [$entity->getId()])]);
		}
		$sender->sendMessage("Playing animation on " . count($targets) . " entities");
		return true;
	}
}
