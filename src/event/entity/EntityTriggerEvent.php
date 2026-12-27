<?php

/*
 * BetterPMMP - called by /event entity
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\event\entity;

use pocketmine\entity\Entity;
use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;

/**
 * Called when an event of an entity is triggered with /event entity <target> <event>. Plugins can answer to names of
 * their own (setHandled()) or keep the entity from reacting to one of the game (cancel()).
 *
 * @phpstan-extends EntityEvent<Entity>
 */
class EntityTriggerEvent extends EntityEvent implements Cancellable{
	use CancellableTrait;

	private bool $handled = false;

	public function __construct(
		Entity $entity,
		private string $trigger
	){
		$this->entity = $entity;
	}

	/** As it was typed, such as "minecraft:become_charged" or "myplugin:explode". */
	public function getTrigger() : string{
		return $this->trigger;
	}

	public function isHandled() : bool{
		return $this->handled;
	}

	/** A plugin did what the event means; the command reports success. */
	public function setHandled(bool $handled = true) : void{
		$this->handled = $handled;
	}
}
