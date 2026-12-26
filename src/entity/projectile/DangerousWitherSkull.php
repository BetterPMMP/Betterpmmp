<?php

/*
 * BetterPMMP - the slow blue skull of the wither.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

class DangerousWitherSkull extends WitherSkull{
	public static function getNetworkTypeId() : string{ return EntityIds::WITHER_SKULL_DANGEROUS; }
}
