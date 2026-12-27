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

use pocketmine\item\Item;
use pocketmine\item\Record;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\world\Position;
use pocketmine\world\sound\RecordStopSound;
use function floor;
use function microtime;
use function str_starts_with;
use function strtoupper;
use function substr;

class Jukebox extends Spawnable{
	private const TAG_RECORD = "RecordItem"; //Item CompoundTag

	private ?Record $record = null;

	/** seconds each disc plays; mobs dance until the music is over */
	private const LENGTHS = ["DISK_13" => 178, "DISK_5" => 178, "DISK_CAT" => 185, "DISK_BLOCKS" => 345, "DISK_CHIRP" => 185, "DISK_CREATOR" => 176, "DISK_CREATOR_MUSIC_BOX" => 73, "DISK_FAR" => 174, "DISK_LAVA_CHICKEN" => 134, "DISK_MALL" => 197, "DISK_MELLOHI" => 96, "DISK_OTHERSIDE" => 195,
		"DISK_PIGSTEP" => 148, "DISK_PRECIPICE" => 299, "DISK_RELIC" => 218, "DISK_STAL" => 150, "DISK_STRAD" => 188, "DISK_WARD" => 251, "DISK_11" => 71, "DISK_WAIT" => 238, "DISK_TEARS" => 175];
	private float $playingUntil = 0.0;

	/** Seconds the sound of a music disc ("record.cat") plays; null for other sounds. */
	public static function lengthOf(string $sound) : ?int{
		return str_starts_with($sound, "record.") ? self::LENGTHS["DISK_" . strtoupper(substr($sound, 7))] ?? null : null;
	}

	/** BetterPMMP: remembers that the music starts now (null = stops). */
	public function markPlaying(?Record $record) : void{
		$this->playingUntil = $record === null ? 0.0 : microtime(true) + (self::LENGTHS[$record->getRecordType()->name] ?? 180);
	}

	/** Whether a jukebox plays within this distance. */
	public static function isPlayingNear(Position $pos, float $range) : bool{
		$world = $pos->getWorld();
		$now = microtime(true);
		for($cx = (int) floor($pos->x - $range) >> 4; $cx <= (int) floor($pos->x + $range) >> 4; ++$cx){
			for($cz = (int) floor($pos->z - $range) >> 4; $cz <= (int) floor($pos->z + $range) >> 4; ++$cz){
				foreach($world->getChunk($cx, $cz)?->getTiles() ?? [] as $tile){
					if($tile instanceof self && $tile->playingUntil > $now && $tile->getPosition()->distanceSquared($pos) <= $range * $range){
						return true;
					}
				}
			}
		}
		return false;
	}

	public function getRecord() : ?Record{
		return $this->record;
	}

	public function setRecord(?Record $record) : void{
		$this->record = $record;
	}

	public function readSaveData(CompoundTag $nbt) : void{
		if(($tag = $nbt->getCompoundTag(self::TAG_RECORD)) !== null){
			$record = Item::safeNbtDeserialize($tag, "Jukebox ($this->position) record");
			if($record instanceof Record){
				$this->record = $record;
			}
		}
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		if($this->record !== null){
			$nbt->setTag(self::TAG_RECORD, $this->record->nbtSerialize());
		}
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		//this is needed for the note particles to show on the client side
		if($this->record !== null){
			$nbt->setTag(self::TAG_RECORD, TypeConverter::getInstance()->getItemTranslator()->toNetworkNbt($this->record));
		}
	}

	protected function onBlockDestroyedHook() : void{
		$this->position->getWorld()->addSound($this->position, new RecordStopSound());
	}
}
