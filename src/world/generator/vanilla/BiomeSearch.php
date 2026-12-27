<?php

/*
 * BetterPMMP - finds biomes for /locate biome
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\math\Vector3;
use pocketmine\world\generator\vanilla\structure\WorldStructures;
use pocketmine\world\World;
use function abs;
use function max;

/** Asks the generator of a world, so the land does not have to exist yet. */
final class BiomeSearch{
	public const RADIUS = 4096;
	private const STEP = 64;
	private const CAVE_HEIGHTS = [20, -8, -40];

	private function __construct(){
		//NOOP
	}

	public static function nearest(World $world, int $biome, int $x, int $y, int $z) : ?Vector3{
		if(WorldStructures::generatorClass($world) === Overworld::class){
			$climate = new OverworldClimate($world->getSeed());
			$test = static function(int $px, int $pz) use ($climate, $biome) : ?Vector3{
				$sample = $climate->sample($px, $pz);
				if(OverworldBiomeBuilder::pick(...$sample) === $biome){
					return new Vector3($px, (int) max(OverworldClimate::SEA_LEVEL, $climate->terrain($px, $pz, $sample[2], $sample[3], $sample[4])[0]), $pz);
				}
				$surface = null;
				foreach(self::CAVE_HEIGHTS as $py){
					if(OverworldBiomeBuilder::cave(...[...$sample, $py, 1000.0]) !== $biome){
						continue; //the height of the land is only worth asking for if the climate fits
					}
					$surface ??= $climate->terrain($px, $pz, $sample[2], $sample[3], $sample[4])[0];
					if(OverworldBiomeBuilder::cave(...[...$sample, $py, $surface]) === $biome){
						return new Vector3($px, $py, $pz);
					}
				}
				return null;
			};
		}else{
			$manager = WorldStructures::get($world);
			if($manager === null){
				return null;
			}
			$test = static fn(int $px, int $pz) : ?Vector3 => $manager->getContext()->biomeAt($px, $y, $pz) === $biome ? new Vector3($px, $y, $pz) : null;
		}
		for($radius = 0; $radius <= self::RADIUS; $radius += self::STEP){
			$best = null;
			for($dx = -$radius; $dx <= $radius; $dx += self::STEP){
				for($dz = -$radius; $dz <= $radius; $dz += abs($dx) === $radius || $radius === 0 ? self::STEP : 2 * $radius){
					$found = $test($x + $dx, $z + $dz);
					if($found !== null && ($best === null || $dx * $dx + $dz * $dz < $best[0])){
						$best = [$dx * $dx + $dz * $dz, $found];
					}
				}
			}
			if($best !== null){
				return $best[1];
			}
		}
		return null;
	}
}
