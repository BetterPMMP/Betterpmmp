<?php

/*
 * BetterPMMP - a box of blocks, both corners included.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\world\World;
use function max;
use function min;

final class AiBox{
	/** chunks one call may touch */
	public const MAX_CHUNKS = 400;

	private function __construct(
		public readonly int $minX,
		public readonly int $minY,
		public readonly int $minZ,
		public readonly int $maxX,
		public readonly int $maxY,
		public readonly int $maxZ
	){}

	public static function of(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : self{
		return new self(min($x1, $x2), min($y1, $y2), min($z1, $z2), max($x1, $x2), max($y1, $y2), max($z1, $z2));
	}

	public function sizeX() : int{ return $this->maxX - $this->minX + 1; }

	public function sizeY() : int{ return $this->maxY - $this->minY + 1; }

	public function sizeZ() : int{ return $this->maxZ - $this->minZ + 1; }

	public function volume() : int{
		return $this->sizeX() * $this->sizeY() * $this->sizeZ();
	}

	/** Refuses boxes outside of the world and boxes that are too big. */
	public function check(World $world, int $maxVolume) : void{
		if($this->minY < $world->getMinY() || $this->maxY >= $world->getMaxY()){
			throw new AiToolException("y must be between " . $world->getMinY() . " and " . ($world->getMaxY() - 1));
		}
		if($this->volume() > $maxVolume){
			throw new AiToolException("The area has " . $this->volume() . " blocks, at most $maxVolume are allowed in one call. Split it up.");
		}
		$chunks = (($this->maxX >> 4) - ($this->minX >> 4) + 1) * (($this->maxZ >> 4) - ($this->minZ >> 4) + 1);
		if($chunks > self::MAX_CHUNKS){
			throw new AiToolException("The area covers $chunks chunks, at most " . self::MAX_CHUNKS . " are allowed in one call. Split it up.");
		}
	}
}
