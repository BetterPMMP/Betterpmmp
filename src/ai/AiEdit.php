<?php

/*
 * BetterPMMP - changes to a world made by one call, with everything needed to undo them.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Tile;
use pocketmine\block\tile\TileFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\world\World;
use function array_keys;
use function intdiv;
use function max;
use function min;
use function pack;
use function strlen;
use function substr;
use function unpack;

final class AiEdit{
	/** bytes per changed block: x, y, z, block, liquid */
	private const ENTRY = 20;

	private string $before = "";
	/** @var array<int, CompoundTag> number of the change => block entity that was there */
	private array $tiles = [];
	/** @var array<int, true> */
	private array $chunks = [];
	private float $time;
	/** @var array{int, int, int, int, int, int}|null */
	private ?array $bounds = null;

	public function __construct(
		public readonly World $world,
		public readonly string $label,
		private bool $record = true
	){
		$this->time = \microtime(true);
	}

	public function count() : int{ return intdiv(strlen($this->before), self::ENTRY); }

	public function bytes() : int{ return strlen($this->before); }

	public function age() : int{ return (int) (\microtime(true) - $this->time); }

	/** Sets a block without updating its neighbours: nothing falls, breaks off or starts to flow while building. */
	public function set(int $x, int $y, int $z, Block $block, ?CompoundTag $tile = null) : void{
		$world = $this->world;
		if(!$world->isInWorld($x, $y, $z)){
			return;
		}
		$old = $world->getBlockAt($x, $y, $z, true, false);
		$liquid = $world->getLiquidAt($x, $y, $z);
		$oldTile = $world->getTileAt($x, $y, $z);
		if($tile === null && $oldTile === null && $liquid === null && $old->getStateId() === $block->getStateId()){
			return;
		}
		if($this->record){
			if($oldTile !== null){
				$this->tiles[$this->count()] = $oldTile->saveNBT();
			}
			$this->before .= pack("V5", $x, $y, $z, $old->getStateId(), $liquid?->getStateId() ?? Block::EMPTY_STATE_ID);
		}
		if($oldTile instanceof Container){
			$oldTile->getRealInventory()->clearAll(); //replaced, not dropped
		}
		if($liquid !== null){
			$world->setLiquidAt($x, $y, $z, null);
		}
		$world->setBlockAt($x, $y, $z, $block, false);
		$this->chunks[World::chunkHash($x >> 4, $z >> 4)] = true;
		$b = $this->bounds ?? [$x, $y, $z, $x, $y, $z];
		$this->bounds = [min($b[0], $x), min($b[1], $y), min($b[2], $z), max($b[3], $x), max($b[4], $y), max($b[5], $z)];
		if($tile !== null){
			$this->putTile($x, $y, $z, $tile);
		}
	}

	private function putTile(int $x, int $y, int $z, CompoundTag $nbt) : void{
		$created = $this->world->getTileAt($x, $y, $z);
		if($created !== null){
			$this->world->removeTile($created);
			$created->close();
		}
		$nbt = (clone $nbt)->setInt(Tile::TAG_X, $x)->setInt(Tile::TAG_Y, $y)->setInt(Tile::TAG_Z, $z);
		try{
			$tile = TileFactory::getInstance()->createFromData($this->world, $nbt);
			if($tile !== null){
				$this->world->addTile($tile);
			}
		}catch(\Throwable){
			//damaged data: the block stays without it
		}
	}

	/** The area that was changed; null if nothing was. */
	public function area() : ?AiBox{
		return $this->bounds === null ? null : AiBox::of(...$this->bounds);
	}

	/** @return array{int, int, int, int, int} */
	private function entry(int $i) : array{
		/** @var array{1: int, 2: int, 3: int, 4: int, 5: int} $v */
		$v = unpack("V5", substr($this->before, $i * self::ENTRY, self::ENTRY));
		$signed = static fn(int $value) : int => $value >= 0x80000000 ? $value - 0x100000000 : $value;
		return [$signed($v[1]), $signed($v[2]), $signed($v[3]), $v[4], $v[5]];
	}

	/**
	 * Puts back what was there, last change first.
	 *
	 * @return \Generator<int, mixed, mixed, int> number of blocks
	 */
	public function undo(AiContext $context) : \Generator{
		$registry = RuntimeBlockStateRegistry::getInstance();
		foreach(array_keys($this->chunks) as $hash){
			World::getXZ($hash, $x, $z);
			yield from $context->loadChunks($this->world, $x, $z, $x, $z);
		}
		$restore = new self($this->world, "undo", false);
		try{
			for($i = $this->count() - 1; $i >= 0; --$i){
				[$x, $y, $z, $state, $liquid] = $this->entry($i);
				$restore->set($x, $y, $z, $registry->fromStateId($state), $this->tiles[$i] ?? null);
				if($liquid !== Block::EMPTY_STATE_ID){
					$this->world->setLiquidAt($x, $y, $z, $registry->fromStateId($liquid));
				}
				if($i % 16 === 0){
					yield;
				}
			}
		}finally{
			$restore->finish();
		}
		return $this->count();
	}

	/** The light of the changed chunks is calculated again at the end instead of after every block. */
	public function finish() : void{
		if(!$this->world->isLoaded()){
			return;
		}
		$around = [];
		foreach(array_keys($this->chunks) as $hash){
			World::getXZ($hash, $x, $z);
			\pocketmine\network\mcpe\JavaLight::blockChanged($this->world, $x << 4, $z << 4);
			for($dx = -1; $dx <= 1; ++$dx){
				for($dz = -1; $dz <= 1; ++$dz){
					$around[World::chunkHash($x + $dx, $z + $dz)] = true;
				}
			}
		}
		foreach(array_keys($around) as $hash){
			World::getXZ($hash, $x, $z);
			$this->world->recalculateLight($x, $z);
		}
	}
}
