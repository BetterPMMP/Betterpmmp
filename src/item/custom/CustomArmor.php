<?php

/*
 * BetterPMMP - armour from custom_items.yml.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\item\Armor;

class CustomArmor extends Armor implements CustomRepairable{
	use CustomItemTrait;
}
