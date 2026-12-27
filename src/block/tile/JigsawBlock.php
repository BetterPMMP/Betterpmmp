<?php

/*
 * BetterPMMP - data of jigsaw blocks
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\tile;

use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use function mb_substr;

class JigsawBlock extends Spawnable{
	private const STRINGS = ["name" => "minecraft:empty", "target" => "minecraft:empty", "target_pool" => "minecraft:empty", "final_state" => "minecraft:air", "joint" => "rollable"];
	private const INTS = ["selection_priority" => 0, "placement_priority" => 0];
	private const MAX_LENGTH = 512;

	/** @var array<string, string> */
	private array $strings = self::STRINGS;
	/** @var array<string, int> */
	private array $ints = self::INTS;

	/** @return array<string, string|int> */
	public function getSettings() : array{
		return $this->strings + $this->ints;
	}

	/** Takes over the known fields, whatever else is in there is ignored. */
	public function setSettings(CompoundTag $nbt) : void{
		$this->readSaveData($nbt);
		$this->clearSpawnCompoundCache();
	}

	public function readSaveData(CompoundTag $nbt) : void{
		foreach(self::STRINGS as $key => $default){
			try{
				$this->strings[$key] = mb_substr($nbt->getString($key, $this->strings[$key]), 0, self::MAX_LENGTH);
			}catch(NbtException){
				$this->strings[$key] = $default;
			}
		}
		foreach(self::INTS as $key => $default){
			try{
				$this->ints[$key] = $nbt->getInt($key, $this->ints[$key]);
			}catch(NbtException){
				$this->ints[$key] = $default;
			}
		}
	}

	private function write(CompoundTag $nbt) : void{
		foreach($this->strings as $key => $value){
			$nbt->setString($key, $value);
		}
		foreach($this->ints as $key => $value){
			$nbt->setInt($key, $value);
		}
	}

	protected function writeSaveData(CompoundTag $nbt) : void{ $this->write($nbt); }

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{ $this->write($nbt); }
}
