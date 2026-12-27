<?php

/*
 * BetterPMMP - the achievements of one player.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\achievement;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\player\Player;
use function array_filter;
use function array_keys;
use function count;
use function explode;
use function implode;
use function time;

final class PlayerAchievements{
	private const TAG_DONE = "BetterPMMPAchievements";
	private const TAG_PROGRESS = "BetterPMMPAchievementProgress";

	/** @var array<string, int> achievement id => time it was earned */
	private array $done = [];
	/** @var array<string, int> */
	private array $counts = [];
	/** @var array<string, array<string, true>> */
	private array $sets = [];
	/** @var array<int, true> item state IDs already looked at since the player joined */
	private array $seen = [];

	public function __construct(private readonly Player $player){}

	/** @internal */
	public function load(CompoundTag $nbt) : void{
		foreach($nbt->getCompoundTag(self::TAG_DONE)?->getValue() ?? [] as $id => $tag){
			if($tag instanceof LongTag){
				$this->done[(string) $id] = $tag->getValue();
			}
		}
		foreach($nbt->getCompoundTag(self::TAG_PROGRESS)?->getValue() ?? [] as $id => $tag){
			if($tag instanceof LongTag){
				$this->counts[(string) $id] = $tag->getValue();
			}elseif($tag instanceof StringTag){
				foreach(array_filter(explode(",", $tag->getValue()), fn(string $s) : bool => $s !== "") as $part){
					$this->sets[(string) $id][$part] = true;
				}
			}
		}
	}

	/** @internal */
	public function save(CompoundTag $nbt) : void{
		$done = CompoundTag::create();
		foreach($this->done as $id => $time){
			$done->setLong((string) $id, $time);
		}
		$progress = CompoundTag::create();
		foreach($this->counts as $id => $count){
			$progress->setLong((string) $id, $count);
		}
		foreach($this->sets as $id => $set){
			$progress->setString((string) $id, implode(",", array_keys($set)));
		}
		$nbt->setTag(self::TAG_DONE, $done);
		$nbt->setTag(self::TAG_PROGRESS, $progress);
	}

	public function has(string $id) : bool{ return isset($this->done[$id]); }

	/** @return array<string, int> achievement id => time it was earned */
	public function getAll() : array{ return $this->done; }

	public function getProgress(string $id) : int{
		return isset($this->sets[$id]) ? count($this->sets[$id]) : $this->counts[$id] ?? 0;
	}

	/** Gives the achievement at once, whatever the progress. Returns false if the player has it or a plugin said no. */
	public function award(string $id) : bool{
		$achievement = Achievements::get($id);
		if($achievement === null || isset($this->done[$id])){
			return false;
		}
		if(!Achievements::announce($this->player, $achievement)){
			return false;
		}
		$this->done[$id] = time();
		unset($this->counts[$id], $this->sets[$id]);
		return true;
	}

	/** Counts towards the goal of an achievement and gives it when the goal is reached. */
	public function add(string $id, int $amount = 1) : void{
		$achievement = Achievements::get($id);
		if($achievement === null || isset($this->done[$id])){
			return;
		}
		if(($this->counts[$id] ?? 0) + $amount >= $achievement->goal){
			$this->award($id);
		}else{
			$this->counts[$id] = ($this->counts[$id] ?? 0) + $amount;
		}
	}

	/** Like add(), but every key only counts once (biomes, wool colours ...). Keys must not contain a comma. */
	public function addUnique(string $id, string $key) : void{
		$achievement = Achievements::get($id);
		if($achievement === null || isset($this->done[$id]) || isset($this->sets[$id][$key])){
			return;
		}
		$this->sets[$id][$key] = true;
		if(count($this->sets[$id]) >= $achievement->goal){
			$this->award($id);
		}
	}

	public function revoke(string $id) : bool{
		$had = isset($this->done[$id]);
		unset($this->done[$id], $this->counts[$id], $this->sets[$id]);
		$this->seen = [];
		return $had;
	}

	/** @internal whether this kind of item is new since the player joined */
	public function see(int $itemStateId) : bool{
		if(isset($this->seen[$itemStateId])){
			return false;
		}
		return $this->seen[$itemStateId] = true;
	}
}
