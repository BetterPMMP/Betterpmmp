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

namespace pocketmine\block\tile;

use pocketmine\block\CyclingPotentSulfur;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\world\World;

/**
 * Holds the phase-shift countdown at runtime only ({@see CyclingPotentSulfur});
 * unlike Java Edition, this is not persisted to disk on Bedrock.
 */
final class PotentSulfur extends Tile{

	private const WAKE_TICKS = 10;

	private int $heartbeatsUntilPhaseShift = 0;

	/** The clock of a geyser is a scheduled update, and those are not saved: it starts again with the chunk. */
	public function __construct(World $world, Vector3 $pos){
		parent::__construct($world, $pos);
		$world->scheduleDelayedBlockUpdate($pos, self::WAKE_TICKS);
	}

	public function readSaveData(CompoundTag $nbt) : void{
		//NOOP
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		//NOOP
	}

	public function getHeartbeatsUntilPhaseShift() : int{ return $this->heartbeatsUntilPhaseShift; }

	public function setHeartbeatsUntilPhaseShift(int $heartbeats) : void{
		$this->heartbeatsUntilPhaseShift = $heartbeats;
	}
}
