<?php

/*
 * BetterPMMP - places structures during chunk population.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\world\generator\vanilla\BlockWriter;
use function array_slice;
use function array_values;
use function count;
use function hrtime;
use function intdiv;
use function spl_object_id;

/**
 * Holds the structure types of a dimension, caches their starts and draws
 * the parts of every structure that overlap a populated chunk.
 */
final class StructureManager{

	/** @var array<string, ?StructureStart> */
	private array $cache = [];
	private const CACHE_LIMIT = 512;

	/**
	 * @param Structure[] $structures
	 */
	public function __construct(
		private StructureContext $ctx,
		private array $structures
	){}

	public function getContext() : StructureContext{
		return $this->ctx;
	}

	/** @return Structure[] */
	public function getStructures() : array{
		return $this->structures;
	}

	private function start(Structure $structure, int $chunkX, int $chunkZ) : ?StructureStart{
		$key = $structure->getName() . ":" . $chunkX . ":" . $chunkZ;
		if(array_key_exists($key, $this->cache)){
			return $this->cache[$key];
		}
		if(count($this->cache) >= self::CACHE_LIMIT){
			$this->cache = [];
		}
		return $this->cache[$key] = $structure->buildStart($this->ctx, $chunkX, $chunkZ);
	}

	/** The start of a structure type at a start chunk, or null if none generates there. */
	public function startOf(string $name, int $chunkX, int $chunkZ) : ?StructureStart{
		foreach($this->structures as $structure){
			if($structure->getName() === $name){
				return $this->start($structure, $chunkX, $chunkZ);
			}
		}
		return null;
	}

	/** Chunks whose starts are remembered; mob spawning asks for the same chunks around players all the time. */
	private const CHUNK_CACHE_LIMIT = 16384;

	/** @var array<string, list<StructureStart>> "chunkX:chunkZ" => starts */
	private array $chunkCache = [];

	/**
	 * All structure starts overlapping a chunk. The layout only depends on the seed, so the result is remembered.
	 * @return StructureStart[]
	 */
	public function startsIn(int $chunkX, int $chunkZ) : array{
		$key = $chunkX . ":" . $chunkZ;
		if(isset($this->chunkCache[$key])){
			return $this->chunkCache[$key];
		}
		if(count($this->chunkCache) >= self::CHUNK_CACHE_LIMIT){
			$this->chunkCache = array_slice($this->chunkCache, self::CHUNK_CACHE_LIMIT >> 1, null, true); //drop the older half
		}
		return $this->chunkCache[$key] = $this->findStarts($chunkX, $chunkZ);
	}

	/** Nanoseconds per 50 ms that startsAround() may spend on laying out structures nobody asked for before. */
	private const LAYOUT_BUDGET = 5_000_000;
	private const AREA_CACHE_LIMIT = 256;

	private static int $budgetWindow = -1;
	private static int $budgetUsed = 0;

	/** @var array<string, list<StructureStart>> "chunkX:chunkZ:radius" => starts, only complete results */
	private array $areaCache = [];

	/**
	 * The structure starts overlapping a square of chunks, each once. Meant for the main thread: laying out a village
	 * takes a while, so new areas are worked through bit by bit. A start that is missing now is returned by a later call.
	 * @return list<StructureStart>
	 */
	public function startsAround(int $chunkX, int $chunkZ, int $radius) : array{
		$area = $chunkX . ":" . $chunkZ . ":" . $radius;
		if(isset($this->areaCache[$area])){
			return $this->areaCache[$area];
		}
		$window = intdiv(hrtime(true), 50_000_000);
		if(self::$budgetWindow !== $window){
			self::$budgetWindow = $window;
			self::$budgetUsed = 0;
		}
		$result = [];
		$complete = true;
		for($x = $chunkX - $radius; $x <= $chunkX + $radius; ++$x){
			for($z = $chunkZ - $radius; $z <= $chunkZ + $radius; ++$z){
				if(isset($this->chunkCache[$x . ":" . $z])){
					$starts = $this->chunkCache[$x . ":" . $z];
				}elseif(self::$budgetUsed < self::LAYOUT_BUDGET){
					$begin = hrtime(true);
					$starts = $this->startsIn($x, $z);
					self::$budgetUsed += hrtime(true) - $begin;
				}else{
					$complete = false;
					continue;
				}
				foreach($starts as $start){
					$result[spl_object_id($start)] = $start;
				}
			}
		}
		$result = array_values($result);
		if($complete){
			if(count($this->areaCache) >= self::AREA_CACHE_LIMIT){
				$this->areaCache = array_slice($this->areaCache, self::AREA_CACHE_LIMIT >> 1, null, true);
			}
			$this->areaCache[$area] = $result;
		}
		return $result;
	}

	/** @return list<StructureStart> */
	private function findStarts(int $chunkX, int $chunkZ) : array{
		$minX = $chunkX << 4;
		$minZ = $chunkZ << 4;
		$result = [];
		foreach($this->structures as $structure){
			foreach($structure->startChunksNear($this->ctx->seed, $chunkX, $chunkZ) as [$cx, $cz]){
				$start = $this->start($structure, $cx, $cz);
				if($start !== null && $start->touches($minX, $minZ, $minX + 15, $minZ + 15)){
					$result[] = $start;
				}
			}
		}
		return $result;
	}

	/**
	 * Draws every structure piece overlapping the chunk.
	 * @return StructureStart[] the starts that were drawn
	 */
	public function populate(BlockWriter $writer, int $chunkX, int $chunkZ) : array{
		$starts = $this->startsIn($chunkX, $chunkZ);
		if(count($starts) === 0){
			return [];
		}
		$canvas = new StructureCanvas($writer, $chunkX, $chunkZ);
		$minX = $chunkX << 4;
		$minZ = $chunkZ << 4;
		foreach($starts as $start){
			foreach([...$start->ground, ...$start->pieces] as $piece){
				if($piece->intersectsColumn($minX, $minZ, $minX + 15, $minZ + 15)){
					$piece->draw($canvas);
				}
			}
		}
		return $starts;
	}

	/**
	 * Nearest start of a structure type to a block position (for /locate-like use).
	 * @return int[]|null [x, z]
	 */
	public function locate(string $name, int $x, int $z, int $radiusChunks = 100) : ?array{
		foreach($this->structures as $structure){
			if($structure->getName() !== $name){
				continue;
			}
			$best = null;
			$bestDist = PHP_INT_MAX;
			$cx = $x >> 4;
			$cz = $z >> 4;
			//scan the region grid around the point
			$seen = [];
			for($dx = -$radiusChunks; $dx <= $radiusChunks; $dx += 4){
				for($dz = -$radiusChunks; $dz <= $radiusChunks; $dz += 4){
					foreach($structure->startChunksNear($this->ctx->seed, $cx + $dx, $cz + $dz) as [$sx, $sz]){
						$key = "$sx:$sz";
						if(isset($seen[$key])){
							continue;
						}
						$seen[$key] = true;
						$start = $this->start($structure, $sx, $sz);
						if($start === null){
							continue;
						}
						$d = ($sx * 16 - $x) ** 2 + ($sz * 16 - $z) ** 2;
						if($d < $bestDist){
							$bestDist = $d;
							$best = [($start->minX + $start->maxX) >> 1, ($start->minZ + $start->maxZ) >> 1];
						}
					}
				}
			}
			return $best;
		}
		return null;
	}
}
