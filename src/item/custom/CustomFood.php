<?php

/*
 * BetterPMMP - an edible item defined in custom_items.yml.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\StringToEffectParser;
use pocketmine\item\Food;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\StringToItemParser;
use function mt_getrandmax;
use function mt_rand;

class CustomFood extends Food implements CustomRepairable{
	use CustomItemTrait;

	/**
	 * @param string|null $residue id of the item that is left over, e.g. bowl
	 * @param array[]     $effects effect name => [seconds, level, chance]
	 * @phpstan-param array<string, array{float, int, float}> $effects
	 */
	public function __construct(
		ItemIdentifier $identifier,
		string $name,
		private int $maxStackSize,
		private int $nutrition,
		private float $saturation,
		private bool $canAlwaysEat,
		private bool $drink = false,
		private ?string $residue = null,
		private array $effects = []
	){
		parent::__construct($identifier, $name);
	}

	public function getMaxStackSize() : int{
		return $this->maxStackSize;
	}

	public function getFoodRestore() : int{
		return $this->nutrition;
	}

	public function getSaturationRestore() : float{
		return $this->saturation;
	}

	public function isDrink() : bool{
		return $this->drink;
	}

	public function getResidue() : Item{
		return ($this->residue !== null ? StringToItemParser::getInstance()->parse($this->residue) : null) ?? parent::getResidue();
	}

	/** @return EffectInstance[] */
	public function getAdditionalEffects() : array{
		$result = [];
		foreach($this->effects as $name => [$seconds, $level, $chance]){
			$effect = StringToEffectParser::getInstance()->parse($name);
			if($effect !== null && ($chance >= 1 || mt_rand() / mt_getrandmax() < $chance)){
				$result[] = new EffectInstance($effect, (int) ($seconds * 20), $level - 1);
			}
		}
		return $result;
	}

	public function requiresHunger() : bool{
		return !$this->canAlwaysEat;
	}
}
