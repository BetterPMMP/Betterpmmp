<?php

/*
 * BetterPMMP - pose and sleeping golem of a copper golem statue.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\tile;

use pocketmine\block\utils\CopperGolemPose;
use pocketmine\nbt\tag\CompoundTag;

class CopperGolemStatue extends Spawnable{
	public const TAG_POSE = "Pose";
	public const TAG_GOLEM = "BetterPMMPGolem";

	private CopperGolemPose $pose = CopperGolemPose::STANDING;
	private ?CompoundTag $golem = null;

	public function getPose() : CopperGolemPose{ return $this->pose; }

	public function setPose(CopperGolemPose $pose) : void{
		$this->pose = $pose;
		$this->clearSpawnCompoundCache();
	}

	/** Name and other data of the golem that became this statue. */
	public function getGolemData() : ?CompoundTag{ return $this->golem === null ? null : clone $this->golem; }

	public function setGolemData(?CompoundTag $golem) : void{ $this->golem = $golem === null ? null : clone $golem; }

	public function readSaveData(CompoundTag $nbt) : void{
		$this->pose = CopperGolemPose::cases()[$nbt->getInt(self::TAG_POSE, 0)] ?? CopperGolemPose::STANDING;
		$this->golem = $nbt->getCompoundTag(self::TAG_GOLEM);
	}

	private function poseNumber() : int{
		foreach(CopperGolemPose::cases() as $i => $pose){
			if($pose === $this->pose){
				return $i;
			}
		}
		return 0;
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_POSE, $this->poseNumber());
		if($this->golem !== null){
			$nbt->setTag(self::TAG_GOLEM, clone $this->golem);
		}
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_POSE, $this->poseNumber());
	}
}
