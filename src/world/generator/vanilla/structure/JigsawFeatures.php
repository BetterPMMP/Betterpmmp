<?php

/*
 * BetterPMMP - trees, piles and plants that belong to jigsaw structures.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\BlockWriter;
use function abs;
use function count;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/** Trees in the streets, hay bales, melons, flowers: what the game calls feature pool elements. */
final class JigsawFeatures{
	/** @var (\Closure(BlockWriter, int, int, string, Random) : void)|null set by the generator, which knows the trees */
	public static ?\Closure $tree = null;

	private const TREES = [
		"oak" => "oak", "fancy_oak" => "oak", "birch" => "birch", "super_birch" => "tall_birch", "spruce" => "spruce", "pine" => "spruce", "spruce_on_snow" => "spruce",
		"acacia" => "acacia", "cherry" => "cherry", "jungle_tree" => "jungle", "mega_jungle_tree" => "mega_jungle", "mega_spruce" => "mega_spruce", "mega_pine" => "mega_pine",
		"pale_oak" => "pale_oak",
	];

	public static function place(StructureCanvas $c, Random $r, string $feature, int $x, int $y, int $z) : void{
		if(!$c->inside($x, $z)){
			return; //drawn with the chunk it stands in
		}
		$ground = TerrainAdapter::surface($c, $x, $z, false);
		if($ground !== null && abs($ground + 1 - $y) <= 8){
			$y = $ground + 1;
		}
		if(str_starts_with($feature, "pile_")){
			self::pile($c, $r, substr($feature, 5), $x, $y, $z);
			return;
		}
		$plants = match($feature){
			"flower_plain" => [VanillaBlocks::DANDELION(), VanillaBlocks::POPPY(), VanillaBlocks::OXEYE_DAISY(), VanillaBlocks::CORNFLOWER()],
			"patch_berry_bush" => [VanillaBlocks::SWEET_BERRY_BUSH()->setAge(3)],
			"patch_taiga_grass" => [VanillaBlocks::FERN(), VanillaBlocks::TALL_GRASS()],
			"patch_cactus" => [VanillaBlocks::CACTUS()],
			default => null,
		};
		if($plants !== null){
			for($i = 0; $i < 24; ++$i){
				$px = $x + $r->nextRange(-4, 4);
				$pz = $z + $r->nextRange(-4, 4);
				$py = $c->inside($px, $pz) ? TerrainAdapter::surface($c, $px, $pz) : null;
				if($py === null || !$c->isAir($px, $py + 1, $pz)){
					continue;
				}
				$soil = $c->getBlock($px, $py, $pz);
				if($feature === "patch_cactus"){
					if(!$soil instanceof \pocketmine\block\Sand || !$c->isAir($px + 1, $py + 1, $pz) || !$c->isAir($px - 1, $py + 1, $pz) || !$c->isAir($px, $py + 1, $pz + 1) || !$c->isAir($px, $py + 1, $pz - 1)){
						continue;
					}
				}elseif(!$soil instanceof \pocketmine\block\Grass){
					continue;
				}
				$c->set($px, $py + 1, $pz, $plants[$r->nextBoundedInt(count($plants))]);
			}
			return;
		}
		foreach(["_checked", "_bees_0002", "_bees_002", "_bees_005"] as $suffix){
			if(str_ends_with($feature, $suffix)){
				$feature = substr($feature, 0, -strlen($suffix));
			}
		}
		$tree = self::TREES[$feature] ?? null;
		if($tree !== null && self::$tree !== null){
			(self::$tree)($c->writer, $x, $z, $tree, $r);
		}
	}

	private static function pile(StructureCanvas $c, Random $r, string $kind, int $x, int $y, int $z) : void{
		$blocks = match($kind){
			"hay" => [VanillaBlocks::HAY_BALE()],
			"melon" => [VanillaBlocks::MELON()],
			"snow" => [VanillaBlocks::SNOW()],
			"ice" => [VanillaBlocks::PACKED_ICE(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::BLUE_ICE()],
			"pumpkin" => [VanillaBlocks::PUMPKIN(), VanillaBlocks::PUMPKIN(), VanillaBlocks::PUMPKIN(), VanillaBlocks::LIT_PUMPKIN()],
			default => [],
		};
		if($blocks === []){
			return;
		}
		$sx = 2 + $r->nextBoundedInt(2);
		$sz = 2 + $r->nextBoundedInt(2);
		for($dy = 0; $dy <= 1; ++$dy){
			for($dx = -$sx; $dx <= $sx; ++$dx){
				for($dz = -$sz; $dz <= $sz; ++$dz){
					if($dx * $dx + $dz * $dz > $r->nextFloat() * 10 - $r->nextFloat() * 6 && $r->nextFloat() >= 0.031){
						continue;
					}
					if($c->inside($x + $dx, $z + $dz) && $c->isAir($x + $dx, $y + $dy, $z + $dz) && $c->getBlock($x + $dx, $y + $dy - 1, $z + $dz)->isSolid()){
						$block = $blocks[$r->nextBoundedInt(count($blocks))];
						if($block instanceof \pocketmine\block\HayBale){
							$block = (clone $block)->setAxis($r->nextBoundedInt(3));
						}
						$c->set($x + $dx, $y + $dy, $z + $dz, $block);
					}
				}
			}
		}
	}
}
