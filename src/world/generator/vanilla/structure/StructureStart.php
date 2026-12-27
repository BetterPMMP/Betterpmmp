<?php

/*
 * BetterPMMP - a placed structure instance.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use function max;
use function min;

final class StructureStart{
	public int $minX = PHP_INT_MAX;
	public int $minY = PHP_INT_MAX;
	public int $minZ = PHP_INT_MAX;
	public int $maxX = PHP_INT_MIN;
	public int $maxY = PHP_INT_MIN;
	public int $maxZ = PHP_INT_MIN;
	/** @var StructurePiece[] */
	public array $pieces = [];
	/** @var array<string, array{int, int, int}> named points of interest (e.g. the stronghold portal room) */
	public array $markers = [];
	/** Built from the game's templates: the mobs are marked, nothing else has to be added. */
	public bool $templates = false;
	/** @var array<string, true> names of the templates that drawing needs; read ahead by StructurePlacer */
	public array $templateNames = [];
	/** @var (\Closure() : list<array{int, int, int, int}>)|null some blocks (x, y, z, type id) by which one sees whether it was really built */
	public ?\Closure $evidence = null;
	/** @var StructurePiece[] ground work around the buildings, drawn first; does not count for the size */
	public array $ground = [];

	public function __construct(
		public readonly string $type,
		public readonly int $chunkX,
		public readonly int $chunkZ,
		public readonly bool $surface
	){}

	public function add(StructurePiece $piece) : StructurePiece{
		$this->pieces[] = $piece;
		$this->minX = min($this->minX, $piece->minX);
		$this->minY = min($this->minY, $piece->minY);
		$this->minZ = min($this->minZ, $piece->minZ);
		$this->maxX = max($this->maxX, $piece->maxX);
		$this->maxY = max($this->maxY, $piece->maxY);
		$this->maxZ = max($this->maxZ, $piece->maxZ);
		return $piece;
	}

	public function addGround(StructurePiece $piece) : void{
		$this->ground[] = $piece;
	}

	/** Whether the ground work or a piece may touch an area. */
	public function touches(int $minX, int $minZ, int $maxX, int $maxZ) : bool{
		if($this->intersectsColumn($minX, $minZ, $maxX, $maxZ)){
			return true;
		}
		foreach($this->ground as $piece){
			if($piece->intersectsColumn($minX, $minZ, $maxX, $maxZ)){
				return true;
			}
		}
		return false;
	}

	/** Whether a building or street stands within some blocks of a column (villages have trees between the houses). */
	public function coversColumn(int $x, int $z, int $margin) : bool{
		if(!$this->templates){
			return $this->containsColumn($x, $z, $margin);
		}
		foreach($this->pieces as $piece){
			if($piece->intersectsColumn($x - $margin, $z - $margin, $x + $margin, $z + $margin)){
				return true;
			}
		}
		return false;
	}

	/** Whether a new piece would overlap an existing one (with a margin). */
	public function collides(StructurePiece $piece, int $margin = 0) : bool{
		foreach($this->pieces as $other){
			if($other->intersects($piece, $margin)){
				return true;
			}
		}
		return false;
	}

	public function isEmpty() : bool{
		return count($this->pieces) === 0;
	}

	public function intersectsColumn(int $minX, int $minZ, int $maxX, int $maxZ) : bool{
		return !$this->isEmpty() && $this->maxX >= $minX && $this->minX <= $maxX && $this->maxZ >= $minZ && $this->minZ <= $maxZ;
	}

	public function containsColumn(int $x, int $z, int $margin = 0) : bool{
		return !$this->isEmpty() && $x >= $this->minX - $margin && $x <= $this->maxX + $margin && $z >= $this->minZ - $margin && $z <= $this->maxZ + $margin;
	}
}
