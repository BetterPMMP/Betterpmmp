<?php

/*
 * BetterPMMP - fits the ground to jigsaw structures.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\Flowable;
use pocketmine\block\Liquid;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wood;
use pocketmine\world\generator\vanilla\Overworld;
use function ceil;
use function max;
use function min;
use function sqrt;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * The game bends its terrain around villages, so that houses stand neither in a hill nor in the air. The ground
 * is already there when structures are drawn here, so it is raised or lowered column by column instead, with
 * slopes around the buildings.
 */
final class TerrainAdapter{
	private const RADIUS = 10;

	/** @var array<int, int> state id => 0 air/plant, 1 liquid, 2 ground */
	private static array $kinds = [];

	private static function kind(int $state) : int{
		return self::$kinds[$state] ??= self::classify(RuntimeBlockStateRegistry::getInstance()->fromStateId($state));
	}

	private static function classify(Block $block) : int{
		if($block instanceof Liquid){
			return 1;
		}
		return !$block->isSolid() || $block instanceof Flowable || \pocketmine\world\generator\vanilla\VanillaTrees::isLeaves($block) || $block instanceof Wood || $block instanceof \pocketmine\block\VanillaPillarLog ? 0 : 2;
	}

	/** Highest ground or water block of a column below trees and plants. */
	public static function surface(StructureCanvas $c, int $x, int $z, bool $liquids = true) : ?int{
		$y = $c->writer->highest($x, $z);
		if($y === null){
			return null;
		}
		for(; $y > Overworld::MIN_Y; --$y){
			$kind = self::kind($c->get($x, $y, $z));
			if($kind === 2 || ($liquids && $kind === 1)){
				return $y;
			}
		}
		return null;
	}

	/**
	 * Distance of a column to a box, 0 inside.
	 * @param array{int, int, int, int, int, int} $box
	 */
	private static function distance(array $box, int $x, int $z) : float{
		$dx = max($box[0] - $x, 0, $x - $box[3]);
		$dz = max($box[2] - $z, 0, $z - $box[5]);
		return $dx === 0 ? $dz : ($dz === 0 ? $dx : sqrt($dx * $dx + $dz * $dz));
	}

	/**
	 * @param list<JigsawPiece> $pieces
	 * @return list<JigsawPiece> pieces close enough to change columns of the chunk
	 */
	private static function near(array $pieces, int $minX, int $minZ, int $radius) : array{
		$result = [];
		foreach($pieces as $piece){
			$b = $piece->box;
			if($piece->isRigid() && !$piece->isFeature() && $b[3] >= $minX - $radius && $b[0] <= $minX + 15 + $radius && $b[5] >= $minZ - $radius && $b[2] <= $minZ + 15 + $radius){
				$result[] = $piece;
			}
		}
		return $result;
	}

	/**
	 * Villages, outposts, camps: ground level with the buildings.
	 * @param list<JigsawPiece> $pieces
	 */
	public static function level(StructureCanvas $c, array $pieces, int $minX, int $minZ, bool $sand) : void{
		$pieces = self::near($pieces, $minX, $minZ, self::RADIUS);
		if($pieces === []){
			return;
		}
		$air = VanillaBlocks::AIR()->getStateId();
		$dirt = ($sand ? VanillaBlocks::SANDSTONE() : VanillaBlocks::DIRT())->getStateId();
		$grass = ($sand ? VanillaBlocks::SAND() : VanillaBlocks::GRASS())->getStateId();
		for($x = $minX; $x < $minX + 16; ++$x){
			for($z = $minZ; $z < $minZ + 16; ++$z){
				$low = PHP_INT_MIN;
				$high = PHP_INT_MAX;
				$nearest = null;
				$nearestDistance = PHP_INT_MAX;
				foreach($pieces as $piece){
					$d = self::distance($piece->box, $x, $z);
					if($d > self::RADIUS){
						continue;
					}
					$level = $piece->box[1] + $piece->groundDelta - 1;
					$slope = $d <= 1 ? 0 : (int) ceil(($d - 1) * 0.5 + ($d - 1) ** 2 * 0.12);
					$low = max($low, $level - $slope);
					$high = min($high, $level + $slope);
					if($d < $nearestDistance){
						$nearestDistance = $d;
						$nearest = [$level - $slope, $level + $slope];
					}
				}
				if($nearest === null){
					continue;
				}
				if($low > $high){
					[$low, $high] = $nearest;
				}
				$ground = self::surface($c, $x, $z, false);
				if($ground === null){
					continue;
				}
				$wanted = max($low, min($high, $ground));
				$top = $c->writer->highest($x, $z) ?? $ground;
				$surface = $c->get($x, $ground, $z);
				$flooded = $top > $ground && self::kind($c->get($x, $ground + 1, $z)) === 1;
				if($flooded && $wanted <= $ground){
					continue; //a lake next to the village stays
				}
				if($wanted > $ground){
					$c->setId($x, $ground, $z, $dirt);
					for($y = $ground + 1; $y < $wanted; ++$y){
						$c->setId($x, $y, $z, $dirt);
					}
					$c->setId($x, $wanted, $z, $flooded ? $grass : $surface);
				}elseif($wanted < $ground){
					for($y = $ground; $y > $wanted; --$y){
						$c->setId($x, $y, $z, $air);
					}
					for($y = $wanted - 3; $y < $wanted; ++$y){
						if(self::kind($c->get($x, $y, $z)) === 2){
							$c->setId($x, $y, $z, $dirt);
						}
					}
					$c->setId($x, $wanted, $z, $surface);
				}
				if($nearestDistance <= 1 || $wanted !== $ground){
					for($y = max($wanted, $ground) + 1; $y <= $top; ++$y){
						if(self::kind($c->get($x, $y, $z)) === 0){
							$c->setId($x, $y, $z, $air); //plants and trees that would float or grow through the houses
						}
					}
				}
			}
		}
	}

	/**
	 * Ancient cities: a cave around all buildings with a solid floor.
	 * @param list<JigsawPiece> $pieces
	 */
	public static function cavern(StructureCanvas $c, array $pieces, int $minX, int $minZ) : void{
		$pieces = self::near($pieces, $minX, $minZ, self::RADIUS + 2);
		$air = VanillaBlocks::AIR()->getStateId();
		$floorBlock = VanillaBlocks::DEEPSLATE()->getStateId();
		for($x = $minX; $x < $minX + 16; ++$x){
			for($z = $minZ; $z < $minZ + 16; ++$z){
				$floor = PHP_INT_MAX;
				$roof = PHP_INT_MIN;
				$floorDistance = PHP_INT_MAX;
				$noise = JigsawProcessors::chance($x >> 1, 0, $z >> 1, 7) * 2;
				foreach($pieces as $piece){
					$d = self::distance($piece->box, $x, $z);
					if($d > self::RADIUS + 2){
						continue;
					}
					$level = $piece->box[1] + $piece->groundDelta - 1;
					if($d < $floorDistance || ($d === $floorDistance && $level < $floor)){
						$floorDistance = $d;
						$floor = $level;
					}
					$height = min(18, $piece->box[4] - $level + 5) * (1 - ($d / (self::RADIUS + 3)) ** 2);
					$roof = max($roof, (int) ($level + $height - $noise));
				}
				if($floor === PHP_INT_MAX || $roof <= $floor + 1){
					continue;
				}
				for($y = $floor + 1; $y <= $roof; ++$y){
					if($c->get($x, $y, $z) !== $air){
						$c->setId($x, $y, $z, $air);
					}
				}
				for($y = $floor; $y > $floor - 3; --$y){
					if(self::kind($c->get($x, $y, $z)) !== 2){
						$c->setId($x, $y, $z, $floorBlock);
					}
				}
			}
		}
	}

	/**
	 * Trial chambers: closed in rock, no caves or water running into the rooms.
	 * @param list<JigsawPiece> $pieces
	 */
	public static function encase(StructureCanvas $c, array $pieces, int $minX, int $minZ) : void{
		$stone = VanillaBlocks::STONE()->getStateId();
		$deepslate = VanillaBlocks::DEEPSLATE()->getStateId();
		foreach(self::near($pieces, $minX, $minZ, 2) as $piece){
			$b = $piece->box;
			for($x = max($minX, $b[0] - 1), $ex = min($minX + 15, $b[3] + 1); $x <= $ex; ++$x){
				for($z = max($minZ, $b[2] - 1), $ez = min($minZ + 15, $b[5] + 1); $z <= $ez; ++$z){
					for($y = $b[1] - 1; $y <= $b[4] + 1; ++$y){
						if(self::kind($c->get($x, $y, $z)) !== 2){
							$c->setId($x, $y, $z, $y < 0 ? $deepslate : $stone);
						}
					}
				}
			}
		}
	}
}
