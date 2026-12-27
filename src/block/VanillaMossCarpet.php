<?php

/*
 * BetterPMMP - moss carpets
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\SupportType;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\particle\HappyVillagerParticle;
use function mt_rand;

/**
 * Moss carpet and pale moss carpet need something below them. The pale one climbs the blocks around it; bone meal (or
 * luck when it is placed) lets it grow a second block high.
 */
class VanillaMossCarpet extends GenericBedrockBlock{
	private const SIDES = [Facing::NORTH => "north", Facing::SOUTH => "south", Facing::WEST => "west", Facing::EAST => "east"];
	private const SIDE = "pale_moss_carpet_side_";

	private function isPale() : bool{ return $this->getBedrockName() === "minecraft:pale_moss_carpet"; }

	private function isUpper() : bool{
		return $this->isPale() && (int) $this->getStateData()->getStates()["upper_block_bit"]->getValue() === 1;
	}

	private function side(string $side) : string{
		return (string) $this->getStateData()->getStates()[self::SIDE . $side]->getValue();
	}

	public function isSolid() : bool{ return false; }

	public function getSupportType(int $facing) : SupportType{ return SupportType::NONE; }

	protected function recalculateCollisionBoxes() : array{
		return $this->isUpper() ? [] : [AxisAlignedBB::one()->trim(Facing::UP, 15 / 16)];
	}

	private function supported(Block $below) : bool{
		return $this->isUpper() ? $below instanceof self && $below->isPale() && !$below->isUpper() : $below->getTypeId() !== BlockTypeIds::AIR;
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		return parent::canBePlacedAt($blockReplace, $clickVector, $face, $isClickedBlock) && $blockReplace->getSide(Facing::DOWN)->getTypeId() !== BlockTypeIds::AIR;
	}

	public function onPostPlace() : void{
		if($this->isPale()){
			$this->position->getWorld()->setBlock($this->position, $this->connected());
			$block = $this->position->getWorld()->getBlock($this->position);
			if($block instanceof self){
				$block->grow();
			}
		}
	}

	/** The lower carpet with the sides that the blocks around it allow. */
	private function connected() : self{
		$above = $this->getSide(Facing::UP);
		$upper = $above instanceof self && $above->isUpper() ? $above : null;
		$sides = [];
		foreach(self::SIDES as $face => $name){
			$wall = $this->getSide($face)->getSupportType(Facing::opposite($face)) === SupportType::FULL;
			$sides[self::SIDE . $name] = !$wall ? "none" : ($upper !== null && $upper->side($name) !== "none" ? "tall" : "short");
		}
		return $this->withProperties($sides);
	}

	/** Grows the second block; every side that has a wall there takes part with a chance of one half. */
	private function grow() : bool{
		$above = $this->getSide(Facing::UP);
		if($this->isUpper() || $above->getTypeId() !== BlockTypeIds::AIR){
			return false;
		}
		$sides = ["upper_block_bit" => 1];
		$any = false;
		foreach(self::SIDES as $face => $name){
			$grows = $this->side($name) !== "none" && $above->getSide($face)->getSupportType(Facing::opposite($face)) === SupportType::FULL && mt_rand(0, 1) === 1;
			$sides[self::SIDE . $name] = $grows ? "short" : "none";
			$any = $any || $grows;
		}
		if(!$any){
			return false;
		}
		$world = $this->position->getWorld();
		$world->setBlock($above->position, $this->withProperties($sides));
		$world->setBlock($this->position, $this->connected());
		return true;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!$item instanceof Fertilizer || !$this->isPale() || $this->isUpper() || !$this->grow()){
			return false;
		}
		$item->pop();
		$this->position->getWorld()->addParticle($this->position->add(0.5, 0.5, 0.5), new HappyVillagerParticle());
		return true;
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		if(!$this->supported($this->getSide(Facing::DOWN))){
			$world->useBreakOn($this->position);
			return;
		}
		if(!$this->isPale()){
			return;
		}
		if(!$this->isUpper()){
			$new = $this->connected();
		}else{
			$sides = [];
			$any = false;
			foreach(self::SIDES as $face => $name){
				$keep = $this->side($name) !== "none" && $this->getSide($face)->getSupportType(Facing::opposite($face)) === SupportType::FULL;
				$sides[self::SIDE . $name] = $keep ? "short" : "none";
				$any = $any || $keep;
			}
			if(!$any){
				$world->setBlock($this->position, VanillaBlocks::AIR());
				return;
			}
			$new = $this->withProperties($sides);
		}
		if($new->getStateId() !== $this->getStateId()){
			$world->setBlock($this->position, $new);
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return $this->isUpper() ? [] : parent::getDropsForCompatibleTool($item);
	}
}
