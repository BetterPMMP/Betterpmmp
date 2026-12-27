<?php

/*
 * BetterPMMP - block that is being moved by a piston.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\tile\MovingBlock as MovingBlockTile;

/**
 * Stands in for a block while a piston moves it (minecraft:moving_block). The tile holds the moved block and
 * its block entity; the client draws it sliding. The piston puts the block down after the move. If the piston
 * is gone by then, or the chunk was unloaded in between, the moving block puts itself down.
 */
class VanillaMovingBlock extends GenericBedrockBlock{

	public function tile() : ?MovingBlockTile{
		$tile = $this->position->isValid() ? $this->position->getWorld()->getTile($this->position) : null;
		return $tile instanceof MovingBlockTile ? $tile : null;
	}

	/** The collision boxes depend on the tile. Overriding this makes the world ask the block for them. */
	public function readStateFromWorld() : Block{
		parent::readStateFromWorld();
		return $this;
	}

	public function canBeReplaced() : bool{
		return false;
	}

	public function isTransparent() : bool{
		return true;
	}

	protected function recalculateCollisionBoxes() : array{
		return $this->tile()?->getMovedCollisionBoxes() ?? [];
	}

	public function onScheduledUpdate() : void{
		$tile = $this->tile();
		$wait = $tile === null ? 0 : $tile->getTicksLeft();
		if($wait > 0){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, $wait);
		}else{
			$this->finish();
		}
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$this->onScheduledUpdate();
	}

	/** Puts the moved block down at this position. */
	public function finish() : void{
		$world = $this->position->getWorld();
		$tile = $this->tile();
		$block = $tile?->getMovedBlock() ?? VanillaBlocks::AIR();
		$data = $tile?->getMovedTileData();
		$consumerPowered = $tile?->wasConsumerPowered() ?? false;
		if($block instanceof VanillaObserver){
			$block = $block->setPowered(false);
		}
		$world->setBlock($this->position, $block);
		if($data !== null){
			$newTile = $world->getTile($this->position);
			if($newTile !== null){
				$newTile->readSaveData($data);
				if($newTile instanceof tile\Spawnable){
					$newTile->clearSpawnCompoundCache();
				}
			}
		}
		if($consumerPowered){
			utils\RedstonePower::consumerEdge($this->position, $world, true);
		}
		$placed = $world->getBlock($this->position);
		if($placed instanceof VanillaObserver){
			$placed->onMovedByPiston();
		}
	}
}
