<?php

/*
 * BetterPMMP - a player earns an achievement.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\event\player;

use pocketmine\achievement\Achievement;
use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;
use pocketmine\player\Player;

/**
 * Called when a player earns an achievement, before anybody is told.
 */
class PlayerAchievementAwardedEvent extends PlayerEvent implements Cancellable{
	use CancellableTrait;

	public function __construct(
		Player $player,
		private readonly Achievement $achievement,
		private bool $broadcast
	){
		$this->player = $player;
	}

	public function getAchievement() : Achievement{
		return $this->achievement;
	}

	/** Whether everybody on the server reads about it, or only the player. */
	public function isBroadcast() : bool{
		return $this->broadcast;
	}

	public function setBroadcast(bool $broadcast) : void{
		$this->broadcast = $broadcast;
	}
}
