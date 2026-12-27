<?php

/*
 * BetterPMMP - base for biome-bound structures with vanilla spacing.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\OverworldClimate;
use function in_array;

abstract class SimpleStructure extends Structure{

	/**
	 * @param int[] $biomes allowed biomes at the start position (empty = any)
	 */
	public function __construct(
		private string $name,
		private int $spacing,
		private int $separation,
		private int $salt,
		private int $radius,
		private array $biomes,
		private bool $surface = true,
		private bool $triangular = false
	){}

	public function getName() : string{ return $this->name; }
	protected function getSpacing() : int{ return $this->spacing; }
	protected function getSeparation() : int{ return $this->separation; }
	protected function getSalt() : int{ return $this->salt; }
	public function getMaxRadiusChunks() : int{ return $this->radius; }
	public function isSurface() : bool{ return $this->surface; }
	protected function isTriangular() : bool{ return $this->triangular; }

	protected function createStart(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : ?StructureStart{
		$x = ($chunkX << 4) + 8;
		$z = ($chunkZ << 4) + 8;
		if(!$this->forced && count($this->biomes) > 0 && !in_array($ctx->biomeAt($x, 64, $z), $this->biomes, true)){
			return null;
		}
		$start = new StructureStart($this->name, $chunkX, $chunkZ, $this->surface);
		return $this->layout($ctx, $x, $z, $random, $start) ? $start : null;
	}

	abstract protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool;

	/**
	 * Origin of a turned building (local 0, 0) that stands around a place.
	 * @return array{int, int}
	 */
	protected static function origin(int $x, int $z, int $rotation, int $width, int $length) : array{
		[$sizeX, $sizeZ] = ($rotation & 1) === 0 ? [$width, $length] : [$length, $width];
		$minX = $x - ($sizeX >> 1);
		$minZ = $z - ($sizeZ >> 1);
		return [
			$rotation === 1 || $rotation === 2 ? $minX + $sizeX - 1 : $minX,
			$rotation >= 2 ? $minZ + $sizeZ - 1 : $minZ
		];
	}

	/** Lowest estimated surface height over a rectangle (sampled at corners and centre). */
	protected static function groundLevel(StructureContext $ctx, int $x1, int $z1, int $x2, int $z2) : int{
		return min(
			$ctx->heightAt($x1, $z1), $ctx->heightAt($x2, $z1), $ctx->heightAt($x1, $z2), $ctx->heightAt($x2, $z2),
			$ctx->heightAt(($x1 + $x2) >> 1, ($z1 + $z2) >> 1)
		);
	}

	protected static function averageLevel(StructureContext $ctx, int $x1, int $z1, int $x2, int $z2) : int{
		return (int) round((
			$ctx->heightAt($x1, $z1) + $ctx->heightAt($x2, $z1) + $ctx->heightAt($x1, $z2) + $ctx->heightAt($x2, $z2) +
			$ctx->heightAt(($x1 + $x2) >> 1, ($z1 + $z2) >> 1)
		) / 5);
	}

	/** Chunks around the drawn chunk in which a small building looks for level ground. */
	protected const SEARCH = 3;

	/**
	 * The most level place around a point that is still in one of the biomes.
	 *
	 * @param int[] $biomes empty = the biome of the point itself
	 * @return array{int, int}
	 */
	protected static function levelPlace(StructureContext $ctx, int $x, int $z, int $half, array $biomes) : array{
		$biomes = $biomes === [] ? [$ctx->biomeAt($x, 64, $z)] : $biomes;
		$best = [$x, $z];
		$bestRange = 1000;
		for($ring = 0; $ring <= self::SEARCH * 2 && $bestRange > 3; ++$ring){
			for($dx = -$ring; $dx <= $ring; ++$dx){
				for($dz = -$ring; $dz <= $ring; ++$dz){
					if(max(abs($dx), abs($dz)) !== $ring){
						continue;
					}
					$cx = $x + $dx * 8;
					$cz = $z + $dz * 8;
					if(!in_array($ctx->biomeAt($cx, 64, $cz), $biomes, true)){
						continue;
					}
					$heights = [$ctx->heightAt($cx, $cz), $ctx->heightAt($cx - $half, $cz - $half), $ctx->heightAt($cx + $half, $cz - $half), $ctx->heightAt($cx - $half, $cz + $half), $ctx->heightAt($cx + $half, $cz + $half)];
					$range = max($heights) - min($heights);
					if(min($heights) >= OverworldClimate::SEA_LEVEL && $range < $bestRange){
						$bestRange = $range;
						$best = [$cx, $cz];
					}
				}
			}
		}
		return $best;
	}

	/**
	 * Fits the ground to a building.
	 *
	 * @param array{int, int, int, int, int, int} $box
	 */
	protected static function levelGround(StructureStart $start, array $box, bool $sand) : void{
		$piece = new JigsawPiece(["element_type" => "minecraft:single_pool_element", "location" => "", "projection" => "rigid"], $box[0], $box[1], $box[2], 0, $box, 1);
		for($cx = ($box[0] - 10) >> 4; $cx <= ($box[3] + 10) >> 4; ++$cx){
			for($cz = ($box[2] - 10) >> 4; $cz <= ($box[5] + 10) >> 4; ++$cz){
				$start->addGround(new StructurePiece($cx << 4, $box[1], $cz << 4, ($cx << 4) + 15, $box[4], ($cz << 4) + 15,
					static fn(StructureCanvas $c, Random $r) => TerrainAdapter::level($c, [$piece], $cx << 4, $cz << 4, $sand)));
			}
		}
	}
}
