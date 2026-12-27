<?php

/*
 * BetterPMMP - the thrown lingering potion
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

/** An entity of its own in the game (minecraft:lingering_potion): it still lingers after its chunk was saved in flight. */
class LingeringPotion extends SplashPotion{
	protected bool $linger = true;

	public static function getNetworkTypeId() : string{ return EntityIds::LINGERING_POTION; }
}
