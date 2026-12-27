<?php

/*
 * BetterPMMP - desert pyramid (desert temple).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function array_splice;
use function count;
use function max;
use function min;

/**
 * Desert pyramid, 21x21 blocks after the measurements of the game: stepped roof, two towers with stairs, side aisles
 * behind pillars, terracotta ornaments, below the blue block the treasure chamber with its TNT trap and beside it
 * the buried cellar with suspicious sand.
 */
final class DesertPyramid extends SimpleStructure{

	public function __construct(){
		parent::__construct("desert_pyramid", 32, 8, 14357617, 2 + self::SEARCH, [B::DESERT]);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		[$x, $z] = self::levelPlace($ctx, $x, $z, 10, [B::DESERT]);
		$x0 = $x - 10;
		$z0 = $z - 10;
		$rotation = $random->nextBoundedInt(4);
		$y = self::averageLevel($ctx, $x0, $z0, $x0 + 20, $z0 + 20);
		self::levelGround($start, [$x0, $y, $z0, $x0 + 20, $y + 14, $z0 + 20], true);
		[$ox, $oz] = self::origin($x, $z, $rotation, 21, 21);
		$start->add(new StructurePiece($x0, $y - 14, $z0, $x0 + 20, $y + 14, $z0 + 20, static function(StructureCanvas $c, Random $r) use ($ox, $y, $oz, $rotation) : void{
			$t = new Transform($c, $ox, $y, $oz, $rotation);
			self::body($t);
			self::towers($t);
			self::patterns($t);
			self::treasure($t, $r);
			self::cellar($t, $r);
		}, $random->nextInt()));
		return true;
	}

	/** Base, stepped roof, entrance, inner floor with the light shaft, side aisles behind pillars. */
	private static function body(Transform $t) : void{
		$sandstone = VanillaBlocks::SANDSTONE();
		$cut = VanillaBlocks::CUT_SANDSTONE();
		$chiseled = VanillaBlocks::CHISELED_SANDSTONE();
		$air = VanillaBlocks::AIR();
		$t->fill(0, -4, 0, 20, 0, 20, $sandstone);
		$t->fill(0, 1, 0, 20, 14, 20, $air);
		for($x = 0; $x <= 20; ++$x){
			for($z = 0; $z <= 20; ++$z){
				$t->foundation($x, -4, $z, $sandstone, 12);
			}
		}
		for($i = 1; $i <= 9; ++$i){
			$t->fill($i, $i, $i, 20 - $i, $i, 20 - $i, $sandstone);
			if($i < 9){
				$t->fill($i + 1, $i, $i + 1, 19 - $i, $i, 19 - $i, $air);
			}
		}
		//entrance with a frame, passages to both towers
		$t->box(8, 0, 0, 12, 4, 4, $sandstone, $air);
		$t->fill(9, 1, 0, 11, 3, 4, $air);
		$t->fill(9, 1, 1, 9, 3, 1, $cut);
		$t->fill(11, 1, 1, 11, 3, 1, $cut);
		$t->set(10, 3, 1, $cut);
		foreach([4, 12] as $x){
			$t->box($x, 1, 1, $x + 4, 3, 3, $sandstone, $air);
			$t->fill($x, 1, 2, $x + 4, 2, 2, $air);
		}
		//the floor above with an opening over the pattern, held by four pillars
		$t->fill(5, 4, 5, 15, 4, 15, $sandstone);
		$t->fill(9, 4, 9, 11, 4, 11, $air);
		foreach([8, 12] as $x){
			foreach([8, 12] as $z){
				$t->fill($x, 1, $z, $x, 3, $z, $cut);
			}
		}
		foreach([0, 1] as $side){
			$m = static fn(int $x) : int => $side === 0 ? $x : 20 - $x;
			$t->fill($m(1), 1, 5, $m(4), 4, 11, $sandstone);
			$t->fill($m(6), 7, 9, $m(6), 7, 11, $sandstone);
			$t->fill($m(5), 5, 9, $m(5), 7, 11, $cut);
			foreach([[5, 5], [5, 6], [6, 6]] as [$x, $y]){
				$t->set($m($x), $y, 10, $air);
			}
			$t->fill($m(4), 3, 5, $m(4), 3, 17, $sandstone);
			$t->fill($m(3), 1, 5, $m(4), 2, 16, $air);
			for($z = 5; $z <= 17; $z += 2){
				$t->set($m(4), 1, $z, $cut);
				$t->set($m(4), 2, $z, $chiseled);
			}
		}
	}

	/** Hollow towers beside the entrance with stairs to the upper floor. */
	private static function towers(Transform $t) : void{
		$sandstone = VanillaBlocks::SANDSTONE();
		$air = VanillaBlocks::AIR();
		foreach([0, 1] as $side){
			$m = static fn(int $x) : int => $side === 0 ? $x : 20 - $x;
			$in = $side === 0 ? "east" : "west"; //towards the middle of the pyramid
			$out = $side === 0 ? "west" : "east";
			$t->fill($m(0), 0, 0, $m(4), 9, 4, $sandstone);
			$t->fill($m(1), 1, 1, $m(3), 8, 3, $air);
			$t->fill($m(4), 1, 2, $m(4), 2, 2, $air);
			$t->fill($m(1), 10, 1, $m(3), 10, 3, $sandstone);
			$t->put($m(2), 10, 0, "sandstone_stairs", ["facing" => "south", "half" => "bottom"]);
			$t->put($m(2), 10, 4, "sandstone_stairs", ["facing" => "north", "half" => "bottom"]);
			$t->put($m(0), 10, 2, "sandstone_stairs", ["facing" => $in, "half" => "bottom"]);
			$t->put($m(4), 10, 2, "sandstone_stairs", ["facing" => $out, "half" => "bottom"]);
			//round the corner and up to the door in the back wall
			$t->fill($m(2), 4, 4, $m(2), 6, 4, $air);
			$t->put($m(2), 4, 5, "sandstone_stairs", ["facing" => "south", "half" => "bottom"]);
			$t->put($m(2), 3, 4, "sandstone_stairs", ["facing" => "south", "half" => "bottom"]);
			$t->fill($m(2), 5, 5, $m(2), 6, 5, $air);
			$t->fill($m(1), 1, 3, $m(2), 2, 3, $sandstone);
			$t->set($m(1), 1, 2, $sandstone);
			$t->put($m(1), 2, 2, "sandstone_slab", ["type" => "bottom"]);
			$t->put($m(2), 1, 2, "sandstone_stairs", ["facing" => $out, "half" => "bottom"]);
		}
	}

	/** Orange and blue terracotta: the sign on the floor and the ornaments of towers and entrance. */
	private static function patterns(Transform $t) : void{
		$orange = VanillaBlocks::STAINED_CLAY()->setColor(DyeColor::ORANGE);
		$cut = VanillaBlocks::CUT_SANDSTONE();
		$chiseled = VanillaBlocks::CHISELED_SANDSTONE();
		foreach([[10, 7], [10, 8], [9, 9], [11, 9], [8, 10], [12, 10], [7, 10], [13, 10], [9, 11], [11, 11], [10, 12], [10, 13]] as [$x, $z]){
			$t->set($x, 0, $z, $orange);
		}
		$t->set(10, 0, 10, VanillaBlocks::STAINED_CLAY()->setColor(DyeColor::BLUE));
		//rows of the tower ornament from y = 2 upwards: middle and both sides
		$rows = [[$orange, $cut], [$orange, $cut], [$chiseled, $orange], [$orange, $cut], [$chiseled, $orange], [$orange, $orange], [$cut, $cut]];
		foreach($rows as $i => [$middle, $sides]){
			foreach([2, 18] as $x){
				$t->set($x - 1, 2 + $i, 0, $sides);
				$t->set($x, 2 + $i, 0, $middle);
				$t->set($x + 1, 2 + $i, 0, $sides);
			}
			foreach([0, 20] as $x){
				$t->set($x, 2 + $i, 1, $sides);
				$t->set($x, 2 + $i, 2, $middle);
				$t->set($x, 2 + $i, 3, $sides);
			}
		}
		$t->fill(8, 4, 0, 12, 5, 0, $cut);
		$t->fill(9, 6, 0, 11, 6, 0, $cut);
		$t->set(9, 5, 0, $orange);
		$t->set(10, 5, 0, $chiseled);
		$t->set(11, 5, 0, $orange);
	}

	/** The shaft below the blue block: four chests around a pressure plate on nine TNT. */
	private static function treasure(Transform $t, Random $r) : void{
		$cut = VanillaBlocks::CUT_SANDSTONE();
		$chiseled = VanillaBlocks::CHISELED_SANDSTONE();
		$air = VanillaBlocks::AIR();
		$t->fill(8, -14, 8, 12, -11, 12, $cut);
		$t->fill(8, -10, 8, 12, -10, 12, $chiseled);
		$t->fill(8, -9, 8, 12, -9, 12, $cut);
		$t->fill(8, -8, 8, 12, -1, 12, VanillaBlocks::SANDSTONE());
		$t->fill(9, -11, 9, 11, -1, 11, $air);
		$t->set(10, -11, 10, VanillaBlocks::STONE_PRESSURE_PLATE());
		$t->fill(9, -13, 9, 11, -13, 11, VanillaBlocks::TNT());
		foreach([[0, -1, "south"], [1, 0, "west"], [0, 1, "north"], [-1, 0, "east"]] as [$dx, $dz, $facing]){
			$t->set(10 + $dx * 2, -10, 10 + $dz * 2, $air);
			$t->set(10 + $dx * 3, -10, 10 + $dz * 3, $chiseled);
			$t->set(10 + $dx * 3, -11, 10 + $dz * 3, $cut);
			$t->put(10 + $dx * 2, -11, 10 + $dz * 2, "chest", ["facing" => $facing, "type" => "single"], LootTables::chestNbt("desert_pyramid", $r));
		}
	}

	/** The buried cellar: a stair full of sand leads from the hall to a caved-in room with suspicious sand. */
	private static function cellar(Transform $t, Random $r) : void{
		$sand = VanillaBlocks::SAND();
		$cut = VanillaBlocks::CUT_SANDSTONE();
		$air = VanillaBlocks::AIR();
		$t->box(13, -4, 10, 19, 0, 16, $cut, $air);
		$t->fill(13, 0, 10, 19, 0, 16, VanillaBlocks::SANDSTONE());
		for($i = 0; $i < 4; ++$i){
			$t->fill(12 + $i, 1 - $i, 17, 12 + $i, 0, 17, $sand);
			$t->put(12 + $i, -$i, 17, "sandstone_stairs", ["facing" => "west", "half" => "bottom"]);
		}
		$t->fill(16, -3, 17, 16, -1, 17, $sand);
		$t->fill(16, -3, 16, 16, -1, 16, $sand);
		$orange = VanillaBlocks::STAINED_CLAY()->setColor(DyeColor::ORANGE);
		foreach([[16, 11], [16, 12], [16, 14], [16, 15], [14, 13], [15, 13], [17, 13], [18, 13]] as [$x, $z]){
			$t->set($x, -4, $z, $orange);
		}
		$t->set(16, -4, 13, VanillaBlocks::STAINED_CLAY()->setColor(DyeColor::BLUE));
		$suspicious = ExtraVanillaBlocks::get("minecraft:suspicious_sand") ?? $sand;
		//the heap is highest at the side where the ceiling came down
		$places = [];
		for($x = 14; $x <= 18; ++$x){
			for($z = 11; $z <= 15; ++$z){
				$high = max(0, min(3, $z - 12 + $r->nextBoundedInt(2)));
				if($high > 0){
					$t->fill($x, -3, $z, $x, $high - 4, $z, $sand);
					$places[] = [$x, $r->nextBoundedInt($high) - 3, $z];
				}
			}
		}
		for($i = 5 + $r->nextBoundedInt(3); $i > 0 && $places !== []; --$i){
			$n = $r->nextBoundedInt(count($places));
			$t->set($places[$n][0], $places[$n][1], $places[$n][2], $suspicious);
			array_splice($places, $n, 1);
		}
	}
}
