<?php

/*
 * BetterPMMP - woodland mansions put together from the game's own rooms, walls and roofs.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use function abs;
use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function explode;
use function max;
use function min;

/**
 * A mansion stands on a grid of 8x8 cells. An entrance hall two cells wide and deep leads on both storeys into two
 * wings of corridors that branch at random; rooms of one, two or four cells lie along them, so every house has another
 * outline. Rooms without a corridor next to them are the secret rooms and have no door. A staircase in the second
 * storey leads to a third one that covers only a part of the house.
 *
 * The planning is our own, what stands in the cells are the original templates (see {@link VanillaTemplates});
 * without them {@link WoodlandMansion} is used.
 *
 * Everything is planned with the entrance in the east and turned at the end. The inside of cell (i, j) is
 * x 8i+1..8i+7 and z 8j+1..8j+7, the lines between the cells carry the walls.
 */
final class TemplateMansion extends SimpleStructure{
	private const COLUMNS = 9;
	private const ROWS = 7;
	/** North-western cell of the entrance hall. */
	private const HALL_I = 7;
	private const HALL_J = 2;
	/** Height of the floors above the ground. */
	private const FLOORS = [0, 8, 19];
	private const ROOF = 16;
	private const UPPER_ROOF = 27;

	private const EAST = 0;
	private const SOUTH = 1;
	private const WEST = 2;
	private const NORTH = 3;
	private const STEP = [[1, 0], [0, 1], [-1, 0], [0, -1]];

	private const CORRIDOR = 0;
	private const HALL = 1;

	private const CHESTS = [
		"ChestWest" => ["woodland_mansion", "west"], "ChestEast" => ["woodland_mansion", "east"],
		"ChestNorth" => ["woodland_mansion", "north"], "ChestSouth" => ["woodland_mansion", "south"],
	];
	private const MOBS = ["Warrior" => "vindicator", "Mage" => "evoker", "Group of Allays" => "allay"];

	/**
	 * Rooms of the first storey and of those above it: with the door at the side of the first cell (east), with the door
	 * at the end (south), and without a door.
	 */
	private const ROOMS = [
		[
			1 => [["1x1_a1", "1x1_a2", "1x1_a3", "1x1_a4", "1x1_a5"], [], ["1x1_as1", "1x1_as2", "1x1_as3", "1x1_as4"]],
			2 => [["1x2_a1", "1x2_a2", "1x2_a3", "1x2_a4", "1x2_a5", "1x2_a6", "1x2_a7", "1x2_a8", "1x2_a9"], ["1x2_b1", "1x2_b2", "1x2_b3", "1x2_b4", "1x2_b5"], ["1x2_s1", "1x2_s2"]],
			4 => [["2x2_a1", "2x2_a2", "2x2_a3", "2x2_a4"], [], ["2x2_s1"]],
		],
		[
			1 => [["1x1_b1", "1x1_b2", "1x1_b3", "1x1_b4", "1x1_b5"], [], ["1x1_as1", "1x1_as2", "1x1_as3", "1x1_as4"]],
			2 => [["1x2_c1", "1x2_c2", "1x2_c3", "1x2_c4"], ["1x2_d1", "1x2_d2", "1x2_d3", "1x2_d4", "1x2_d5"], ["1x2_se1"]],
			4 => [["2x2_b1", "2x2_b2", "2x2_b3", "2x2_b4", "2x2_b5"], [], ["2x2_s1"]],
		],
	];

	public function __construct(){
		parent::__construct("woodland_mansion", 80, 20, 10387319, 5, [B::ROOFED_FOREST, B::ROOFED_FOREST_MUTATED], true, true);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		$rotation = $random->nextBoundedInt(4);
		[$cx, $cz] = Jigsaw::rotate(self::COLUMNS * 4, self::ROWS * 4, $rotation);
		$plan = new MansionPlan($start, $random, $x - $cx, $z - $cz, 0, $rotation);
		[$x0, $z0, $x1, $z1] = $plan->box(0, 0, self::COLUMNS * 8, self::ROWS * 8);
		$y = self::averageLevel($ctx, $x0, $z0, $x1, $z1);
		if($y <= 60){
			return false;
		}
		$plan->y = $y;

		[$cells, $corridors] = self::house($random);
		$rooms = [self::rooms($random, $cells, $corridors), self::rooms($random, $cells, $corridors)];
		$upper = self::upperFloor($random, $cells, $rooms[1]);

		//level the ground around the house
		$ground = [];
		foreach($cells as $key => $_){
			[$i, $j] = self::cell($key);
			$front = $i === self::COLUMNS - 1 && ($j === self::HALL_J || $j === self::HALL_J + 1) ? 5 : 1;
			[$gx0, $gz0, $gx1, $gz1] = $plan->box($i * 8 - 1, $j * 8 - 1, $i * 8 + 8 + $front, $j * 8 + 9);
			$ground[] = new JigsawPiece(["element_type" => "minecraft:single_pool_element", "location" => "woodland_mansion/roof", "projection" => "rigid"],
				$gx0, $y, $gz0, 0, [$gx0, $y, $gz0, $gx1, $y + self::UPPER_ROOF, $gz1], 0); //the paving in front of the door lies on the grass
		}
		for($chunkX = ($x0 - 12) >> 4; $chunkX <= ($x1 + 12) >> 4; ++$chunkX){
			for($chunkZ = ($z0 - 12) >> 4; $chunkZ <= ($z1 + 12) >> 4; ++$chunkZ){
				$start->addGround(new StructurePiece($chunkX << 4, $y, $chunkZ << 4, ($chunkX << 4) + 15, $y + self::ROOF, ($chunkZ << 4) + 15,
					static fn(StructureCanvas $c, Random $r) => TerrainAdapter::level($c, $ground, $chunkX << 4, $chunkZ << 4, false)));
			}
		}

		foreach($cells as $key => $_){
			if(!isset($upper[0][$key])){
				$plan->shell($key, self::ROOF + 3);
			}
		}
		foreach($upper[0] as $key => $_){
			$plan->shell($key, self::UPPER_ROOF + 3);
		}
		$this->outside($plan, $random, $cells, [self::FLOORS[0], self::FLOORS[1]], self::ROOF, $upper[0]);
		$this->outside($plan, $random, $upper[0], [self::FLOORS[2]], self::UPPER_ROOF, []);
		foreach($rooms as $floor => $list){
			$this->floor($plan, $random, $cells, $corridors, $list, $floor);
		}
		$plan->put("entrance", self::HALL_I * 8, 0, self::HALL_J * 8 + 1, 0);
		$this->floor($plan, $random, $upper[0], $upper[1], $upper[2], 2);

		//allays sit in their cages in groups
		foreach($start->markers as $name => $position){
			if(explode(":", (string) $name)[1] === "allay"){
				for($i = $random->nextBoundedInt(3); $i > 0; --$i){
					$start->markers["mob:allay:" . count($start->markers)] = $position;
				}
			}
		}
		return true;
	}

	/** @return array{int, int} */
	private static function cell(string $key) : array{
		return [(int) $key[0], (int) $key[2]];
	}

	private static function isHall(int $i, int $j) : bool{
		return ($i === self::HALL_I || $i === self::HALL_I + 1) && ($j === self::HALL_J || $j === self::HALL_J + 1);
	}

	/**
	 * The cells of the two lower storeys and which of them are corridors; the best of a few attempts.
	 * @return array{array<string, true>, array<string, true>}
	 */
	private static function house(Random $random) : array{
		$best = [];
		$bestCorridors = [];
		for($try = 0; $try < 12; ++$try){
			$free = static fn(int $i, int $j) : bool => $i >= 0 && $j >= 0 && $i < self::COLUMNS && $j < self::ROWS && !self::isHall($i, $j);
			$last = self::COLUMNS - 1;
			$corridors = [$last . ":" . (self::HALL_J - 1) => true, $last . ":" . (self::HALL_J + 2) => true];
			self::grow($random, $corridors, $free, $last, self::HALL_J - 1, self::WEST, 5 + $random->nextBoundedInt(4));
			$turn = $random->nextBoundedInt(2);
			for($k = 0; $k < $turn; ++$k){
				$corridors[$last . ":" . (self::HALL_J + 3 + $k)] = true;
			}
			self::grow($random, $corridors, $free, $last, self::HALL_J + 2 + $turn, self::WEST, 5 + $random->nextBoundedInt(4));

			$cells = $corridors;
			foreach([0, 1] as $a){
				foreach([0, 1] as $b){
					$cells[(self::HALL_I + $a) . ":" . (self::HALL_J + $b)] = true;
				}
				$cells[(self::HALL_I - 1) . ":" . (self::HALL_J + $a)] = true;
			}
			foreach($corridors as $key => $_){
				[$i, $j] = self::cell((string) $key);
				for($a = -1; $a <= 1; ++$a){
					for($b = -1; $b <= 1; ++$b){
						if($free($i + $a, $j + $b) && (abs($a) + abs($b) < 2 || $random->nextBoolean())){
							$cells[($i + $a) . ":" . ($j + $b)] = true;
						}
					}
				}
				//some rooms reach further from the corridor
				foreach(self::STEP as [$di, $dj]){
					if($free($i + $di, $j + $dj) && $free($i + 2 * $di, $j + 2 * $dj) && $random->nextBoundedInt(5) < 3){
						$cells[($i + 2 * $di) . ":" . ($j + 2 * $dj)] = true;
					}
				}
			}
			$cells = self::smooth($cells, $free);
			if(count($corridors) > count($bestCorridors)){
				[$best, $bestCorridors] = [$cells, $corridors];
			}
			if(count($corridors) >= 12){
				break;
			}
		}
		return [$best, $bestCorridors];
	}

	/**
	 * Lets a corridor run on from a cell and branch. Corridors keep their distance from each other.
	 *
	 * @param array<string, true> $corridors
	 * @param \Closure(int, int) : bool $free
	 */
	private static function grow(Random $random, array &$corridors, \Closure $free, int $i, int $j, int $direction, int $steps) : void{
		while($steps-- > 0){
			$nextI = $i + self::STEP[$direction][0];
			$nextJ = $j + self::STEP[$direction][1];
			$fits = $free($nextI, $nextJ) && !isset($corridors["$nextI:$nextJ"]);
			foreach(self::STEP as [$di, $dj]){
				if(($nextI + $di !== $i || $nextJ + $dj !== $j) && isset($corridors[($nextI + $di) . ":" . ($nextJ + $dj)])){
					$fits = false;
				}
			}
			//two cells of room between corridors that run next to each other
			foreach([1, 3] as $turn){
				[$di, $dj] = self::STEP[($direction + $turn) & 3];
				$fits = $fits && !isset($corridors[($nextI + 2 * $di) . ":" . ($nextJ + 2 * $dj)]);
			}
			if(!$fits){
				break;
			}
			[$i, $j] = [$nextI, $nextJ];
			$corridors["$i:$j"] = true;
			foreach([1, 3] as $turn){
				if($steps > 0 && $random->nextBoundedInt(3) === 0){
					self::grow($random, $corridors, $free, $i, $j, ($direction + $turn) & 3, min(3, $steps));
				}
			}
		}
	}

	/**
	 * Fills holes and places where two parts of the house touch only at a corner.
	 *
	 * @param array<string, true> $cells
	 * @param \Closure(int, int) : bool $allowed
	 * @return array<string, true>
	 */
	private static function smooth(array $cells, \Closure $allowed) : array{
		do{
			$changed = false;
			for($i = 0; $i < self::COLUMNS; ++$i){
				for($j = 0; $j < self::ROWS; ++$j){
					if(isset($cells["$i:$j"]) || !$allowed($i, $j)){
						continue;
					}
					$around = array_filter(self::STEP, static fn(array $step) : bool => isset($cells[($i + $step[0]) . ":" . ($j + $step[1])]));
					$corner = false;
					if(count($around) >= 2){
						foreach([[1, 1], [1, -1], [-1, 1], [-1, -1]] as [$a, $b]){
							$corner = $corner || (isset($cells[($i + $a) . ":$j"]) && isset($cells["$i:" . ($j + $b)]) && !isset($cells[($i + $a) . ":" . ($j + $b)]));
						}
					}
					if($corner || count($around) >= 3){
						$cells["$i:$j"] = true;
						$changed = true;
					}
				}
			}
		}while($changed);
		return $cells;
	}

	/**
	 * Splits what is no corridor into rooms and gives each a door to the corridor, if one is next to it.
	 *
	 * @param array<string, true> $cells
	 * @param array<string, true> $corridors
	 * @param array<string, true> $taken cells that are no rooms, besides hall and corridors
	 * @return list<MansionRoom>
	 */
	private static function rooms(Random $random, array $cells, array $corridors, array $taken = []) : array{
		$open = [];
		foreach($cells as $key => $_){
			[$i, $j] = self::cell((string) $key);
			if(!isset($corridors[$key]) && !isset($taken[$key]) && !self::isHall($i, $j)){
				$open[$key] = true;
			}
		}
		$order = array_keys($open);
		for($k = count($order) - 1; $k > 0; --$k){
			$other = $random->nextBoundedInt($k + 1);
			[$order[$k], $order[$other]] = [$order[$other], $order[$k]];
		}
		$rooms = [];
		foreach($order as $key){
			if(!isset($open[$key])){
				continue;
			}
			[$i, $j] = self::cell((string) $key);
			$room = null;
			foreach([[2, 2], $random->nextBoolean() ? [1, 2] : [2, 1], [1, 2], [2, 1], [1, 1]] as [$w, $d]){
				$places = [];
				for($a = 0; $a < $w; ++$a){
					for($b = 0; $b < $d; ++$b){
						$fits = true;
						for($k = 0; $k < $w * $d; ++$k){
							$fits = $fits && isset($open[($i - $a + $k % $w) . ":" . ($j - $b + ($k >= $w ? 1 : 0))]);
						}
						if($fits){
							$places[] = [$i - $a, $j - $b];
						}
					}
				}
				if($places !== []){
					[$a, $b] = $places[$random->nextBoundedInt(count($places))];
					$room = new MansionRoom($a, $b, $w, $d);
					break;
				}
			}
			if($room === null){
				continue;
			}
			$doors = [];
			foreach($room->cells() as [$a, $b]){
				unset($open["$a:$b"]);
				foreach(self::STEP as $side => [$di, $dj]){
					if(isset($corridors[($a + $di) . ":" . ($b + $dj)])){
						$doors[] = [$a, $b, $side];
					}
				}
			}
			if($doors !== []){
				$room->door = $doors[$random->nextBoundedInt(count($doors))];
			}
			$rooms[] = $room;
		}
		return $rooms;
	}

	/**
	 * Where a cell and a side of a template come to lie when it is mirrored and turned.
	 * @return array{int, int, int}
	 */
	private static function turned(int $a, int $b, int $side, int $width, int $depth, int $rotation, bool $mirror) : array{
		if($mirror){
			$a = $width - 1 - $a;
			$side = $side === self::EAST ? self::WEST : ($side === self::WEST ? self::EAST : $side);
		}
		for($k = 0; $k < $rotation; ++$k){
			[$a, $b] = [$depth - 1 - $b, $a];
			[$width, $depth] = [$depth, $width];
		}
		return [$a, $b, ($side + $rotation) & 3];
	}

	/**
	 * How a template has to be turned and mirrored for its door to come to the door of a room.
	 * @param bool $end the door is at the end of the template (south), not at the side of its first cell (east)
	 * @return array{int, bool}|null
	 */
	private static function fit(MansionRoom $room, bool $end, Random $random) : ?array{
		[$width, $depth] = [$room->w * $room->d === 4 ? 2 : 1, $room->w * $room->d === 1 ? 1 : 2];
		$options = [];
		foreach([0, 1, 2, 3] as $rotation){
			if(($rotation & 1 ? $depth : $width) !== $room->w){
				continue;
			}
			foreach([false, true] as $mirror){
				if($room->door !== null){
					[$a, $b, $side] = $end ?
						self::turned(0, $depth - 1, self::SOUTH, $width, $depth, $rotation, $mirror) :
						self::turned($width - 1, 0, self::EAST, $width, $depth, $rotation, $mirror);
					if([$room->i + $a, $room->j + $b, $side] !== $room->door){
						continue;
					}
				}
				$options[] = [$rotation, $mirror];
			}
		}
		return $options === [] ? null : $options[$random->nextBoundedInt(count($options))];
	}

	/**
	 * Turns a room of the second storey into the staircase and plans the third storey around its upper end.
	 *
	 * @param array<string, true> $below
	 * @param list<MansionRoom> $second
	 * @return array{array<string, true>, array<string, true>, list<MansionRoom>} cells, corridors and rooms
	 */
	private static function upperFloor(Random $random, array $below, array $second) : array{
		$best = null;
		foreach($second as $room){
			if($room->w * $room->d !== 2 || $room->door === null){
				continue;
			}
			$end = false;
			$fit = self::fit($room, false, $random);
			if($fit === null){
				$end = true;
				$fit = self::fit($room, true, $random);
			}
			if($fit === null){
				continue;
			}
			[$rotation, $mirror] = $fit;
			$own = [];
			foreach($room->cells() as [$a, $b]){
				$own["$a:$b"] = true;
			}
			$free = static fn(int $i, int $j) : bool => isset($below["$i:$j"]) && !isset($own["$i:$j"]) && !self::isHall($i, $j);
			//the upper landing: the stairs with the door at the side end in the second cell, the others in the first one
			foreach($end ? [self::EAST, self::WEST, self::NORTH] : [self::EAST, self::WEST, self::SOUTH] as $exit){
				[$a, $b, $side] = self::turned(0, $end ? 0 : 1, $exit, 1, 2, $rotation, $mirror);
				$a += $room->i;
				$b += $room->j;
				$firstI = $a + self::STEP[$side][0];
				$firstJ = $b + self::STEP[$side][1];
				if(!$free($firstI, $firstJ)){
					continue;
				}
				$corridors = ["$firstI:$firstJ" => true];
				foreach([0, 1, 3] as $turn){
					self::grow($random, $corridors, $free, $firstI, $firstJ, ($side + $turn) & 3, 2 + $random->nextBoundedInt(3));
				}
				if($best === null || count($corridors) > count($best[1])){
					$best = [$own, $corridors, $room, [$a, $b, $side], $rotation, $mirror, $end, $free];
				}
			}
		}
		if($best === null || count($best[1]) < 2){
			return [[], [], []];
		}
		[$own, $corridors, $room, $landing, $rotation, $mirror, $end, $free] = $best;
		$room->template = $end ? "1x2_d_stairs" : "1x2_c_stairs";
		$room->rotation = $rotation;
		$room->mirror = $mirror;
		$cells = $own + $corridors;
		foreach($corridors as $key => $_){
			[$i, $j] = self::cell((string) $key);
			foreach(self::STEP as [$di, $dj]){
				if($free($i + $di, $j + $dj)){
					$cells[($i + $di) . ":" . ($j + $dj)] = true;
				}
			}
		}
		$cells = self::smooth($cells, $free);
		$rooms = self::rooms($random, $cells, $corridors, $own);
		$top = new MansionRoom($room->i, $room->j, $room->w, $room->d);
		$top->door = $landing;
		$top->template = ""; //already there
		$rooms[] = $top;
		return [$cells, $corridors, $rooms];
	}

	/**
	 * Outer walls, corner pillars and the edge of the roof.
	 *
	 * @param array<string, true> $cells
	 * @param list<int> $levels
	 * @param array<string, true> $above cells with another storey on top
	 */
	private function outside(MansionPlan $plan, Random $random, array $cells, array $levels, int $roof, array $above) : void{
		$has = static fn(int $i, int $j) : bool => isset($cells["$i:$j"]);
		foreach($cells as $key => $_){
			[$i, $j] = self::cell((string) $key);
			$x = $i * 8;
			$z = $j * 8;
			foreach(self::STEP as $side => [$di, $dj]){
				if($has($i + $di, $j + $dj)){
					continue;
				}
				//the templates face east with the wall in their first column; the run along the wall is 8 long
				[$wallX, $wallZ, $roofX, $roofZ] = match($side){
					self::EAST => [$x + 8, $z + 1, $x + 7, $z + 1],
					self::SOUTH => [$x + 1, $z + 8, $x + 1, $z + 7],
					self::WEST => [$x - 1, $z, $x - 2, $z],
					default => [$x, $z - 1, $x, $z - 2],
				};
				if($side !== self::EAST || !self::isHall($i, $j)){
					foreach($levels as $level){
						$plan->put($random->nextBoundedInt(3) === 0 ? "wall_flat" : "wall_window", $wallX, $level, $wallZ, $side, true);
					}
				}
				if(isset($above[$key])){
					$plan->put("small_wall", $wallX, $roof, $wallZ, $side, true);
				}else{
					$plan->put("roof_front", $roofX, $roof, $roofZ, $side, true);
				}
			}
		}
		//corners: a pillar outside, a roof corner on top
		$bottom = $levels[0];
		for($i = 0; $i <= self::COLUMNS; ++$i){
			for($j = 0; $j <= self::ROWS; ++$j){
				$around = [[$i, $j], [$i - 1, $j], [$i - 1, $j - 1], [$i, $j - 1]]; //south-east, south-west, north-west, north-east
				$inside = array_filter($around, static fn(array $cell) : bool => $has($cell[0], $cell[1]));
				$x = $i * 8;
				$z = $j * 8;
				if(count($inside) === 1){
					//rotation 0 is the south-east corner of the house: the house lies north-west of it
					$rotation = [2 => 0, 3 => 1, 0 => 2, 1 => 3][array_keys($inside)[0]];
					$westward = $rotation === 1 || $rotation === 2;
					$northward = $rotation === 2 || $rotation === 3;
					[$ci, $cj] = array_values($inside)[0];
					$covered = isset($above["$ci:$cj"]);
					$plan->pillar($x, $z, $westward ? -1 : 1, $northward ? -1 : 1, $bottom, $covered ? $roof + 2 : $roof - 1);
					if(!$covered){
						$plan->put("roof_corner", $x + ($westward ? -2 : -1), $roof, $z + ($northward ? -2 : -1), $rotation, true);
					}
				}elseif(count($inside) === 3){
					$missing = !isset($inside[0]) ? 0 : (!isset($inside[1]) ? 1 : (!isset($inside[2]) ? 2 : 3));
					$westward = $missing === 1 || $missing === 2;
					$northward = $missing === 2 || $missing === 3;
					$open = false;
					foreach([($missing + 1) & 3, ($missing + 3) & 3] as $neighbour){
						[$ci, $cj] = $around[$neighbour];
						$open = $open || !isset($above["$ci:$cj"]);
					}
					if($open){
						$plan->put("roof_inner_corner", $x + ($westward ? -2 : -1), $roof, $z + ($northward ? -2 : -1), $missing, true);
					}
				}
			}
		}
	}

	/**
	 * Rooms, corridors, inner walls and doors of a storey.
	 *
	 * @param array<string, true> $cells
	 * @param array<string, true> $corridors
	 * @param list<MansionRoom> $rooms
	 */
	private function floor(MansionPlan $plan, Random $random, array $cells, array $corridors, array $rooms, int $floor) : void{
		$y = self::FLOORS[$floor];
		$suffix = $floor === 0 ? "_1" : "_2";
		$roomOf = [];
		$doors = []; //"i:j:side" (east or south side of a cell) => true
		foreach($cells as $key => $_){
			[$i, $j] = self::cell((string) $key);
			$roomOf[$key] = isset($corridors[$key]) ? self::CORRIDOR : self::HALL;
		}
		foreach($rooms as $id => $room){
			foreach($room->cells() as [$a, $b]){
				$roomOf["$a:$b"] = $id + 2;
			}
			if($room->door !== null){
				$doors[self::line(...$room->door)] = true;
			}
			if($room->template === null){
				[$side, $end, $secret] = self::ROOMS[min(1, $floor)][$room->w * $room->d];
				$atEnd = false;
				$fit = self::fit($room, false, $random);
				if($fit === null && $end !== []){
					$atEnd = true;
					$fit = self::fit($room, true, $random);
				}
				$names = $room->door === null ? $secret : ($atEnd ? $end : $side);
				$room->template = $names[$random->nextBoundedInt(count($names))];
				[$room->rotation, $room->mirror] = $fit ?? [0, false];
			}
			if($room->template !== ""){
				$plan->put($room->template, $room->i * 8 + 1, $y, $room->j * 8 + 1, $room->rotation, mirror: $room->mirror);
			}
		}
		foreach($corridors as $key => $_){
			[$i, $j] = self::cell((string) $key);
			$plan->put("corridor_floor", $i * 8 + 1, $y, $j * 8 + 1, 0);
		}

		$passages = [];
		foreach($cells as $key => $_){
			[$i, $j] = self::cell((string) $key);
			$x = $i * 8;
			$z = $j * 8;
			$id = $roomOf[$key];
			foreach([self::EAST, self::SOUTH] as $side){
				[$di, $dj] = self::STEP[$side];
				$other = $roomOf[($i + $di) . ":" . ($j + $dj)] ?? null;
				if($other === null || ($other === $id && $id !== self::CORRIDOR)){
					continue; //outside or inside of the same room
				}
				if($id === self::HALL && $side === self::SOUTH){
					//the hall template brings this wall with its passage, only the carpet goes on behind it
					if($other === self::CORRIDOR && $i === self::HALL_I + 1){
						$passages[] = [$x, $z, $side, false];
					}
					continue;
				}
				if($id === self::CORRIDOR && ($other === self::CORRIDOR || ($other === self::HALL && $i === self::HALL_I + 1))){
					$passages[] = [$x, $z, $side, true];
					continue;
				}
				$name = isset($doors[self::line($i, $j, $side)]) ? "indoors_door" : "indoors_wall";
				$plan->put($name . $suffix, $side === self::EAST ? $x + 8 : $x, $y, $side === self::EAST ? $z + 1 : $z + 8, $side);
			}
		}
		//arches between the parts of a corridor, after the floors of both sides
		foreach($passages as [$x, $z, $side, $arch]){
			if($side === self::EAST){
				$plan->put("carpet_west" . $suffix, $x + 8, $y, $z, 0);
				$plan->put("carpet_east", $x + 6, $y + 1, $z + 2, 0);
			}else{
				if($arch){
					$plan->put("carpet_south" . $suffix, $x, $y, $z + 6, 0);
				}
				$plan->put("carpet_north", $x + 2, $y + 1, $z + 9, 0);
			}
		}
	}

	private static function line(int $i, int $j, int $side) : string{
		return match($side){
			self::WEST => ($i - 1) . ":$j:" . self::EAST,
			self::NORTH => "$i:" . ($j - 1) . ":" . self::SOUTH,
			default => "$i:$j:$side",
		};
	}

	/**
	 * Puts a template with the lowest corner of its turned box at a place of the plan.
	 * @internal for {@link MansionPlan}
	 */
	public static function template(StructureStart $start, Random $random, string $name, int $x, int $y, int $z, int $rotation, bool $skipAir, bool $mirror) : void{
		TemplateStructure::part($start, $random, $name, $x, $y, $z, $rotation, loot: self::CHESTS, skipAir: $skipAir, mobs: self::MOBS, mirror: $mirror);
	}
}

/** A room of one, two or four cells. */
final class MansionRoom{
	/** @var array{int, int, int}|null cell and side of the door; secret rooms have none */
	public ?array $door = null;
	/** null: not chosen yet, "": nothing to draw */
	public ?string $template = null;
	public int $rotation = 0;
	public bool $mirror = false;

	public function __construct(
		public readonly int $i,
		public readonly int $j,
		public readonly int $w,
		public readonly int $d
	){}

	/** @return list<array{int, int}> */
	public function cells() : array{
		$cells = [];
		for($a = 0; $a < $this->w; ++$a){
			for($b = 0; $b < $this->d; ++$b){
				$cells[] = [$this->i + $a, $this->j + $b];
			}
		}
		return $cells;
	}
}

/** Turns places of the plan (entrance in the east) into places of the world. */
final class MansionPlan{

	public function __construct(
		private StructureStart $start,
		private Random $random,
		private int $x,
		private int $z,
		public int $y,
		private int $rotation
	){}

	/** @return array{int, int, int, int} lowest and highest x and z in the world: x, z, x, z */
	public function box(int $x0, int $z0, int $x1, int $z1) : array{
		[$ax, $az] = Jigsaw::rotate($x0, $z0, $this->rotation);
		[$bx, $bz] = Jigsaw::rotate($x1, $z1, $this->rotation);
		return [$this->x + min($ax, $bx), $this->z + min($az, $bz), $this->x + max($ax, $bx), $this->z + max($az, $bz)];
	}

	/** Puts a template with the lowest corner of its turned box at a place. */
	public function put(string $name, int $minX, int $y, int $minZ, int $rotation, bool $skipAir = false, bool $mirror = false) : void{
		$name = "woodland_mansion/" . $name;
		$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => $name], 0, 0, 0, $rotation);
		[$x, $z] = Jigsaw::rotate($minX - $box[0], $minZ - $box[2], $this->rotation);
		TemplateMansion::template($this->start, $this->random, $name, $this->x + $x, $this->y + $y, $this->z + $z, ($rotation + $this->rotation) & 3, $skipAir, $mirror);
	}

	/** Foundation, empty inside, posts on the crossings of the wall lines and the flat roof of a cell. */
	public function shell(string $key, int $roof) : void{
		$y = $this->y;
		[$x0, $z0, $x1, $z1] = $this->box((int) $key[0] * 8, (int) $key[2] * 8, (int) $key[0] * 8 + 8, (int) $key[2] * 8 + 8);
		$this->start->add(new StructurePiece($x0, $y - 1, $z0, $x1, $y + $roof, $z1, static function(StructureCanvas $c, Random $r) use ($x0, $z0, $x1, $z1, $y, $roof) : void{
			$c->fill($x0, $y + 1, $z0, $x1, $y + $roof - 1, $z1, VanillaBlocks::AIR());
			$c->fill($x0, $y, $z0, $x1, $y, $z1, VanillaBlocks::BIRCH_PLANKS());
			for($x = $x0; $x <= $x1; ++$x){
				for($z = $z0; $z <= $z1; ++$z){
					$c->foundation($x, $y - 1, $z, VanillaBlocks::COBBLESTONE(), 20);
				}
			}
			foreach([$x0, $x1] as $x){
				foreach([$z0, $z1] as $z){
					$c->fill($x, $y + 1, $z, $x, $y + $roof - 1, $z, VanillaBlocks::DARK_OAK_LOG());
				}
			}
			$c->fill($x0, $y + $roof, $z0, $x1, $y + $roof, $z1, VanillaBlocks::DARK_OAK_PLANKS());
		}, 0));
	}

	/** Pillar at an outer corner, two wide towards $dx and $dz. */
	public function pillar(int $x, int $z, int $dx, int $dz, int $bottom, int $top) : void{
		$columns = [];
		foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$a, $b]){
			[$cx, $cz] = Jigsaw::rotate($x + $a * $dx, $z + $b * $dz, $this->rotation);
			$columns[] = [$this->x + $cx, $this->z + $cz, $a + $b === 2];
		}
		[$x0, $z0, $x1, $z1] = $this->box($x, $z, $x + $dx, $z + $dz);
		$bottom += $this->y;
		$top += $this->y;
		$this->start->add(new StructurePiece($x0, $bottom, $z0, $x1, $top, $z1, static function(StructureCanvas $c, Random $r) use ($columns, $bottom, $top) : void{
			foreach($columns as [$cx, $cz, $outer]){
				$c->fill($cx, $bottom, $cz, $cx, $top, $cz, $outer ? VanillaBlocks::COBBLESTONE_WALL() : VanillaBlocks::COBBLESTONE());
			}
		}, 0));
	}
}
