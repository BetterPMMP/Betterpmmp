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

use pocketmine\block\utils\DirectionalRedstoneSource;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\HorizontalFacingTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\RedstoneSignalEmitter;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\sound\RedstonePowerOffSound;
use pocketmine\world\sound\RedstonePowerOnSound;

class TripwireHook extends Flowable implements HorizontalFacing, RedstoneSignalEmitter, DirectionalRedstoneSource{
	use HorizontalFacingTrait;

	/** The longest line: 40 blocks of string between two hooks. */
	private const MAX_LENGTH = 41;
	/** Ticks a hook stays on after its string was torn. */
	private const TORN_TICKS = 10;

	protected bool $connected = false;
	protected bool $powered = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->bool($this->connected);
		$w->bool($this->powered);
	}

	public function isConnected() : bool{ return $this->connected; }

	/** @return $this */
	public function setConnected(bool $connected) : self{
		$this->connected = $connected;
		return $this;
	}

	public function isPowered() : bool{ return $this->powered; }

	/** @return $this */
	public function setPowered(bool $powered) : self{
		$this->powered = $powered;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if(Facing::axis($face) !== Axis::Y && $blockReplace->getAdjacentSupportType(Facing::opposite($face))->hasCenterSupport()){
			$this->facing = $face;
			return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
		}
		return false;
	}

	public function onPostPlace() : void{
		$this->refresh(false);
	}

	public function onNearbyBlockChange() : void{
		if(!$this->getAdjacentSupportType(Facing::opposite($this->facing))->hasCenterSupport()){
			$this->position->getWorld()->useBreakOn($this->position);
			return;
		}
		$this->refresh(true);
	}

	public function onScheduledUpdate() : void{
		$this->refresh(false);
	}

	public function getWeakPowerTowards(int $face) : int{
		return $this->powered ? 15 : 0;
	}

	public function getStrongPowerTowards(int $face) : int{
		return $this->powered && $face === Facing::opposite($this->facing) ? 15 : 0;
	}

	/**
	 * Looks along the string for the hook at the other end and brings both and the string between them up to date.
	 *
	 * @param bool $torn whether a hook that is on may stay on for a moment when the line is gone
	 */
	public function refresh(bool $torn) : void{
		$world = $this->position->getWorld();
		$strings = [];
		$other = null;
		$triggered = false;
		for($i = 1; $i <= self::MAX_LENGTH; ++$i){
			$block = RedstonePower::at($world, $this->position->getSide($this->facing, $i));
			if($block instanceof Tripwire){
				$strings[] = $block;
				$triggered = $triggered || ($block->isTriggered() && !$block->isDisarmed());
			}else{
				if($block instanceof TripwireHook && $block->facing === Facing::opposite($this->facing) && $i > 1){
					$other = $block;
				}elseif($block === null){
					return; //goes on in a chunk that is not loaded
				}
				break;
			}
		}
		$connected = $other !== null;
		foreach($strings as $string){
			if($string->isConnected() !== $connected){
				$world->setBlock($string->position, $string->setConnected($connected), false);
			}
		}
		if(!$connected && $torn && $this->powered){
			$world->scheduleDelayedBlockUpdate($this->position, self::TORN_TICKS);
			return;
		}
		$other?->change(true, $triggered);
		$this->change($connected, $connected && $triggered);
	}

	private function change(bool $connected, bool $powered) : void{
		if($connected === $this->connected && $powered === $this->powered){
			return;
		}
		$world = $this->position->getWorld();
		if($powered !== $this->powered){
			$world->addSound($this->position->add(0.5, 0.5, 0.5), $powered ? new RedstonePowerOnSound() : new RedstonePowerOffSound());
		}
		$this->connected = $connected;
		$this->powered = $powered;
		$world->setBlock($this->position, $this);
	}
}
