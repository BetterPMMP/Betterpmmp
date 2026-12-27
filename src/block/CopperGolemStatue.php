<?php

/*
 * BetterPMMP - copper golem statues.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\tile\CopperGolemStatue as TileCopperGolemStatue;
use pocketmine\block\utils\CopperGolemPose;
use pocketmine\block\utils\CopperMaterial;
use pocketmine\block\utils\CopperOxidation;
use pocketmine\block\utils\CopperTrait;
use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\entity\CopperGolem;
use pocketmine\entity\Location;
use pocketmine\item\Axe;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\sound\ScrapeSound;

/**
 * What an oxidised copper golem turns into. Right-click changes the pose, an axe scrapes it
 * and wakes the golem up again once there is no oxidation left.
 */
class CopperGolemStatue extends Transparent implements CopperMaterial, HorizontalFacing{
	use FacesOppositePlacingPlayerTrait;
	use CopperTrait{
		onInteract as private onCopperInteract;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(3 / 16, 0, 3 / 16)->trim(Facing::UP, 2 / 16)];
	}

	private function getStatueTile() : ?TileCopperGolemStatue{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if($tile === null){ //placed before statues had poses
			$world->addTile($tile = new TileCopperGolemStatue($world, $this->position->asVector3()));
		}
		return $tile instanceof TileCopperGolemStatue ? $tile : null;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Axe && !$this->isWaxed() && $this->getOxidation() === CopperOxidation::NONE){
			$this->wakeUp();
			$item->applyDamage(1);
			return true;
		}
		if($item instanceof Axe || ($item->getTypeId() === ItemTypeIds::HONEYCOMB && !$this->isWaxed())){
			return $this->onCopperInteract($item, $face, $clickVector, $player, $returnedItems);
		}
		$tile = $this->getStatueTile();
		if($tile !== null){
			$tile->setPose($tile->getPose()->next());
			$this->position->getWorld()->setBlock($this->position, $this); //send the block entity again
		}
		return true;
	}

	private function wakeUp() : void{
		$world = $this->position->getWorld();
		$data = $this->getStatueTile()?->getGolemData();
		$yaw = match($this->facing){
			Facing::WEST => 90.0,
			Facing::NORTH => 180.0,
			Facing::EAST => 270.0,
			default => 0.0
		};
		$world->addSound($this->position, new ScrapeSound());
		$world->setBlock($this->position, VanillaBlocks::AIR());
		$golem = new CopperGolem(new Location($this->position->x + 0.5, $this->position->y, $this->position->z + 0.5, $world, $yaw, 0.0), $data);
		$golem->setOxidation(CopperOxidation::NONE);
		$golem->spawnToAll();
		$golem->playSpawnSound();
	}

	/** The pose as a number: what a comparator reads minus one. */
	public function getPose() : CopperGolemPose{
		return $this->getStatueTile()?->getPose() ?? CopperGolemPose::STANDING;
	}
}
