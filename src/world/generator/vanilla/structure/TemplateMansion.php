<?php

/*
 * BetterPMMP - woodland mansions put together from the game's own rooms, walls and roofs.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\utils\DyeColor;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use function array_filter;
use function array_keys;
use function count;
use function in_array;
use function intdiv;
use function str_contains;

/**
 * The floor plan is our own: two storeys on a grid of 8x8 cells, a cross of corridors, an entrance hall with the
 * stairs in the east, and rooms of one, two or four cells around it. What stands there are the original templates
 * (see {@link VanillaTemplates}); without them {@link WoodlandMansion} is used.
 *
 * The inside of cell (i, j) is x 8i+1..8i+7 and z 8j+1..8j+7, the lines between the cells carry the walls.
 */
final class TemplateMansion extends SimpleStructure{
	private const COLUMNS = 6;
	private const ROWS = 7;
	private const CORRIDOR_COLUMN = 2;
	private const CORRIDOR_ROW = 4;
	private const FLOORS = [0, 8];
	private const ROOF = 19;

	private const EAST = 0;
	private const SOUTH = 1;
	private const WEST = 2;
	private const NORTH = 3;
	private const STEP = [[1, 0], [0, 1], [-1, 0], [0, -1]];

	private const CHESTS = [
		"ChestWest" => ["woodland_mansion", "west"], "ChestEast" => ["woodland_mansion", "east"],
		"ChestNorth" => ["woodland_mansion", "north"], "ChestSouth" => ["woodland_mansion", "south"],
	];
	private const MOBS = ["Warrior" => "vindicator", "Mage" => "evoker", "Group of Allays" => "allay"];

	/** @var array<string, array<string, true>> template => free sides, "side:cell" */
	private static array $openings = [];

	public function __construct(){
		parent::__construct("woodland_mansion", 80, 20, 10387319, 5, [B::ROOFED_FOREST, B::ROOFED_FOREST_MUTATED], true, true);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		$x0 = $x - self::COLUMNS * 4;
		$z0 = $z - self::ROWS * 4;
		$x1 = $x0 + self::COLUMNS * 8;
		$z1 = $z0 + self::ROWS * 8;
		$y = self::averageLevel($ctx, $x0, $z0, $x1, $z1);
		if($y <= 60){
			return false;
		}

		//which cells belong to the house: corners may be missing
		$cells = [];
		for($i = 0; $i < self::COLUMNS; ++$i){
			for($j = 0; $j < self::ROWS; ++$j){
				$cells["$i:$j"] = true;
			}
		}
		foreach([[0, 1, 5, 6], [4, 5, 0, 1], [0, 1, 0, 1], [4, 5, 5, 6]] as [$fromI, $toI, $fromJ, $toJ]){
			if($random->nextBoundedInt(3) === 0){
				for($i = $fromI; $i <= $toI; ++$i){
					for($j = $fromJ; $j <= $toJ; ++$j){
						unset($cells["$i:$j"]);
					}
				}
			}
		}

		$ground = new JigsawPiece(["element_type" => "minecraft:single_pool_element", "location" => "woodland_mansion/roof", "projection" => "rigid"],
			$x0, $y, $z0, 0, [$x0 - 2, $y, $z0 - 2, $x1 + 5, $y + self::ROOF + 4, $z1 + 2], 1);
		for($cx = ($x0 - 12) >> 4; $cx <= ($x1 + 15) >> 4; ++$cx){
			for($cz = ($z0 - 12) >> 4; $cz <= ($z1 + 12) >> 4; ++$cz){
				$start->addGround(new StructurePiece($cx << 4, $y, $cz << 4, ($cx << 4) + 15, $y + self::ROOF, ($cz << 4) + 15,
					static fn(StructureCanvas $c, Random $r) => TerrainAdapter::level($c, [$ground], $cx << 4, $cz << 4, false)));
			}
		}
		foreach($cells as $key => $_){
			[$i, $j] = self::cell($key);
			$start->add(self::shell($x0 + $i * 8, $y, $z0 + $j * 8));
		}

		$this->outside($start, $random, $cells, $x0, $y, $z0);
		foreach(self::FLOORS as $floor => $level){
			$this->floor($start, $random, $cells, $floor, $x0, $y + $level, $z0);
		}
		TemplateStructure::part($start, $random, "woodland_mansion/entrance", $x0 + (self::COLUMNS - 2) * 8, $y, $z0 + 2 * 8 + 1, 0, loot: self::CHESTS, skipAir: false, mobs: self::MOBS);
		return true;
	}

	/** @return array{int, int} */
	private static function cell(string $key) : array{
		return [(int) $key[0], (int) $key[2]];
	}

	private static function isHall(int $i, int $j) : bool{
		return $i >= self::COLUMNS - 2 && ($j === 2 || $j === 3);
	}

	private static function isCorridor(int $i, int $j) : bool{
		return $i === self::CORRIDOR_COLUMN || $j === self::CORRIDOR_ROW;
	}

	/** Foundation, empty inside, posts on the crossings of the wall lines and the flat roof of a cell. */
	private static function shell(int $x, int $y, int $z) : StructurePiece{
		return new StructurePiece($x, $y - 1, $z, $x + 8, $y + self::ROOF, $z + 8, static function(StructureCanvas $c, Random $r) use ($x, $y, $z) : void{
			$c->fill($x, $y + 1, $z, $x + 8, $y + self::ROOF - 1, $z + 8, VanillaBlocks::AIR());
			$c->fill($x, $y, $z, $x + 8, $y, $z + 8, VanillaBlocks::BIRCH_PLANKS());
			for($dx = 0; $dx <= 8; ++$dx){
				for($dz = 0; $dz <= 8; ++$dz){
					$c->foundation($x + $dx, $y - 1, $z + $dz, VanillaBlocks::COBBLESTONE(), 20);
				}
			}
			foreach([0, 8] as $dx){
				foreach([0, 8] as $dz){
					$c->fill($x + $dx, $y + 1, $z + $dz, $x + $dx, $y + self::ROOF - 1, $z + $dz, VanillaBlocks::DARK_OAK_LOG());
				}
			}
			$c->fill($x, $y + self::ROOF, $z, $x + 8, $y + self::ROOF, $z + 8, VanillaBlocks::DARK_OAK_PLANKS());
		}, 0);
	}

	/** Puts a template with the lowest corner of its turned box at a place. */
	private static function put(StructureStart $start, Random $random, string $name, int $minX, int $y, int $minZ, int $rotation, bool $skipAir = false) : void{
		$name = "woodland_mansion/" . $name;
		$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => $name], 0, 0, 0, $rotation);
		TemplateStructure::part($start, $random, $name, $minX - $box[0], $y, $minZ - $box[2], $rotation, loot: self::CHESTS, skipAir: $skipAir, mobs: self::MOBS);
	}

	/**
	 * Outer walls, corner pillars and the edge of the roof.
	 *
	 * @param array<string, true> $cells
	 */
	private function outside(StructureStart $start, Random $random, array $cells, int $x0, int $y, int $z0) : void{
		$has = static fn(int $i, int $j) : bool => isset($cells["$i:$j"]);
		foreach($cells as $key => $_){
			[$i, $j] = self::cell($key);
			$x = $x0 + $i * 8;
			$z = $z0 + $j * 8;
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
				if(!($side === self::EAST && self::isHall($i, $j))){
					foreach(self::FLOORS as $level){
						self::put($start, $random, $random->nextBoundedInt(3) === 0 ? "wall_flat" : "wall_window", $wallX, $y + $level, $wallZ, $side, true);
					}
				}
				self::put($start, $random, "roof_front", $roofX, $y + 16, $roofZ, $side, true);
			}
		}
		//corners: a pillar outside, a roof corner on top
		for($i = 0; $i <= self::COLUMNS; ++$i){
			for($j = 0; $j <= self::ROWS; ++$j){
				$around = [$has($i, $j), $has($i - 1, $j), $has($i - 1, $j - 1), $has($i, $j - 1)]; //south-east, south-west, north-west, north-east
				$count = count(array_filter($around));
				$x = $x0 + $i * 8;
				$z = $z0 + $j * 8;
				if($count === 1){
					//rotation 0 is the south-east corner of the house: the house lies north-west of it
					$rotation = $around[2] ? 0 : ($around[3] ? 1 : ($around[0] ? 2 : 3));
					$westward = $rotation === 1 || $rotation === 2;
					$northward = $rotation === 2 || $rotation === 3;
					$start->add(new StructurePiece($x - 1, $y, $z - 1, $x + 1, $y + 15, $z + 1, static function(StructureCanvas $c, Random $r) use ($x, $y, $z, $westward, $northward) : void{
						foreach([0, 1] as $dx){
							foreach([0, 1] as $dz){
								$c->fill($x + ($westward ? -$dx : $dx), $y, $z + ($northward ? -$dz : $dz), $x + ($westward ? -$dx : $dx), $y + 15, $z + ($northward ? -$dz : $dz),
									$dx + $dz === 2 ? VanillaBlocks::COBBLESTONE_WALL() : VanillaBlocks::COBBLESTONE());
							}
						}
					}, 0));
					self::put($start, $random, "roof_corner", $x + ($westward ? -2 : -1), $y + 16, $z + ($northward ? -2 : -1), $rotation, true);
				}elseif($count === 3){
					$rotation = !$around[0] ? 0 : (!$around[1] ? 1 : (!$around[2] ? 2 : 3));
					$westward = $rotation === 1 || $rotation === 2;
					$northward = $rotation === 2 || $rotation === 3;
					self::put($start, $random, "roof_inner_corner", $x + ($westward ? -2 : -1), $y + 16, $z + ($northward ? -2 : -1), $rotation, true);
				}
			}
		}
	}

	/**
	 * Rooms, corridors, inner walls and doors of a storey.
	 *
	 * @param array<string, true> $cells
	 */
	private function floor(StructureStart $start, Random $random, array $cells, int $floor, int $x0, int $y, int $z0) : void{
		//1. split the cells into rooms; 0 = corridor, 1 = entrance hall
		$roomOf = [];
		$rooms = [0 => [], 1 => []];
		foreach($cells as $key => $_){
			[$i, $j] = self::cell($key);
			if(self::isHall($i, $j)){
				$roomOf[$key] = 1;
			}elseif(self::isCorridor($i, $j)){
				$roomOf[$key] = 0;
			}
		}
		foreach($cells as $key => $_){
			if(isset($roomOf[$key])){
				continue;
			}
			[$i, $j] = self::cell($key);
			$free = static fn(int $di, int $dj) : bool => isset($cells[($i + $di) . ":" . ($j + $dj)]) && !isset($roomOf[($i + $di) . ":" . ($j + $dj)]);
			$roll = $random->nextBoundedInt(10);
			$size = [1, 1];
			if($roll < 4 && $free(1, 0) && $free(0, 1) && $free(1, 1)){
				$size = [2, 2];
			}elseif($roll < 8 && $free(0, 1)){
				$size = [1, 2];
			}elseif($roll < 9 && $free(1, 0)){
				$size = [2, 1];
			}
			$id = count($rooms);
			$rooms[$id] = [$i, $j, $size[0], $size[1]];
			for($di = 0; $di < $size[0]; ++$di){
				for($dj = 0; $dj < $size[1]; ++$dj){
					$roomOf[($i + $di) . ":" . ($j + $dj)] = $id;
				}
			}
		}

		//2. one door per room, towards the corridor or a room that can already be reached
		$doors = []; //"i:j:side" (east or south side of a cell) => true
		$entry = [];
		$reached = [0 => true, 1 => true];
		do{
			$changed = false;
			foreach($rooms as $id => $room){
				if(isset($reached[$id])){
					continue;
				}
				[$i, $j, $w, $d] = $room;
				$options = [];
				for($di = 0; $di < $w; ++$di){
					for($dj = 0; $dj < $d; ++$dj){
						foreach(self::STEP as $side => [$sx, $sz]){
							$other = $roomOf[($i + $di + $sx) . ":" . ($j + $dj + $sz)] ?? null;
							if($other !== null && $other !== $id && $other !== 1 && isset($reached[$other])){
								$options[$other === 0 ? 0 : 1][] = [$i + $di, $j + $dj, $side];
							}
						}
					}
				}
				$options = $options[0] ?? $options[1] ?? [];
				if($options !== []){
					$entry[$id] = $options;
					$reached[$id] = true;
					$changed = true;
				}
			}
		}while($changed);

		//3. rooms, turned so that a free side lies behind the door
		foreach($rooms as $id => $room){
			if($id < 2){
				continue;
			}
			[$i, $j, $w, $d] = $room;
			[$name, $rotation, $door] = $this->choose($random, $floor, $room, $entry[$id] ?? []);
			self::put($start, $random, $name, $x0 + $i * 8 + 1, $y, $z0 + $j * 8 + 1, $rotation);
			if($door !== null){
				[$di, $dj, $side] = $door;
				$doors[self::line($di, $dj, $side)] = true;
			}
		}

		//4. corridors and the walls between the cells
		$height = $floor === 0 ? 7 : 10;
		$suffix = $floor === 0 ? "_1" : "_2";
		$carpets = [];
		foreach($cells as $key => $_){
			[$i, $j] = self::cell($key);
			$x = $x0 + $i * 8;
			$z = $z0 + $j * 8;
			$id = $roomOf[$key];
			if($id === 0){
				self::put($start, $random, "corridor_floor", $x + 1, $y, $z + 1, 0);
			}
			foreach([self::EAST, self::SOUTH] as $side){
				[$di, $dj] = self::STEP[$side];
				$other = $roomOf[($i + $di) . ":" . ($j + $dj)] ?? null;
				if($other === null || ($other === $id && $id !== 0)){
					continue; //outside or inside of the same room
				}
				if($id === 1 && $other === 0){
					//the hall template brings this wall, open towards the corridor only in its eastern half
					continue;
				}
				if($id === 0 && $other === 0){
					$carpets[] = [$x, $z, $side]; //after the floors of both cells
					continue;
				}
				$name = isset($doors[self::line($i, $j, $side)]) ? "indoors_door" : "indoors_wall";
				self::put($start, $random, $name . $suffix, $side === self::EAST ? $x + 8 : $x, $y, $side === self::EAST ? $z + 1 : $z + 8, $side, false);
			}
		}
		foreach($carpets as [$x, $z, $side]){
			self::carpet($start, $x, $y, $z, $side, $height);
		}
		//runner from the hall into the corridor (cell row below the hall)
		$last = (self::COLUMNS - 1) * 8;
		$start->add(new StructurePiece($x0 + $last + 1, $y + 1, $z0 + self::CORRIDOR_ROW * 8 + 1, $x0 + $last + 7, $y + 1, $z0 + self::CORRIDOR_ROW * 8 + 2,
			static function(StructureCanvas $c, Random $r) use ($x0, $y, $z0, $last) : void{
				self::runner($c, $x0 + $last + 2, $y + 1, $z0 + self::CORRIDOR_ROW * 8 + 1, true, 2);
			}, 0));
	}

	private static function line(int $i, int $j, int $side) : string{
		return match($side){
			self::WEST => ($i - 1) . ":$j:" . self::EAST,
			self::NORTH => "$i:" . ($j - 1) . ":" . self::SOUTH,
			default => "$i:$j:$side",
		};
	}

	/** Opens the line between two corridor cells and joins their carpets. */
	private static function carpet(StructureStart $start, int $x, int $y, int $z, int $side, int $height) : void{
		$east = $side === self::EAST;
		$minX = $east ? $x + 6 : $x + 1;
		$minZ = $east ? $z + 1 : $z + 6;
		$start->add(new StructurePiece($minX, $y, $minZ, $east ? $x + 10 : $x + 7, $y + $height, $east ? $z + 7 : $z + 10, static function(StructureCanvas $c, Random $r) use ($x, $y, $z, $east, $height) : void{
			if($east){
				$c->fill($x + 8, $y + 1, $z + 1, $x + 8, $y + $height, $z + 7, VanillaBlocks::AIR());
				$c->fill($x + 8, $y, $z + 1, $x + 8, $y, $z + 7, VanillaBlocks::BIRCH_PLANKS());
				self::runner($c, $x + 6, $y + 1, $z + 2, false, 5);
			}else{
				$c->fill($x + 1, $y + 1, $z + 8, $x + 7, $y + $height, $z + 8, VanillaBlocks::AIR());
				$c->fill($x + 1, $y, $z + 8, $x + 7, $y, $z + 8, VanillaBlocks::BIRCH_PLANKS());
				self::runner($c, $x + 2, $y + 1, $z + 6, true, 5);
			}
		}, 0));
	}

	/** Red carpet with white edges, five wide. */
	private static function runner(StructureCanvas $c, int $x, int $y, int $z, bool $alongZ, int $length) : void{
		$red = VanillaBlocks::CARPET()->setColor(DyeColor::RED);
		$white = VanillaBlocks::CARPET()->setColor(DyeColor::WHITE);
		for($a = 0; $a < $length; ++$a){
			for($b = 0; $b < 5; ++$b){
				$c->set($x + ($alongZ ? $b : $a), $y, $z + ($alongZ ? $a : $b), $b === 0 || $b === 4 ? $white : $red);
			}
		}
	}

	/**
	 * A template for a room and the door that fits it.
	 *
	 * @param array{int, int, int, int} $room
	 * @param list<array{int, int, int}> $entries possible doors: cell and side
	 * @return array{string, int, array{int, int, int}|null}
	 */
	private function choose(Random $random, int $floor, array $room, array $entries) : array{
		[$i, $j, $w, $d] = $room;
		$names = match($w * $d){
			1 => $floor === 0 ? ["1x1_a1", "1x1_a2", "1x1_a3", "1x1_a4", "1x1_a5"] : ["1x1_b1", "1x1_b2", "1x1_b3", "1x1_b4", "1x1_b5"],
			2 => $floor === 0
				? ["1x2_a1", "1x2_a2", "1x2_a4", "1x2_a5", "1x2_a6", "1x2_a7", "1x2_a8", "1x2_a9", "1x2_b1", "1x2_b2", "1x2_b3", "1x2_b4", "1x2_b5"]
				: ["1x2_c1", "1x2_c2", "1x2_c3", "1x2_c4", "1x2_d1", "1x2_d2", "1x2_d3", "1x2_d4", "1x2_d5"],
			default => $floor === 0 ? ["2x2_a1", "2x2_a2", "2x2_a3", "2x2_a4"] : ["2x2_b1", "2x2_b2", "2x2_b3", "2x2_b4", "2x2_b5"],
		};
		$rotations = $w === $d ? [0, 1, 2, 3] : ($w < $d ? [0, 2] : [1, 3]);
		$options = [];
		foreach($names as $name){
			$open = self::openings($name);
			foreach($rotations as $rotation){
				foreach($entries as $entry){
					[$ci, $cj, $side] = $entry;
					//the door as the template sees it before it is turned
					$original = ($side - $rotation + 4) & 3;
					$index = $side === self::EAST || $side === self::WEST ? $cj - $j : $ci - $i;
					$length = $side === self::EAST || $side === self::WEST ? $d : $w;
					//turning reverses the direction along a side for these combinations
					if(self::isReversed($side, $rotation)){
						$index = $length - 1 - $index;
					}
					if(isset($open["$original:$index"])){
						$options[$name][] = [$rotation, $entry];
					}
				}
			}
		}
		if($options === []){
			return [$names[$random->nextBoundedInt(count($names))], $rotations[$random->nextBoundedInt(count($rotations))], $entries[0] ?? null];
		}
		$keys = array_keys($options);
		$name = $keys[$random->nextBoundedInt(count($keys))];
		[$rotation, $entry] = $options[$name][$random->nextBoundedInt(count($options[$name]))];
		return [(string) $name, $rotation, $entry];
	}

	private static function isReversed(int $side, int $rotation) : bool{
		//unit step along the turned side (towards +z or +x), turned back
		[$dx, $dz] = $side === self::EAST || $side === self::WEST ? [0, 1] : [1, 0];
		[$bx, $bz] = Jigsaw::rotate($dx, $dz, 4 - $rotation);
		return $bx + $bz < 0;
	}

	/**
	 * Sides of a room template at which one can walk in through a door.
	 * @return array<string, true>
	 */
	private static function openings(string $name) : array{
		if(isset(self::$openings[$name])){
			return self::$openings[$name];
		}
		$template = JavaTemplate::get("woodland_mansion/" . $name);
		if($template === null){
			return [];
		}
		$blocked = [];
		foreach($template->blocks as [$x, $y, $z, $block]){
			if(($y === 1 || $y === 2) && !in_array($block, ["air", "structure_block"], true) && !str_contains($block, "carpet")){
				$blocked["$x:$z"] = true;
			}
		}
		$free = static function(int $x, int $z, bool $alongZ) use ($blocked) : bool{
			for($i = 2; $i <= 4; ++$i){
				if(isset($blocked[($alongZ ? $x : $x + $i) . ":" . ($alongZ ? $z + $i : $z)])){
					return false;
				}
			}
			return true;
		};
		$result = [];
		for($k = 0; $k < intdiv($template->sizeZ + 1, 8); ++$k){
			if($free($template->sizeX - 1, $k * 8, true)){
				$result[self::EAST . ":$k"] = true;
			}
			if($free(0, $k * 8, true)){
				$result[self::WEST . ":$k"] = true;
			}
		}
		for($k = 0; $k < intdiv($template->sizeX + 1, 8); ++$k){
			if($free($k * 8, $template->sizeZ - 1, false)){
				$result[self::SOUTH . ":$k"] = true;
			}
			if($free($k * 8, 0, false)){
				$result[self::NORTH . ":$k"] = true;
			}
		}
		return self::$openings[$name] = $result;
	}
}
