<?php

/*
 * BetterPMMP - a flying or swimming mob with the target selection of the walking ones.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\ai\CombatAI;
use pocketmine\entity\GenericFreeMotionMob;

/** @internal gives {@link CustomFreeEntity} a parent whose combat methods it can extend */
abstract class FreeMotionFighter extends GenericFreeMotionMob{
	use CombatAI;
}
