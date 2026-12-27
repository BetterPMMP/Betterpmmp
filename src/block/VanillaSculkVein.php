<?php

/*
 * BetterPMMP - sculk veins
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\SupportType;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;

/** Sculk vein: covers up to six sides of its space, each needs a full face behind it. Only silk touch gets it. */
class VanillaSculkVein extends GenericBedrockBlock{
	private const BITS = [Facing::DOWN => 1, Facing::UP => 2, Facing::NORTH => 4, Facing::SOUTH => 8, Facing::WEST => 16, Facing::EAST => 32];

	private function bits() : int{
		return (int) $this->getStateData()->getStates()["multi_face_direction_bits"]->getValue();
	}

	private function holds(Block $at, int $face) : bool{
		return $at->getSide($face)->getSupportType(Facing::opposite($face)) === SupportType::FULL;
	}

	public function isSolid() : bool{ return false; }

	public function canBeReplaced() : bool{ return true; }

	public function getSupportType(int $facing) : SupportType{ return SupportType::NONE; }

	protected function recalculateCollisionBoxes() : array{ return []; }

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$bits = $blockReplace instanceof self ? $blockReplace->bits() : 0;
		$wanted = Facing::opposite($face);
		foreach([$wanted, ...Facing::ALL] as $side){
			if(($bits & self::BITS[$side]) === 0 && $this->holds($blockReplace, $side)){
				$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["multi_face_direction_bits" => $bits | self::BITS[$side]]));
				return true;
			}
		}
		return false;
	}

	public function onNearbyBlockChange() : void{
		$bits = $this->bits();
		$left = 0;
		foreach(self::BITS as $side => $bit){
			if(($bits & $bit) !== 0 && $this->holds($this, $side)){
				$left |= $bit;
			}
		}
		if($left === 0){
			$this->position->getWorld()->useBreakOn($this->position);
		}elseif($left !== $bits){
			$this->position->getWorld()->setBlock($this->position, $this->withProperties(["multi_face_direction_bits" => $left]));
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{ return []; }

	public function isAffectedBySilkTouch() : bool{ return true; }
}
