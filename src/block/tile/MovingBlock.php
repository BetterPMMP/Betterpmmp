<?php

/*
 * BetterPMMP - block entity of a block that is being moved by a piston.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\tile;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\block\BlockStateSerializeException;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function max;

/** The block (and its block entity) a piston is moving, in the Bedrock "MovingBlock" format. */
class MovingBlock extends Spawnable{

	private const TAG_BLOCK = "movingBlock";
	private const TAG_EXTRA = "movingBlockExtra";
	private const TAG_ENTITY = "movingEntity";
	private const TAG_EXPANDING = "expanding";

	private int $stateId = Block::EMPTY_STATE_ID;
	private ?CompoundTag $tileData = null;
	private ?CompoundTag $tileSpawnData = null;
	private bool $expanding = false;
	private bool $consumerPowered = false;
	private int $pistonX = 0;
	private int $pistonY = -1;
	private int $pistonZ = 0;
	/** Server tick at which the block puts itself down if the piston did not; 0 after loading. */
	private int $dueTick = 0;

	/**
	 * @param CompoundTag|null $tileData      saved data of the block entity
	 * @param CompoundTag|null $tileSpawnData what the client is told about the block entity
	 */
	public function setMoved(Block $block, ?CompoundTag $tileData, ?CompoundTag $tileSpawnData, Vector3 $piston, bool $expanding, bool $consumerPowered, int $dueTick) : void{
		$this->stateId = $block->getStateId();
		$this->tileData = $tileData;
		$this->tileSpawnData = $tileSpawnData;
		$this->expanding = $expanding;
		$this->consumerPowered = $consumerPowered;
		$this->pistonX = $piston->getFloorX();
		$this->pistonY = $piston->getFloorY();
		$this->pistonZ = $piston->getFloorZ();
		$this->dueTick = $dueTick;
		$this->clearSpawnCompoundCache();
	}

	public function getMovedBlock() : Block{
		return RuntimeBlockStateRegistry::getInstance()->fromStateId($this->stateId);
	}

	public function getMovedTileData() : ?CompoundTag{ return $this->tileData; }

	public function wasConsumerPowered() : bool{ return $this->consumerPowered; }

	public function getTicksLeft() : int{
		return max(0, $this->dueTick - $this->position->getWorld()->getServer()->getTick());
	}

	/** @return AxisAlignedBB[] */
	public function getMovedCollisionBoxes() : array{
		$block = $this->getMovedBlock();
		$block->position($this->position->getWorld(), $this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ());
		$boxes = [];
		foreach($block->getCollisionBoxes() as $box){
			$boxes[] = $box->offsetCopy(-$this->position->x, -$this->position->y, -$this->position->z);
		}
		return $boxes;
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$state = $nbt->getCompoundTag(self::TAG_BLOCK);
		if($state !== null){
			try{
				$data = GlobalBlockStateHandlers::getUpgrader()->upgradeBlockStateNbt($state);
				$this->stateId = GlobalBlockStateHandlers::getDeserializer()->deserialize($data);
			}catch(BlockStateDeserializeException){
				$this->stateId = Block::EMPTY_STATE_ID;
			}
		}
		$this->tileData = $nbt->getCompoundTag(self::TAG_ENTITY);
		$this->expanding = $nbt->getByte(self::TAG_EXPANDING, 0) !== 0;
		$this->pistonX = $nbt->getInt("pistonPosX", 0);
		$this->pistonY = $nbt->getInt("pistonPosY", -1);
		$this->pistonZ = $nbt->getInt("pistonPosZ", 0);
		$this->dueTick = 0;
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$serializer = GlobalBlockStateHandlers::getSerializer();
		try{
			$nbt->setTag(self::TAG_BLOCK, $serializer->serialize($this->stateId)->toNbt());
		}catch(BlockStateSerializeException){
			$nbt->setTag(self::TAG_BLOCK, $serializer->serialize(Block::EMPTY_STATE_ID)->toNbt());
		}
		$nbt->setTag(self::TAG_EXTRA, $serializer->serialize(Block::EMPTY_STATE_ID)->toNbt());
		if($this->tileData !== null){
			$nbt->setTag(self::TAG_ENTITY, clone $this->tileData);
		}
		$this->writePiston($nbt);
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		$nbt->setTag(self::TAG_BLOCK, $translator->internalIdToNetworkStateData($this->stateId)->toVanillaNbt());
		$nbt->setTag(self::TAG_EXTRA, $translator->internalIdToNetworkStateData(Block::EMPTY_STATE_ID)->toVanillaNbt());
		if($this->tileSpawnData !== null){
			$nbt->setTag(self::TAG_ENTITY, clone $this->tileSpawnData);
		}
		$this->writePiston($nbt);
	}

	private function writePiston(CompoundTag $nbt) : void{
		$nbt->setByte(self::TAG_EXPANDING, $this->expanding ? 1 : 0);
		$nbt->setByte("isMovable", 1);
		$nbt->setInt("pistonPosX", $this->pistonX);
		$nbt->setInt("pistonPosY", $this->pistonY);
		$nbt->setInt("pistonPosZ", $this->pistonZ);
	}
}
