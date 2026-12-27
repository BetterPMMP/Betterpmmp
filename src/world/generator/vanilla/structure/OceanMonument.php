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
use function explode;
use function in_array;
use function intdiv;

/**
 * Ocean monument, 58x58 blocks after the measurements of the game: a stepped body between two wings, arches in front
 * of the entrance and the penthouse on top. Inside is a grid of 8x4x8 units (5x4 on two storeys, 3x2 on the third).
 * All of them are open to each other at first, then walls close at random as long as every unit still has a way to the
 * entrance. Open neighbours join to rooms of two or four units; the core with eight gold blocks takes eight.
 * Placement: spacing 32, separation 5, triangular.
 */
final class OceanMonument extends SimpleStructure{

	private const ENTRY = 0;
	private const CORE = 1;
	private const DOUBLE_XY = 2;
	private const DOUBLE_YZ = 3;
	private const DOUBLE_Z = 4;
	private const DOUBLE_X = 5;
	private const DOUBLE_Y = 6;
	private const SPONGE = 7;
	private const PLUS = 8;
	private const PILLARS = 9;
	private const DARK = 10;

	/** Size of the kinds of rooms in units: x, y, z. */
	private const SIZE = [
		self::ENTRY => [1, 1, 1], self::CORE => [2, 2, 2], self::DOUBLE_XY => [2, 2, 1], self::DOUBLE_YZ => [1, 2, 2],
		self::DOUBLE_Z => [1, 1, 2], self::DOUBLE_X => [2, 1, 1], self::DOUBLE_Y => [1, 2, 1], self::SPONGE => [1, 1, 1],
		self::PLUS => [1, 1, 1], self::PILLARS => [1, 1, 1], self::DARK => [1, 1, 1]
	];
	private const DIRECTIONS = [[1, 0, 0], [-1, 0, 0], [0, 1, 0], [0, -1, 0], [0, 0, 1], [0, 0, -1]];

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
		//at the back of the ground floor
		$core = [$random->nextBoundedInt(4), 2];
		$doors = self::maze($random, $core);
		$rooms = self::plan($random, $core, $doors);
		$roomWing = $random->nextBoundedInt(2);
		$start->add(new StructurePiece($x0, $y - 20, $z0, $x0 + 57, $y + 23, $z0 + 57, static function(StructureCanvas $c, Random $r) use ($x0, $y, $z0, $rooms, $doors, $roomWing) : void{
			$t = new Transform($c, $x0, $y, $z0, 0);
			self::legs($t);
			self::wings($t, $roomWing);
			self::front($t);
			self::steps($t);
			self::rooms($t, $r, $rooms, $doors);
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
	 * Starts with every unit open to its neighbours and closes up to two sides of each, as long as all units can still
	 * be reached from the entrance.
	 * @param array{int, int} $core
	 * @return array<string, true> "x:y:z:axis" => open towards the next unit along that axis
	 */
	private static function maze(Random $random, array $core) : array{
		$doors = $units = [];
		for($y = 0; $y < 3; ++$y){
			for($x = 0; $x < 5; ++$x){
				for($z = 0; $z < 4; ++$z){
					if(!self::isRoom($x, $y, $z)){
						continue;
					}
					$units[] = [$x, $y, $z];
					foreach([[1, 0, 0], [0, 1, 0], [0, 0, 1]] as [$dx, $dy, $dz]){
						if(self::isRoom($x + $dx, $y + $dy, $z + $dz)){
							$doors[self::door($x, $y, $z, $dx, $dy, $dz)] = true;
						}
					}
				}
			}
		}
		foreach(self::shuffled($random, $units) as [$x, $y, $z]){
			for($closed = $try = 0; $closed < 2 && $try < 5; ++$try){
				[$dx, $dy, $dz] = self::DIRECTIONS[$random->nextBoundedInt(6)];
				$door = self::door($x, $y, $z, $dx, $dy, $dz);
				if(!isset($doors[$door]) || (self::inCore($core, $x, $y, $z) && self::inCore($core, $x + $dx, $y + $dy, $z + $dz))){
					continue;
				}
				unset($doors[$door]);
				if(self::reachable($doors) < count($units)){
					$doors[$door] = true;
				}else{
					++$closed;
				}
			}
		}
		//the entrance, the ways to the wings and the penthouse, and from a core at the side to the passage around it
		$doors["2:0:-1:z"] = $doors["0:1:-1:z"] = $doors["4:1:-1:z"] = $doors["2:2:0:y"] = true;
		if($core[0] === 0){
			$doors["-1:0:2:x"] = $doors["-1:0:3:x"] = true;
		}elseif($core[0] === 3){
			$doors["4:0:2:x"] = $doors["4:0:3:x"] = true;
		}
		return $doors;
	}

	/**
	 * Number of units with a way to the entrance.
	 * @param array<string, true> $doors
	 */
	private static function reachable(array $doors) : int{
		$seen = ["2:0:0" => true];
		$queue = [[2, 0, 0]];
		for($i = 0; $i < count($queue); ++$i){
			[$x, $y, $z] = $queue[$i];
			foreach(self::DIRECTIONS as [$dx, $dy, $dz]){
				$key = ($x + $dx) . ":" . ($y + $dy) . ":" . ($z + $dz);
				if(!isset($seen[$key]) && isset($doors[self::door($x, $y, $z, $dx, $dy, $dz)])){
					$seen[$key] = true;
					$queue[] = [$x + $dx, $y + $dy, $z + $dz];
				}
			}
		}
		return count($queue);
	}

	/**
	 * @param list<array{int, int, int}> $units
	 * @return list<array{int, int, int}>
	 */
	private static function shuffled(Random $random, array $units) : array{
		$result = [];
		while(count($units) > 0){
			$result[] = array_splice($units, $random->nextBoundedInt(count($units)), 1)[0];
		}
		return $result;
	}

	/**
	 * Joins open units to rooms, the big ones first.
	 * @param array{int, int}     $core
	 * @param array<string, true> $doors
	 * @return list<array{int, int, int, int, bool}> kind, unit x, y, z, with a pillar in the middle
	 */
	private static function plan(Random $random, array $core, array $doors) : array{
		$rooms = [[self::ENTRY, 2, 0, 0, false], [self::CORE, $core[0], 0, $core[1], false]];
		$free = $units = [];
		for($y = 0; $y < 3; ++$y){
			for($x = 0; $x < 5; ++$x){
				for($z = 0; $z < 4; ++$z){
					if(self::isRoom($x, $y, $z) && !self::inCore($core, $x, $y, $z) && [$x, $y, $z] !== [2, 0, 0]){
						$free["$x:$y:$z"] = true;
						$units[] = [$x, $y, $z];
					}
				}
			}
		}
		$open = static fn(int $x, int $y, int $z, string $axis) : bool => isset($doors["$x:$y:$z:$axis"]);
		foreach(self::shuffled($random, $units) as [$x, $y, $z]){
			if(!isset($free["$x:$y:$z"])){
				continue;
			}
			$east = $open($x, $y, $z, "x") && isset($free[($x + 1) . ":$y:$z"]);
			$up = $open($x, $y, $z, "y") && isset($free["$x:" . ($y + 1) . ":$z"]);
			$back = $open($x, $y, $z, "z") && isset($free["$x:$y:" . ($z + 1)]);
			$kind = match(true){
				$east && $up && $open($x, $y + 1, $z, "x") && isset($free[($x + 1) . ":" . ($y + 1) . ":$z"]) => self::DOUBLE_XY,
				$back && $up && $open($x, $y + 1, $z, "z") && isset($free["$x:" . ($y + 1) . ":" . ($z + 1)]) => self::DOUBLE_YZ,
				$back => self::DOUBLE_Z,
				$east => self::DOUBLE_X,
				$up => self::DOUBLE_Y,
				default => null
			};
			$pillar = false;
			if($kind === null){
				$sides = 0;
				foreach([[1, 0, 0], [-1, 0, 0], [0, 0, 1], [0, 0, -1]] as [$dx, $dy, $dz]){
					$sides += isset($doors[self::door($x, $y, $z, $dx, $dy, $dz)]) ? 1 : 0;
				}
				$above = $open($x, $y, $z, "y");
				if($sides === 0 && !$above){
					$kind = self::SPONGE;
				}else{
					$kind = [self::PLUS, self::PILLARS, self::DARK][$random->nextBoundedInt(3)];
					$pillar = $kind !== self::PLUS && $random->nextBoolean() && $sides > 1 && !$above && !$open($x, $y - 1, $z, "y");
				}
			}
			[$w, $h, $d] = self::SIZE[$kind];
			for($i = 0; $i < $w; ++$i){
				for($j = 0; $j < $h; ++$j){
					for($k = 0; $k < $d; ++$k){
						unset($free[($x + $i) . ":" . ($y + $j) . ":" . ($z + $k)]);
					}
				}
			}
			$rooms[] = [$kind, $x, $y, $z, $pillar];
		}
		return $rooms;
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

	private static function wings(Transform $t, int $roomWing) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$lamp = VanillaBlocks::SEA_LANTERN();
		$water = VanillaBlocks::WATER();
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
			//back wall; the passage around the building starts at the outer side
			$outer = $wing === 0 ? 0 : 8;
			$t->fill($x + 9 - $outer, 1, 20, $x + 23 - $outer, 3, 20, $bricks);
			$t->fill($x + 8, 1, 21, $x + 16, 7, 21, $bricks);
			if($wing === $roomWing){
				//a room with lamps in its walls, a pillar in the middle and stairs to the second storey
				foreach([7, 17] as $dx){
					$t->fill($x + $dx, 1, 7, $x + $dx, 4, 20, $bricks);
					for($z = 8; $z <= 17; $z += 3){
						$t->set($x + $dx, 3, $z, $lamp);
					}
					$t->fill($x + $dx, 1, 12, $x + $dx, 2, 13, $water);
				}
				$t->fill($x + 7, 1, 7, $x + 17, 4, 7, $bricks);
				$t->fill($x + 9, 3, 7, $x + 9, 3, 7, $lamp);
				$t->fill($x + 15, 3, 7, $x + 15, 3, 7, $lamp);
				$t->fill($x + 11, 1, 7, $x + 13, 2, 7, $water);
				$t->fill($x + 8, 0, 8, $x + 16, 0, 20, $bricks);
				$t->fill($x + 8, 0, 8, $x + 8, 0, 16, $dark);
				$t->fill($x + 16, 0, 8, $x + 16, 0, 16, $dark);
				$t->fill($x + 9, 0, 8, $x + 15, 0, 8, $dark);
				$t->fill($x + 11, 1, 13, $x + 13, 1, 13, $bricks);
				$t->fill($x + 12, 1, 12, $x + 12, 7, 14, $bricks);
				foreach([12, 14] as $z){
					$t->set($x + 12, 3, $z, $lamp);
					$t->set($x + 12, 6, $z, $lamp);
				}
				for($i = 0; $i < 4; ++$i){
					$t->fill($x + 10, 1, 17 + $i, $x + 14, $i + 1, 17 + $i, $bricks);
					$t->set($x + 9, $i + 1, 17 + $i, $lamp);
					$t->set($x + 15, $i + 1, 17 + $i, $lamp);
				}
			}else{
				//open towards the front, with a platform on pillars before the way to the second storey
				$t->fill($x + 8, 4, 14, $x + 16, 4, 20, $gray);
				$t->fill($x + 8, 4, 13, $x + 16, 4, 13, $dark);
				foreach([8, 16] as $dx){
					$t->fill($x + $dx, 5, 14, $x + $dx, 5, 20, $bricks);
					foreach([13, 17] as $z){
						$t->fill($x + $dx, 1, $z, $x + $dx, 3, $z, $bricks);
						$t->set($x + $dx, 2, $z, $lamp);
						$t->set($x + $dx, 5, $z, $lamp);
					}
				}
				$t->fill($x + 7, 0, 7, $x + 17, 0, 7, $dark);
				$t->set($x + 12, 4, 17, $lamp);
			}
			$inner = $wing === 0 ? $x + 12 : $x + 11;
			$t->fill($inner, 5, 21, $inner + 1, 6, 21, $water);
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
	 * @param list<array{int, int, int, int, bool}> $rooms
	 * @param array<string, true>                   $doors
	 */
	private static function rooms(Transform $t, Random $r, array $rooms, array $doors) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$water = VanillaBlocks::WATER();
		foreach($rooms as [$kind, $rx, $ry, $rz, $pillar]){
			[$w, $h, $d] = self::SIZE[$kind];
			$x = 9 + $rx * 8;
			$y = $ry * 4;
			$z = 22 + $rz * 8;
			$ex = $w * 8 - 1;
			$ey = $h * 4 - 1;
			$ez = $d * 8 - 1;
			$t->fill($x, $y, $z, $x + $ex, $y, $z + $ez, $gray);
			//walls: bricks with a band of prismarine at eye level; where two rooms meet, both have one
			$band = $kind === self::DARK || $kind === self::SPONGE ? $dark : $gray;
			for($i = 1; $i <= $ey; ++$i){
				$block = $i % 4 === 2 ? $band : $bricks;
				$t->fill($x, $y + $i, $z, $x + $ex, $y + $i, $z, $block);
				$t->fill($x, $y + $i, $z + $ez, $x + $ex, $y + $i, $z + $ez, $block);
				$t->fill($x, $y + $i, $z, $x, $y + $i, $z + $ez, $block);
				$t->fill($x + $ex, $y + $i, $z, $x + $ex, $y + $i, $z + $ez, $block);
			}
			$t->fill($x + 1, $y + 1, $z + 1, $x + $ex - 1, $y + $ey, $z + $ez - 1, $water);
			//the ceiling is the floor above, except where the next storey is smaller
			for($i = 0; $i < $w; ++$i){
				for($k = 0; $k < $d; ++$k){
					if(!self::isRoom($rx + $i, $ry + $h, $rz + $k)){
						$cx = $x + $i * 8;
						$t->fill($rx + $i === 0 ? $cx + 2 : $cx, $y + $ey + 1, $z + $k * 8, $rx + $i === 4 ? $cx + 5 : $cx + 7, $y + $ey + 1, $z + $k * 8 + 7, $gray);
					}
				}
			}
			self::furnish($t, $r, $kind, $x, $y, $z);
			if($pillar){
				$t->fill($x + 3, $y + 1, $z + 3, $x + 4, $y + 3, $z + 4, $bricks);
				$t->fill($x + 3, $y + 2, $z + 3, $x + 4, $y + 2, $z + 4, $gray);
			}
		}
		//doors, 2 wide and 2 high; shafts 2x2 with a frame of bricks in the floor
		$inside = [];
		foreach($rooms as $number => [$kind, $rx, $ry, $rz]){
			[$w, $h, $d] = self::SIZE[$kind];
			for($i = 0; $i < $w; ++$i){
				for($j = 0; $j < $h; ++$j){
					for($k = 0; $k < $d; ++$k){
						$inside[($rx + $i) . ":" . ($ry + $j) . ":" . ($rz + $k)] = [$number, $kind];
					}
				}
			}
		}
		foreach($doors as $door => $_){
			[$rx, $ry, $rz, $axis] = explode(":", $door);
			$rx = (int) $rx;
			$ry = (int) $ry;
			$rz = (int) $rz;
			$from = $inside["$rx:$ry:$rz"] ?? null;
			$to = $inside[($axis === "x" ? $rx + 1 : $rx) . ":" . ($axis === "y" ? $ry + 1 : $ry) . ":" . ($axis === "z" ? $rz + 1 : $rz)] ?? null;
			if($from !== null && $to !== null && $from[0] === $to[0]){
				continue;
			}
			$x = 9 + $rx * 8;
			$y = $ry * 4;
			$z = 22 + $rz * 8;
			//the entry has thicker walls, the room with four pillars wider openings
			$near = ($from[1] ?? null) === self::ENTRY ? 1 : 0;
			$far = ($to[1] ?? null) === self::ENTRY ? 1 : 0;
			if($axis === "x"){
				$t->fill($x + 7 - $near, $y + 1, $z + 3, $x + 8 + $far, $y + 2, $z + 4, $water);
				if(($from[1] ?? null) === self::PILLARS){
					$t->fill($x + 7, $y + 1, $z + 2, $x + 7, $y + 2, $z + 5, $water);
				}
				if(($to[1] ?? null) === self::PILLARS){
					$t->fill($x + 8, $y + 1, $z + 2, $x + 8, $y + 2, $z + 5, $water);
				}
			}elseif($axis === "z"){
				$t->fill($x + 3, $y + 1, $z + 7 - $near, $x + 4, $y + 2, $z + 8, $water);
				if(($from[1] ?? null) === self::PILLARS){
					$t->fill($x + 2, $y + 1, $z + 7, $x + 5, $y + 2, $z + 7, $water);
				}
				if(($to[1] ?? null) === self::PILLARS){
					$t->fill($x + 2, $y + 1, $z + 8, $x + 5, $y + 2, $z + 8, $water);
				}
			}else{
				$t->fill($x + 3, $y + 4, $z + 2, $x + 4, $y + 4, $z + 5, $bricks);
				$t->fill($x + 2, $y + 4, $z + 3, $x + 5, $y + 4, $z + 4, $bricks);
				$t->fill($x + 3, $y + 4, $z + 3, $x + 4, $y + 4, $z + 4, $water);
			}
		}
		//the entrance is wider than a door
		$t->fill(27, 1, 22, 30, 2, 22, $water);
		$t->fill(28, 3, 22, 29, 3, 22, $water);
	}

	/** What stands in a room; its walls, floor and doors are the same for all kinds. */
	private static function furnish(Transform $t, Random $r, int $kind, int $x, int $y, int $z) : void{
		$gray = VanillaBlocks::PRISMARINE();
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$lamp = VanillaBlocks::SEA_LANTERN();
		$water = VanillaBlocks::WATER();
		switch($kind){
			case self::ENTRY:
				$t->fill($x + 1, $y + 1, $z + 1, $x + 1, $y + 3, $z + 6, $bricks);
				$t->fill($x + 6, $y + 1, $z + 1, $x + 6, $y + 3, $z + 6, $bricks);
				$t->fill($x + 2, $y + 1, $z + 6, $x + 5, $y + 3, $z + 6, $bricks);
				break;
			case self::CORE:
				//eight gold blocks in a dark shell between four lit pillars
				foreach([[5, 5], [10, 5], [5, 10], [10, 10]] as [$dx, $dz]){
					$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 7, $z + $dz, $bricks);
					$t->set($x + $dx, $y + 2, $z + $dz, $lamp);
					$t->set($x + $dx, $y + 6, $z + $dz, $lamp);
				}
				foreach([[6, 6], [9, 6], [6, 9], [9, 9]] as [$dx, $dz]){
					$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 2, $z + $dz, $bricks);
				}
				$t->fill($x + 6, $y + 3, $z + 6, $x + 9, $y + 6, $z + 9, $dark);
				$t->fill($x + 7, $y + 3, $z + 7, $x + 8, $y + 6, $z + 8, $gray);
				$t->fill($x + 7, $y + 4, $z + 7, $x + 8, $y + 5, $z + 8, VanillaBlocks::GOLD());
				break;
			case self::DOUBLE_XY:
				//two hollow pillars, open at the bottom and the top; shafts end inside them
				foreach([2, 10] as $dx){
					$t->fill($x + $dx, $y + 3, $z + 2, $x + $dx + 3, $y + 5, $z + 5, $bricks);
					foreach([[0, 2], [3, 2], [0, 5], [3, 5]] as [$px, $dz]){
						$t->fill($x + $dx + $px, $y + 1, $z + $dz, $x + $dx + $px, $y + 7, $z + $dz, $bricks);
					}
					$t->fill($x + $dx + 1, $y + 1, $z + 3, $x + $dx + 2, $y + 7, $z + 4, $water);
				}
				foreach([[2, 2], [2, 5], [13, 2], [13, 5]] as [$dx, $dz]){
					$t->set($x + $dx, $y + 3, $z + $dz, $lamp);
				}
				break;
			case self::DOUBLE_YZ:
				//one dark pillar through both storeys
				$t->fill($x + 3, $y + 1, $z + 7, $x + 4, $y + 7, $z + 8, $dark);
				$t->fill($x + 3, $y + 2, $z + 7, $x + 4, $y + 2, $z + 8, $lamp);
				$t->fill($x + 3, $y + 6, $z + 7, $x + 4, $y + 6, $z + 8, $lamp);
				break;
			case self::DOUBLE_Z:
				//an open frame in the middle
				foreach([2, 5] as $dx){
					$t->fill($x + $dx, $y + 1, $z + 5, $x + $dx, $y + 1, $z + 10, $bricks);
					$t->fill($x + $dx, $y + 3, $z + 5, $x + $dx, $y + 3, $z + 10, $bricks);
				}
				foreach([5, 10] as $dz){
					$t->fill($x + 3, $y + 3, $z + $dz, $x + 4, $y + 3, $z + $dz, $bricks);
					$t->set($x + 2, $y + 2, $z + $dz, $lamp);
					$t->set($x + 5, $y + 2, $z + $dz, $lamp);
				}
				break;
			case self::DOUBLE_X:
				//a block that grows out of the front wall
				$t->fill($x + 5, $y + 1, $z, $x + 10, $y + 1, $z + 3, $bricks);
				$t->fill($x + 5, $y + 3, $z, $x + 10, $y + 3, $z + 3, $bricks);
				$t->fill($x + 6, $y + 2, $z, $x + 9, $y + 2, $z + 3, $gray);
				$t->set($x + 6, $y + 2, $z + 3, $lamp);
				$t->set($x + 9, $y + 2, $z + 3, $lamp);
				break;
			case self::DOUBLE_Y:
				foreach([[1, 1], [6, 1], [1, 6], [6, 6]] as [$dx, $dz]){
					$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 7, $z + $dz, $bricks);
				}
				break;
			case self::SPONGE:
			case self::DARK:
				//closed doors are dark down to the floor
				foreach([0, 7] as $edge){
					$t->fill($x + 3, $y + 1, $z + $edge, $x + 4, $y + 1, $z + $edge, $dark);
					$t->fill($x + $edge, $y + 1, $z + 3, $x + $edge, $y + 1, $z + 4, $dark);
				}
				if($kind === self::SPONGE){
					$sponge = VanillaBlocks::SPONGE()->setWet(true);
					for($i = 0; $i < 36; ++$i){
						if($r->nextBoundedInt(3) !== 0){
							$t->fill($x + 1 + $i % 6, $y + ($r->nextBoundedInt(4) === 0 ? 2 : 3), $z + 1 + intdiv($i, 6), $x + 1 + $i % 6, $y + 3, $z + 1 + intdiv($i, 6), $sponge);
						}
					}
				}
				break;
			case self::PLUS:
				//the corners are filled except for a niche with a lamp
				foreach([[0, 0, 1], [5, 0, 6], [0, 5, 1], [5, 5, 6]] as [$dx, $dz, $lx]){
					foreach([1, 3] as $dy){
						$t->fill($x + $dx, $y + $dy, $z + $dz, $x + $dx + 2, $y + $dy, $z + $dz + 2, $bricks);
					}
					$t->set($x + $lx, $y + 2, $z + ($dz === 0 ? 1 : 6), $lamp);
				}
				break;
			case self::PILLARS:
				foreach([[2, 2], [5, 2], [2, 5], [5, 5]] as [$dx, $dz]){
					$t->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + 3, $z + $dz, $bricks);
					$t->set($x + $dx, $y + 2, $z + $dz, $lamp);
				}
				break;
		}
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
		foreach([[25, 25], [32, 25], [25, 32], [32, 32]] as [$x, $z]){
			$t->set($x, 15, $z, $lamp);
		}
		$t->fill(22, 12, 34, 35, 12, 36, $gray);
		$t->fill(22, 12, 30, 35, 12, 30, VanillaBlocks::DARK_PRISMARINE());
	}
}
