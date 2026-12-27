<?php

/*
 * BetterPMMP - items with their own repair material.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\item\Item;

/** Items of plugins can implement this too, then the anvil repairs them with other materials. */
interface CustomRepairable{
	/** null = the usual rules of the item's tier */
	public function isRepairedWith(Item $material) : ?bool;
}
