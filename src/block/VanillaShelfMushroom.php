<?php

/*
 * BetterPMMP - shelf mushrooms
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\SupportType;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\particle\HappyVillagerParticle;
use function array_search;

/** Shelf mushroom: sits on the side of a block, bone meal makes it big, who falls on it bounces and is hurt only half. */
class VanillaShelfMushroom extends GenericBedrockBlock{
	private const DIRECTIONS = [Facing::NORTH => "north", Facing::SOUTH => "south", Facing::WEST => "west", Facing::EAST => "east"];

	public function isLarge() : bool{ return (int) $this->getStateData()->getStates()["growth"]->getValue() === 1; }

	public function isSolid() : bool{ return false; }

	public function isTransparent() : bool{ return true; }

	public function getSupportType(int $facing) : SupportType{ return SupportType::NONE; }

	/** The side it looks to, away from its block. */
	private function facing() : int{
		$face = array_search((string) $this->getStateData()->getStates()["minecraft:cardinal_direction"]->getValue(), self::DIRECTIONS, true);
		return $face === false ? Facing::SOUTH : $face;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim($this->facing(), $this->isLarge() ? 0.25 : 0.5)->trim(Facing::UP, 0.5)->trim(Facing::DOWN, 0.25)];
	}

	private function held(Block $at, int $face) : bool{
		return $at->getSide(Facing::opposite($face))->getSupportType($face) === SupportType::FULL;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if(!isset(self::DIRECTIONS[$face]) || !$this->held($blockReplace, $face)){
			return false;
		}
		$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["minecraft:cardinal_direction" => self::DIRECTIONS[$face], "growth" => 0]));
		return true;
	}

	public function onNearbyBlockChange() : void{
		if(!$this->held($this, $this->facing())){
			$this->position->getWorld()->useBreakOn($this->position);
		}
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!$item instanceof Fertilizer || $this->isLarge()){
			return false;
		}
		if(BlockEventHelper::grow($this, $this->withProperties(["growth" => 1]), $player)){
			$item->pop();
			$this->position->getWorld()->addParticle($this->position->add(0.5, 0.5, 0.5), new HappyVillagerParticle());
		}
		return true;
	}

	public function onEntityLand(Entity $entity) : ?float{
		if($entity instanceof Living && $entity->isSneaking()){
			return null;
		}
		$entity->setFallDistance($entity->getFallDistance() / 2);
		return -$entity->getMotion()->y * 0.75;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [$this->asItem()->setCount($this->isLarge() ? 2 : 1)];
	}
}
