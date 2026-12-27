<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\RedstonePower;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\item\Shears;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;

class Tripwire extends Flowable{
	protected bool $triggered = false;
	protected bool $suspended = false; //unclear usage, makes hitbox bigger if set
	protected bool $connected = false;
	protected bool $disarmed = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->triggered);
		$w->bool($this->suspended);
		$w->bool($this->connected);
		$w->bool($this->disarmed);
	}

	public function isTriggered() : bool{ return $this->triggered; }

	/** @return $this */
	public function setTriggered(bool $triggered) : self{
		$this->triggered = $triggered;
		return $this;
	}

	public function isSuspended() : bool{ return $this->suspended; }

	/** @return $this */
	public function setSuspended(bool $suspended) : self{
		$this->suspended = $suspended;
		return $this;
	}

	public function isConnected() : bool{ return $this->connected; }

	/** @return $this */
	public function setConnected(bool $connected) : self{
		$this->connected = $connected;
		return $this;
	}

	public function isDisarmed() : bool{ return $this->disarmed; }

	/** @return $this */
	public function setDisarmed(bool $disarmed) : self{
		$this->disarmed = $disarmed;
		return $this;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		if(!$this->triggered){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 0);
		}
		return true;
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		//tight string hangs a little above the ground, loose string takes the lower half of its block
		$box = AxisAlignedBB::one()->trim(Facing::UP, $this->connected ? 27 / 32 : 1 / 2)->offset($this->position->x, $this->position->y, $this->position->z);
		$touched = false;
		foreach($world->getNearbyEntities($box) as $entity){
			if(!$entity instanceof Player || !$entity->isSpectator()){
				$touched = true;
				break;
			}
		}
		if($touched !== $this->triggered){
			$world->setBlock($this->position, $this->setTriggered($touched));
			$this->tellHooks(false);
		}
		if($touched){
			$world->scheduleDelayedBlockUpdate($this->position, 10);
		}
	}

	public function onPostPlace() : void{
		$this->tellHooks(false);
	}

	public function onBreak(Item $item, ?Player $player = null, array &$returnedItems = []) : bool{
		if($this->connected){
			//cut with shears it stays silent, torn it sets off whatever it is tied to
			if($item instanceof Shears){
				$this->disarmed = true;
			}else{
				$this->triggered = true;
			}
			$this->position->getWorld()->setBlock($this->position, $this, false);
			$this->tellHooks(false);
		}
		$hooks = $this->findHooks();
		$result = parent::onBreak($item, $player, $returnedItems);
		foreach($hooks as $position){
			$hook = $this->position->getWorld()->getBlock($position);
			if($hook instanceof TripwireHook){
				$hook->refresh(true);
			}
		}
		return $result;
	}

	public function onNearbyBlockChange() : void{
		if($this->connected){
			$this->tellHooks(true); //the string beside it may be gone
		}
	}

	private function tellHooks(bool $torn) : void{
		$world = $this->position->getWorld();
		foreach($this->findHooks() as $position){
			$hook = $world->getBlock($position);
			if($hook instanceof TripwireHook){
				$hook->refresh($torn);
			}
		}
	}

	/** @return list<Vector3> the hooks at the ends of the lines this string belongs to */
	private function findHooks() : array{
		$world = $this->position->getWorld();
		$result = [];
		foreach(Facing::HORIZONTAL as $side){
			for($i = 1; $i <= 40; ++$i){
				$block = RedstonePower::at($world, $this->position->getSide($side, $i));
				if($block instanceof Tripwire){
					continue;
				}
				if($block instanceof TripwireHook && $block->getFacing() === Facing::opposite($side)){
					$result[] = $block->getPosition()->asVector3();
				}
				break;
			}
		}
		return $result;
	}

	public function asItem() : Item{
		return VanillaItems::STRING();
	}
}
