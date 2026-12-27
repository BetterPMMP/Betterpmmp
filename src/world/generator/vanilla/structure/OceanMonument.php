<?php

/*
 * BetterPMMP - ocean monument.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use function array_splice;
use function count;
use function in_array;

/**
 * Ocean monument, 58x58 blocks after the measurements of the game: a stepped body between two wings, arches in front
 * of the entrance and the penthouse on top. Inside is a grid of 8x4x8 rooms (5x4 on two storeys, 3x2 on the third)
 * whose doors form a maze; the core with eight gold blocks takes eight of them. Placement: spacing 32, separation 5,
 * triangular.
 */
final class OceanMonument extends SimpleStructure{

	public function __construct(){
		parent::__construct("ocean_monument", 32, 5, 10387313, 3, [B::DEEP_OCEAN, B::DEEP_COLD_OCEAN, B::DEEP_LUKEWARM_OCEAN, B::DEEP_FROZEN_OCEAN], true, true);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		$x0 = $x - 29;
		$z0 = $z - 29;
		//all corners must be deep ocean too
		foreach([[$x0, $z0], [$x0 + 57, $z0], [$x0, $z0 + 57], [$x0 + 57, $z0 + 57]] as [$cx, $cz]){
			if(!$this->forced && $ctx->heightAt($cx, $cz) > 50){
				return false;
			}
		}
		$y = 39;
		//three elder guardians, one in each wing and one in the penthouse
		$start->markers["mob:elder_guardian:0"] = [$x0 + 12, $y + 2, $z0 + 9];
		$start->markers["mob:elder_guardian:1"] = [$x0 + 45, $y + 2, $z0 + 9];
		$start->markers["mob:elder_guardian:2"] = [$x0 + 28, $y + 14, $z0 + 28];
		$core = [1 + $random->nextBoundedInt(2), 1 + $random->nextBoundedInt(2)];
		$doors = self::maze($random, $core);
		$start->add(new StructurePiece($x0, $y - 20, $z0, $x0 + 57, $y + 23, $z0 + 57, static function(StructureCanvas $c, Random $r) use ($x0, $y, $z0, $core, $doors) : void{
			$t = new Transform($c, $x0, $y, $z0, 0);
			self::legs($t);
			self::wings($t, $r);
			self::front($t);
			self::steps($t);
			self::rooms($t, $r, $core, $doors);
			self::penthouse($t);
		}, $random->nextInt()));
		return true;
	}

	/** Whether the grid of rooms has a room there. */
	private static function isRoom(int $x, int $y, int $z) : bool{
		return $x >= 0 && $z >= 0 && $y >= 0 && ($y < 2 ? $x < 5 && $z < 4 : $y === 2 && $x >= 1 && $x <= 3 && $z < 2);
	}

	/** @param array{int, int} $core */
	private static function inCore(array $core, int $x, int $y, int $z) : bool{
		return $y < 2 && $x >= $core[0] && $x <= $core[0] + 1 && $z >= $core[1] && $z <= $core[1] + 1;
	}

	/**
	 * A maze through all rooms: every room can be reached, and some more doors are open.
	 * @param array{int, int} $core
	 * @return array<string, true> "x:y:z:axis" => open towards the next room along that axis
	 */
	private static function maze(Random $random, array $core) : array{
		$doors = [];
		$seen = ["2:0:0" => true];
		$stack = [[2, 0, 0]];
		while(count($stack) > 0){
			//mostly go on from the last room, that makes long ways
			$i = $random->nextBoundedInt(4) === 0 ? $random->nextBoundedInt(count($stack)) : count($stack) - 1;
			[$x, $y, $z] = $stack[$i];
			$open = [];
			foreach([[1, 0, 0], [-1, 0, 0], [0, 1, 0], [0, -1, 0], [0, 0, 1], [0, 0, -1]] as [$dx, $dy, $dz]){
				if(self::isRoom($x + $dx, $y + $dy, $z + $dz) && !isset($seen[($x + $dx) . ":" . ($y + $dy) . ":" . ($z + $dz)])){
					$open[] = [$dx, $dy, $dz];
				}
			}
			if($open === []){
				array_splice($stack, $i, 1);
				continue;
			}
			[$dx, $dy, $dz] = $open[$random->nextBoundedInt(count($open))];
			$next = [$x + $dx, $y + $dy, $z + $dz];
			$doors[self::door($x, $y, $z, $dx, $dy, $dz)] = true;
			$seen[$next[0] . ":" . $next[1] . ":" . $next[2]] = true;
			$stack[] = $next;
		}
		for($y = 0; $y < 3; ++$y){
			for($x = 0; $x < 5; ++$x){
				for($z = 0; $z < 4; ++$z){
					foreach([[1, 0, 0], [0, 1, 0], [0, 0, 1]] as [$dx, $dy, $dz]){
						if(self::isRoom($x, $y, $z) && self::isRoom($x + $dx, $y + $dy, $z + $dz)
							&& ($random->nextBoundedInt(4) === 0 || (self::inCore($core, $x, $y, $z) && self::inCore($core, $x + $dx, $y + $dy, $z + $dz)))){
							$doors[self::door($x, $y, $z, $dx, $dy, $dz)] = true;
						}
					}
				}
			}
		}
		return $doors;
	}

	private static function door(int $x, int $y, int $z, int $dx, int $dy, int $dz) : string{
		return ($dx < 0 ? $x - 1 : $x) . ":" . ($dy < 0 ? $y - 1 : $y) . ":" . ($dz < 0 ? $z - 1 : $z) . ":" . ($dx !== 0 ? "x" : ($dy !== 0 ? "y" : "z"));
	}

	/** Water around the building, blocks of 4x4 pillars below its edge. */
	private static function legs(Transform $t) : void{
		$t->fill(0, 0, 0, 57, 23, 57, VanillaBlocks::WATER());
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		for($i = 0; $i < 7; ++$i){
			for($k = 0; $k < 7; ++$k){
				if($i !== 0 && $i !== 6 && $k !== 0 && $k !== 6 || ($k === 0 && $i === 3)){
					continue;
				}
				for($x = 0; $x < 4; ++$x){
					for($z = 0; $z < 4; ++$z){
						$t->set($i * 9 + $x, 0, $k * 9 + $z, $bricks);
						$t->foundation($i * 9 + $x, 0, $k * 9 + $z, $bricks, 20);
					}
				}
			}
		}
	}

	private static function wings(Transform $t, Random $r) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$lamp = VanillaBlocks::SEA_LANTERN();
		foreach([0, 33] as $wing => $x){
			$t->fill($x, 0, 0, $x + 24, 0, 20, $gray);
			//two steps of four slanting rows each
			for($k = 0; $k < 4; ++$k){
				$t->fill($x + $k, $k + 1, $k, $x + $k, $k + 1, 20, $bricks);
				$t->fill($x + 24 - $k, $k + 1, $k, $x + 24 - $k, $k + 1, 20, $bricks);
				$t->fill($x + $k + 1, $k + 1, $k, $x + 23 - $k, $k + 1, $k, $bricks);
				$t->fill($x + 7 + $k, $k + 5, $k + 7, $x + 7 + $k, $k + 5, 20, $bricks);
				$t->fill($x + 17 - $k, $k + 5, $k + 7, $x + 17 - $k, $k + 5, 20, $bricks);
				$t->fill($x + 8 + $k, $k + 5, $k + 7, $x + 16 - $k, $k + 5, $k + 7, $bricks);
			}
			$t->fill($x + 4, 4, 4, $x + 6, 4, 20, $gray);
			$t->fill($x + 7, 4, 4, $x + 17, 4, 6, $gray);
			$t->fill($x + 18, 4, 4, $x + 20, 4, 20, $gray);
			$t->fill($x + 11, 8, 11, $x + 13, 8, 20, $gray);
			foreach([12, 15, 18] as $z){
				$t->set($x + 12, 9, $z, $bricks);
			}
			for($z = 5; $z <= 20; $z += 3){
				$t->set($x + 5, 5, $z, $bricks);
				$t->set($x + 19, 5, $z, $bricks);
			}
			for($i = 8; $i <= 17; $i += 3){
				$t->set($x + $i, 5, 5, $bricks);
			}
			//the hall of the elder guardian: a pillar in the middle, one of two kinds of decoration
			$t->fill($x + 11, 1, 12, $x + 13, 7, 12, $gray);
			$t->fill($x + 12, 1, 11, $x + 12, 7, 13, $gray);
			if($r->nextBoolean()){
				foreach([[7, 7], [17, 7], [7, 16], [17, 16]] as [$dx, $z]){
					$t->fill($x + $dx, 1, $z, $x + $dx, 3, $z, $bricks);
					$t->set($x + $dx, 2, $z, $lamp);
				}
				$t->fill($x + 8, 1, 6, $x + 16, 1, 6, $dark);
			}else{
				foreach([5, 9, 15, 19] as $dx){
					$t->fill($x + $dx, 1, 18, $x + $dx, 3, 18, $dark);
					$t->set($x + $dx, 3, 17, $lamp);
				}
				$t->fill($x + 6, 1, 8, $x + 6, 1, 15, $bricks);
				$t->fill($x + 18, 1, 8, $x + 18, 1, 15, $bricks);
			}
			//back wall of the wing with the way into the second storey
			$t->fill($x + 1, 1, 20, $x + 23, 3, 20, $bricks);
			$inner = $wing === 0 ? $x + 12 : $x + 11;
			$t->fill($x + 8, 5, 21, $x + 16, 7, 21, $bricks);
			$t->fill($inner, 5, 21, $inner + 1, 6, 21, VanillaBlocks::WATER());
		}
	}

	/** The arches between the wings and the front wall with the pointed ornament. */
	private static function front(Transform $t) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$water = VanillaBlocks::WATER();
		//both halves are alike: $m mirrors a column
		$sides = [static fn(int $x) : int => $x, static fn(int $x) : int => 57 - $x];
		for($z = 5; $z <= 17; $z += 4){
			foreach($sides as $m){
				$t->fill($m(24), 2, $z, $m(24), 4, $z, $bricks);
				$t->fill($m(22), 4, $z, $m(23), 4, $z, $bricks);
				$t->set($m(25), 5, $z, $bricks);
				$t->set($m(26), 6, $z, $bricks);
				$t->set($m(26), 5, $z, VanillaBlocks::SEA_LANTERN());
			}
			$t->fill(28, 6, $z, 29, 6, $z, $bricks);
			$t->fill(27, 6, $z, 30, 6, $z, $gray);
		}
		$t->fill(15, 0, 21, 42, 0, 21, $gray);
		foreach([[21, 12], [17, 11], [16, 10], [15, 9], [15, 8], [15, 7], [16, 6], [17, 5], [21, 4]] as [$x, $y]){
			$t->fill($x, $y, 21, 57 - $x, $y, 21, $gray);
		}
		foreach($sides as $m){
			$t->fill($m(22), 3, 21, $m(26), 3, 21, $gray);
			$t->fill($m(23), 2, 21, $m(25), 2, 21, $gray);
			foreach([[28, 4], [27, 3], [26, 2], [25, 1]] as [$x, $y]){
				$t->set($m($x), $y, 21, $bricks);
			}
			$t->set($m(28), 4, 20, $bricks);
			for($i = 0; $i < 7; ++$i){
				$t->set($m(28 - $i), 6 + $i, 21, $dark);
			}
			for($i = 0; $i < 4; ++$i){
				$t->set($m(28 - $i), 9 + $i, 21, $dark);
			}
			$t->set($m(28), 12, 21, $dark);
			for($i = 0; $i < 3; ++$i){
				$t->fill($m(22 - $i * 2), 8, 21, $m(22 - $i * 2), 9, 21, $dark);
			}
		}
		$t->fill(27, 1, 21, 30, 2, 21, $water);
		$t->fill(28, 3, 21, 29, 3, 21, $water);
	}

	/** The steps of the body: every storey starts with four slanting rows. */
	private static function steps(Transform $t) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$sides = [static fn(int $x) : int => $x, static fn(int $x) : int => 57 - $x];
		$t->fill(0, 0, 21, 57, 0, 57, $gray);
		foreach($sides as $m){
			$t->fill($m(4), 4, 21, $m(6), 4, 53, $gray);
			$t->fill($m(11), 8, 21, $m(13), 8, 53, $gray);
			$t->fill($m(18), 12, 22, $m(20), 12, 39, $gray);
			$t->fill($m(18), 12, 21, $m(20), 12, 21, $bricks);
			for($i = 0; $i < 4; ++$i){
				$t->fill($m($i), $i + 1, 21, $m($i), $i + 1, 57 - $i, $bricks);
				$t->fill($m($i + 7), $i + 5, 21, $m($i + 7), $i + 5, 54, $bricks);
				$t->fill($m($i + 14), $i + 9, 21, $m($i + 14), $i + 9, 43 - $i, $bricks);
			}
			for($z = 23; $z <= 50; $z += 3){
				$t->set($m(5), 5, $z, $bricks);
			}
			$t->set($m(5), 5, 52, $bricks);
			for($z = 21; $z <= 45; $z += 3){
				$t->set($m(12), 9, $z, $bricks);
			}
			for($z = 23; $z <= 39; $z += 3){
				$t->set($m(19), 13, $z, $bricks);
			}
			//posts inside the outer corners
			$t->fill($m(4), 1, 52, $m(6), 3, 52, $gray);
			$t->fill($m(5), 1, 51, $m(5), 3, 53, $gray);
		}
		for($i = 0; $i < 4; ++$i){
			$t->fill($i + 1, $i + 1, 57 - $i, 56 - $i, $i + 1, 57 - $i, $bricks);
			$t->fill($i + 15, $i + 9, 43 - $i, 42 - $i, $i + 9, 43 - $i, $bricks);
			if($i < 3){
				$t->fill($i + 8, $i + 5, 54, 49 - $i, $i + 5, 54, $gray);
			}
		}
		$t->fill(4, 4, 51, 53, 4, 53, $gray);
		$t->fill(11, 8, 54, 46, 8, 54, $bricks);
		$t->fill(14, 8, 44, 43, 8, 53, $gray);
		$t->fill(21, 12, 37, 36, 12, 39, $gray);
		//ornaments on the terrace at the back
		for($x = 12; $x <= 45; $x += 3){
			$t->set($x, 9, 45, $bricks);
			$t->set($x, 9, 52, $bricks);
			if(in_array($x, [12, 18, 24, 33, 39, 45], true)){
				foreach([[9, 47], [9, 50], [10, 45], [10, 46], [10, 51], [10, 52], [11, 47], [11, 50], [12, 48], [12, 49]] as [$y, $z]){
					$t->set($x, $y, $z, $bricks);
				}
			}
		}
		for($x = 21; $x <= 36; $x += 3){
			$t->set($x, 13, 38, $bricks);
		}
	}

	/**
	 * @param array{int, int}     $core
	 * @param array<string, true> $doors
	 */
	private static function rooms(Transform $t, Random $r, array $core, array $doors) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$lamp = VanillaBlocks::SEA_LANTERN();
		$water = VanillaBlocks::WATER();
		$sponge = VanillaBlocks::SPONGE()->setWet(true);
		for($ry = 0; $ry < 3; ++$ry){
			for($rx = 0; $rx < 5; ++$rx){
				for($rz = 0; $rz < 4; ++$rz){
					$design = $r->nextBoundedInt(5);
					$spongeRoom = $r->nextBoundedInt(8) === 0;
					$sponges = [];
					for($i = 0; $i < 36; ++$i){
						$sponges[] = $r->nextBoundedInt(3) === 0 ? 0 : 1 + ($r->nextBoundedInt(4) === 0 ? 1 : 0);
					}
					if(!self::isRoom($rx, $ry, $rz)){
						continue;
					}
					$x = 9 + $rx * 8;
					$y = $ry * 4;
					$z = 22 + $rz * 8;
					$above = self::isRoom($rx, $ry + 1, $rz);
					$isCore = self::inCore($core, $rx, $ry, $rz);
					//floor: gray with a border of bricks; the ceiling is the floor above
					$t->fill($x, $y, $z, $x + 7, $y, $z + 7, $bricks);
					$t->fill($x + 1, $y, $z + 1, $x + 6, $y, $z + 6, $gray);
					if(!$above){
						$t->fill($rx === 0 ? $x + 2 : $x, $y + 4, $z, $rx === 4 ? $x + 5 : $x + 7, $y + 4, $z + 7, $gray);
					}
					//walls with a dark band at eye level; where two rooms meet, both have one
					foreach([[0, 0, 7, 0], [0, 7, 7, 7], [0, 0, 0, 7], [7, 0, 7, 7]] as [$x1, $z1, $x2, $z2]){
						$t->fill($x + $x1, $y + 1, $z + $z1, $x + $x2, $y + 3, $z + $z2, $bricks);
						$t->fill($x + $x1, $y + 2, $z + $z1, $x + $x2, $y + 2, $z + $z2, $dark);
					}
					$t->fill($x + 1, $y + 1, $z + 1, $x + 6, $y + 3, $z + 6, $water);
					if($isCore){
						continue;
					}
					$down = isset($doors[self::door($rx, $ry, $rz, 0, -1, 0)]);
					$up = isset($doors[self::door($rx, $ry, $rz, 0, 1, 0)]);
					if($spongeRoom && $ry > 0 && !$above){
						foreach($sponges as $i => $hang){
							if($hang > 0){
								$t->fill($x + 1 + $i % 6, $y + 4 - $hang, $z + 1 + intdiv($i, 6), $x + 1 + $i % 6, $y + 3, $z + 1 + intdiv($i, 6), $sponge);
							}
						}
					}elseif($design === 0){
						foreach([[1, 1], [6, 1], [1, 6], [6, 6]] as [$dx, $dz]){
							$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 3, $z + $dz, $bricks);
							$t->set($x + $dx, $y + 2, $z + $dz, $lamp);
						}
					}elseif($design === 1 && !$down && !$up){
						$t->fill($x + 3, $y + 1, $z + 3, $x + 4, $y + 3, $z + 4, $bricks);
						$t->fill($x + 3, $y + 2, $z + 3, $x + 4, $y + 2, $z + 4, $dark);
						$t->set($x + 3, $y + 2, $z + 3, $lamp);
						$t->set($x + 4, $y + 2, $z + 4, $lamp);
					}elseif($design === 2){
						foreach([[2, 2], [5, 2], [2, 5], [5, 5]] as [$dx, $dz]){
							$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 3, $z + $dz, $gray);
						}
						$t->set($x + 2, $y + 3, $z + 2, $lamp);
						$t->set($x + 5, $y + 3, $z + 5, $lamp);
					}elseif($design === 3){
						$t->fill($x + 1, $y + 3, $z + 1, $x + 6, $y + 3, $z + 1, $dark);
						$t->fill($x + 1, $y + 3, $z + 6, $x + 6, $y + 3, $z + 6, $dark);
						$t->set($x + 1, $y + 1, $z + 1, $lamp);
						$t->set($x + 6, $y + 1, $z + 6, $lamp);
					}
				}
			}
		}
		//doors, 2 wide and 2 high; shafts 2x2
		for($ry = 0; $ry < 3; ++$ry){
			for($rx = 0; $rx < 5; ++$rx){
				for($rz = 0; $rz < 4; ++$rz){
					$x = 9 + $rx * 8;
					$y = $ry * 4;
					$z = 22 + $rz * 8;
					if(isset($doors["$rx:$ry:$rz:x"])){
						$t->fill($x + 7, $y + 1, $z + 3, $x + 8, $y + 2, $z + 4, $water);
					}
					if(isset($doors["$rx:$ry:$rz:z"])){
						$t->fill($x + 3, $y + 1, $z + 7, $x + 4, $y + 2, $z + 8, $water);
					}
					if(isset($doors["$rx:$ry:$rz:y"])){
						$t->fill($x + 3, $y + 4, $z + 3, $x + 4, $y + 4, $z + 4, $water);
					}
				}
			}
		}
		//entrance and the ways from the wings and to the penthouse
		$t->fill(27, 1, 22, 30, 2, 22, $water);
		$t->fill(28, 3, 22, 29, 3, 22, $water);
		$t->fill(12, 5, 22, 13, 6, 22, $water);
		$t->fill(44, 5, 22, 45, 6, 22, $water);
		$t->fill(28, 12, 25, 29, 12, 26, $water);

		//the core: a hall two storeys high, the gold in a dark block that stands on four legs
		$x = 9 + $core[0] * 8;
		$z = 22 + $core[1] * 8;
		$t->fill($x + 1, 1, $z + 1, $x + 14, 7, $z + 14, $water);
		foreach([0, 15] as $edge){
			$t->fill($x + $edge, 4, $z, $x + $edge, 4, $z + 15, $bricks);
			$t->fill($x, 4, $z + $edge, $x + 15, 4, $z + $edge, $bricks);
		}
		foreach([[1, 1], [14, 1], [1, 14], [14, 14]] as [$dx, $dz]){
			$t->fill($x + $dx, 1, $z + $dz, $x + $dx, 7, $z + $dz, $bricks);
			$t->set($x + $dx, 4, $z + $dz, $lamp);
		}
		foreach([[5, 5], [10, 5], [5, 10], [10, 10]] as [$dx, $dz]){
			$t->fill($x + $dx, 1, $z + $dz, $x + $dx, 7, $z + $dz, $bricks);
			$t->set($x + $dx, 2, $z + $dz, $lamp);
			$t->set($x + $dx, 6, $z + $dz, $lamp);
		}
		$t->fill($x + 6, 1, $z + 6, $x + 9, 6, $z + 9, $dark);
		$t->fill($x + 7, 1, $z + 6, $x + 8, 2, $z + 9, $water);
		$t->fill($x + 6, 1, $z + 7, $x + 9, 2, $z + 8, $water);
		$t->fill($x + 7, 4, $z + 7, $x + 8, 5, $z + 8, VanillaBlocks::GOLD());
	}

	/** The top: the roof on four slanting rows, its frame, and the room of the third elder guardian. */
	private static function penthouse(Transform $t) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$lamp = VanillaBlocks::SEA_LANTERN();
		for($i = 0; $i < 4; ++$i){
			$a = 21 + $i;
			$b = 36 - $i;
			$t->fill($a, 13 + $i, $a, $b, 13 + $i, $a, $bricks);
			$t->fill($a, 13 + $i, $b, $b, 13 + $i, $b, $bricks);
			$t->fill($a, 13 + $i, $a, $a, 13 + $i, $b, $bricks);
			$t->fill($b, 13 + $i, $a, $b, 13 + $i, $b, $bricks);
		}
		$t->fill(25, 16, 25, 32, 16, 32, $gray);
		foreach([[25, 1], [32, -1]] as [$x, $dx]){
			foreach([[25, 1], [32, -1]] as [$z, $dz]){
				$t->fill($x, 17, $z, $x, 19, $z, $bricks);
				$t->set($x + $dx, 20, $z + $dz, $bricks);
				$t->set($x + $dx * 2, 21, $z + $dz * 2, $bricks);
				$t->set($x + $dx * 2, 20, $z + $dz * 2, $lamp);
			}
		}
		foreach([27, 30] as $edge){
			$t->fill(28, 21, $edge, 29, 21, $edge, $gray);
			$t->fill($edge, 21, 28, $edge, 21, 29, $gray);
		}
		//inside
		foreach([[23, 23], [34, 23], [23, 34], [34, 34]] as [$x, $z]){
			$t->set($x, 13, $z, $lamp);
		}
		$t->fill(22, 12, 34, 35, 12, 36, $gray);
	}
}
