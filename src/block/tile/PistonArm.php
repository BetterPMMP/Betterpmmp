<?php

/*
 * BetterPMMP - piston block entity (renders the piston head on Bedrock clients).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\tile;

use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;

class PistonArm extends Spawnable{

	public const STATE_RETRACTED = 0;
	public const STATE_EXTENDING = 1;
	public const STATE_EXTENDED = 2;
	public const STATE_RETRACTING = 3;

	private int $state = self::STATE_RETRACTED;
	private float $progress = 0.0;
	private float $lastProgress = 0.0;
	private bool $sticky = false;
	/** @var Vector3[] where the blocks being moved came from */
	private array $attached = [];
	/** @var Vector3[] blocks broken by the current move */
	private array $broken = [];
	private int $halves = 0;

	public function getState() : int{ return $this->state; }

	public function isSticky() : bool{ return $this->sticky; }

	public function setSticky(bool $sticky) : void{ $this->sticky = $sticky; }

	public function isExtended() : bool{
		return $this->state === self::STATE_EXTENDED || $this->state === self::STATE_EXTENDING;
	}

	public function isMoving() : bool{
		return $this->state === self::STATE_EXTENDING || $this->state === self::STATE_RETRACTING;
	}

	/** @return Vector3[] where the blocks of the current move came from */
	public function getAttached() : array{ return $this->attached; }

	/**
	 * Starts extending or retracting; the client plays the animation from this.
	 * @param Vector3[] $attached
	 * @param Vector3[] $broken
	 */
	public function startMove(bool $extending, array $attached, array $broken) : void{
		$this->state = $extending ? self::STATE_EXTENDING : self::STATE_RETRACTING;
		$this->progress = $this->lastProgress = $extending ? 0.0 : 1.0;
		$this->halves = 0;
		$this->attached = $attached;
		$this->broken = $broken;
		$this->clearSpawnCompoundCache();
	}

	/** Another half of the move is done (server side only, the client counts itself). */
	public function advance() : void{ ++$this->halves; }

	/** Halves of the current move that are done, 0 to 2. */
	public function getHalves() : int{ return $this->halves; }

	public function finishMove() : void{
		$extended = $this->isExtended();
		$this->state = $extended ? self::STATE_EXTENDED : self::STATE_RETRACTED;
		$this->progress = $this->lastProgress = $extended ? 1.0 : 0.0;
		$this->attached = $this->broken = [];
		$this->clearSpawnCompoundCache();
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$this->state = $nbt->getByte("State", self::STATE_RETRACTED);
		// a piston saved mid-move finishes the move on load
		if($this->state === self::STATE_EXTENDING){
			$this->state = self::STATE_EXTENDED;
		}elseif($this->state === self::STATE_RETRACTING){
			$this->state = self::STATE_RETRACTED;
		}
		$this->progress = $this->lastProgress = $this->state === self::STATE_EXTENDED ? 1.0 : 0.0;
		$this->sticky = $nbt->getByte("Sticky", 0) !== 0;
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$this->writeCommon($nbt);
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$this->writeCommon($nbt);
	}

	private function writeCommon(CompoundTag $nbt) : void{
		$nbt->setByte("State", $this->state);
		$nbt->setByte("NewState", $this->state);
		$nbt->setFloat("Progress", $this->progress);
		$nbt->setFloat("LastProgress", $this->lastProgress);
		$nbt->setByte("Sticky", $this->sticky ? 1 : 0);
		$nbt->setByte("isMovable", $this->isMoving() ? 0 : 1);
		$nbt->setTag("AttachedBlocks", self::positions($this->attached));
		$nbt->setTag("BreakBlocks", self::positions($this->broken));
	}

	/** @param Vector3[] $list */
	private static function positions(array $list) : ListTag{
		$tags = [];
		foreach($list as $pos){
			$tags[] = new IntTag($pos->getFloorX());
			$tags[] = new IntTag($pos->getFloorY());
			$tags[] = new IntTag($pos->getFloorZ());
		}
		return new ListTag($tags, NBT::TAG_Int);
	}
}
