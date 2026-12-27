<?php

/*
 * BetterPMMP - strongholds with end portal rooms.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function abs;
use function array_splice;
use function cos;
use function count;
use function crc32;
use function max;
use function min;
use function sin;
use const M_PI;

/**
 * Stronghold: spiral stairs, a large junction and from there corridors, turns, crossings, prisons, stores and
 * libraries, with exactly one end portal room. Room sizes, frequencies and limits are those of the game.
 * Placement follows vanilla's concentric rings (3, 6, 10, ... per ring).
 */
final class Stronghold extends PiecewiseStructure{

	private const RINGS = [3, 6, 10, 15, 21, 28, 36, 9];
	private const MAX_PIECES = 100;
	private const MAX_DEPTH = 50;
	private const REACH = 96;

	/** [width, height, length, entrance x, floor y] - the entrance is in the wall at z = 0 */
	private const SIZES = [
		"spiral" => [5, 11, 5, 2, 6],
		"corridor" => [5, 5, 7, 2, 0],
		"chest" => [5, 5, 7, 2, 0],
		"stairs" => [5, 11, 8, 2, 6],
		"left" => [5, 5, 5, 2, 0],
		"right" => [5, 5, 5, 2, 0],
		"crossing" => [11, 7, 11, 5, 0],
		"prison" => [9, 5, 11, 2, 0],
		"junction" => [10, 9, 11, 5, 2],
		"library" => [14, 11, 15, 5, 0],
		"low_library" => [14, 6, 15, 5, 0],
		"portal" => [11, 8, 16, 5, 0],
	];

	/** [x, z of the wall, floor height difference, turn] */
	private const EXITS = [
		"spiral" => [[2, 4, -6, 0, false]],
		"corridor" => [[2, 6, 0, 0, false]],
		"chest" => [[2, 6, 0, 0, false]],
		"stairs" => [[2, 7, -6, 0, false]],
		"left" => [[0, 2, 0, -1, false]],
		"right" => [[4, 2, 0, 1, false]],
		"crossing" => [[5, 10, 0, 0, false], [0, 5, 0, -1, false], [10, 5, 0, 1, false]],
		"prison" => [[2, 10, 0, 0, false]],
		"junction" => [[6, 10, -2, 0, false]],
	];
	/** Doors that are only there now and then: [door, missing in one of so many cases] */
	private const SIDE_DOORS = [
		"corridor" => [[[0, 3, 0, -1, false], 2], [[4, 3, 0, 1, false], 2]],
		"junction" => [[[0, 2, 0, -1, false], 2], [[9, 2, 0, 1, false], 2], [[0, 8, 2, -1, false], 2], [[9, 8, 2, 1, false], 3]],
	];

	/** type => [weight, how many at most (0 = any number), may follow itself, from which depth on] */
	private const ROOMS = [
		"corridor" => [40, 0, false, 0],
		"prison" => [5, 5, false, 0],
		"left" => [20, 0, false, 0],
		"right" => [20, 0, false, 0],
		"crossing" => [10, 6, false, 0],
		"stairs" => [5, 5, false, 0],
		"spiral" => [5, 5, false, 0],
		"junction" => [5, 4, false, 0],
		"chest" => [5, 4, false, 0],
		"library" => [10, 2, false, 5],
		"portal" => [20, 1, false, 6],
	];

	/** @var array<int, list<int[]>> seed => list of [chunkX, chunkZ] */
	private static array $positions = [];

	public function getName() : string{ return "stronghold"; }
	protected function getSpacing() : int{ return 1; }
	protected function getSeparation() : int{ return 0; }
	protected function getSalt() : int{ return 0x53747267; }
	public function getMaxRadiusChunks() : int{ return 7; }
	public function isSurface() : bool{ return false; }

	/** @return list<int[]> */
	public static function positions(int $seed) : array{
		if(isset(self::$positions[$seed])){
			return self::$positions[$seed];
		}
		$r = new Random($seed ^ 0x5374726F);
		$list = [];
		$angle = $r->nextFloat() * M_PI * 2;
		foreach(self::RINGS as $ring => $count){
			$baseDistance = 88 + $ring * 192; //chunks: ring 0 at ~1408-2688 blocks
			for($i = 0; $i < $count; ++$i){
				$distance = $baseDistance + $r->nextBoundedInt(80);
				$list[] = [(int) (cos($angle) * $distance), (int) (sin($angle) * $distance)];
				$angle += M_PI * 2 / $count;
			}
			$angle += $r->nextFloat() * M_PI * 2 / $count;
		}
		return self::$positions[$seed] = $list;
	}

	public function startChunksNear(int $seed, int $chunkX, int $chunkZ) : array{
		$result = [];
		$radius = $this->getMaxRadiusChunks();
		foreach(self::positions($seed) as [$cx, $cz]){
			if(abs($cx - $chunkX) <= $radius && abs($cz - $chunkZ) <= $radius){
				$result[] = [$cx, $cz];
			}
		}
		return $result;
	}

	/** Not every layout finds a place for the portal room; as in the game, it is drawn again until one does. */
	protected function createStart(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : ?StructureStart{
		$best = null;
		for($try = 0; $try < 200; ++$try){
			$start = $this->layout($ctx, $chunkX, $chunkZ, $random);
			if($best === null || isset($start->markers["portal"])){
				$best = $start;
			}
			if(isset($start->markers["portal"])){
				break;
			}
		}
		return $best;
	}

	private function layout(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : StructureStart{
		$start = new StructureStart($this->getName(), $chunkX, $chunkZ, false);
		$x = ($chunkX << 4) + 2;
		$z = ($chunkZ << 4) + 2;
		$floor = max(-20, min($ctx->heightAt($x, $z) - 25, -15 + $random->nextBoundedInt(60)));
		$rotation = $random->nextBoundedInt(4);
		$queue = [];
		$counts = [];
		$this->place($start, "spiral", $x, $floor, $z, $rotation, 0, $random, $queue);
		while(count($queue) > 0 && count($start->pieces) < self::MAX_PIECES){
			$i = $random->nextBoundedInt(count($queue));
			[$ex, $ey, $ez, $turn, , $depth, $previous] = $queue[$i];
			array_splice($queue, $i, 1);
			if($depth > self::MAX_DEPTH || abs($ex - $x) > self::REACH || abs($ez - $z) > self::REACH){
				continue;
			}
			for($try = 0; $try < 5; ++$try){
				//the first room behind the stairs is always the large junction
				$type = $depth === 1 && $try === 0 ? "junction" : self::pick(self::ROOMS, $counts, $previous, $depth, $random);
				if($type === null){
					break;
				}
				if($type === "library" && $random->nextBoundedInt(3) === 0){
					$type = "low_library";
				}
				$placed = $this->place($start, $type, $ex, $ey, $ez, $turn, $depth, $random, $queue);
				if($placed === null && $type === "library"){
					$type = "low_library";
					$placed = $this->place($start, $type, $ex, $ey, $ez, $turn, $depth, $random, $queue);
				}
				if($placed !== null){
					$counted = $type === "low_library" ? "library" : $type;
					$counts[$counted] = ($counts[$counted] ?? 0) + 1;
					if($type === "portal"){
						$start->markers["portal"] = $placed->pos(5, 3, 10);
					}
					break;
				}
			}
		}
		return $start;
	}

	protected function room(string $type) : array{
		return self::SIZES[$type];
	}

	protected function exits(string $type, Random $random) : array{
		$exits = self::EXITS[$type] ?? [];
		//side doors of corridors and junctions are there or not
		foreach(self::SIDE_DOORS[$type] ?? [] as [$door, $of]){
			if($random->nextBoundedInt($of) !== 0){
				$exits[] = $door;
			}
		}
		return $exits;
	}

	/**
	 * Stone bricks as the game mixes them: 20% cracked, 30% mossy, 5% with a silverfish. The choice hangs on the
	 * position, so every chunk of a room agrees.
	 */
	private static function bricks(Transform $t, int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : void{
		[$ax, $ay, $az] = $t->pos($x1, $y1, $z1);
		[$bx, $by, $bz] = $t->pos($x2, $y2, $z2);
		$t->canvas()->fillWith(min($ax, $bx), min($ay, $by), min($az, $bz), max($ax, $bx), max($ay, $by), max($az, $bz), static function(int $x, int $y, int $z) : Block{
			$roll = (crc32($x . ":" . $y . ":" . $z) >> 4) % 100;
			return match(true){
				$roll < 20 => VanillaBlocks::CRACKED_STONE_BRICKS(),
				$roll < 50 => VanillaBlocks::MOSSY_STONE_BRICKS(),
				$roll < 55 => VanillaBlocks::INFESTED_STONE_BRICK(),
				default => VanillaBlocks::STONE_BRICKS()
			};
		});
	}

	/** Walls, floor and ceiling of a room, empty inside. */
	private static function shell(Transform $t, int $width, int $height, int $length) : void{
		self::bricks($t, 0, 0, 0, $width - 1, 0, $length - 1);
		self::bricks($t, 0, $height - 1, 0, $width - 1, $height - 1, $length - 1);
		self::bricks($t, 0, 1, 0, 0, $height - 2, $length - 1);
		self::bricks($t, $width - 1, 1, 0, $width - 1, $height - 2, $length - 1);
		self::bricks($t, 1, 1, 0, $width - 2, $height - 2, 0);
		self::bricks($t, 1, 1, $length - 1, $width - 2, $height - 2, $length - 1);
		$t->fill(1, 1, 1, $width - 2, $height - 2, $length - 2, VanillaBlocks::AIR());
	}

	/** One of the four kinds of entrances, 3 wide and 3 high. */
	private static function entrance(Transform $t, string $kind, int $x, int $y) : void{
		$t->fill($x - 1, $y, 0, $x + 1, $y + 2, 0, VanillaBlocks::AIR());
		if($kind === "bars"){
			$t->fill($x - 1, $y, 0, $x - 1, $y + 2, 0, VanillaBlocks::IRON_BARS());
			$t->fill($x + 1, $y, 0, $x + 1, $y + 2, 0, VanillaBlocks::IRON_BARS());
			$t->set($x, $y + 2, 0, VanillaBlocks::IRON_BARS());
		}elseif($kind !== "open"){
			$t->fill($x - 1, $y, 0, $x - 1, $y + 2, 0, VanillaBlocks::STONE_BRICKS());
			$t->fill($x + 1, $y, 0, $x + 1, $y + 2, 0, VanillaBlocks::STONE_BRICKS());
			$t->set($x, $y + 2, 0, VanillaBlocks::STONE_BRICKS());
			foreach(["lower", "upper"] as $i => $half){
				$t->put($x, $y + $i, 0, $kind, ["facing" => "north", "half" => $half, "hinge" => "left", "open" => "false", "powered" => "false"]);
			}
			if($kind === "iron_door"){
				$t->put($x + 1, $y + 1, 1, "stone_button", ["face" => "wall", "facing" => "south", "powered" => "false"]);
				$t->put($x + 1, $y + 1, -1, "stone_button", ["face" => "wall", "facing" => "north", "powered" => "false"]);
			}
		}
	}

	protected function draw(string $type, Transform $t, Random $r, array $exits) : void{
		[$width, $height, $length, $doorX, $floorY] = self::SIZES[$type];
		$air = VanillaBlocks::AIR();
		self::shell($t, $width, $height, $length);
		$kind = match($r->nextBoundedInt(5)){
			2 => "oak_door",
			3 => "bars",
			4 => "iron_door",
			default => "open"
		};
		if($type === "portal"){
			$kind = "bars";
		}elseif($type === "spiral" || $type === "junction"){
			$kind = "open";
		}elseif($kind === "iron_door"){
			//the button outside would be lost at the border of two chunks
			[$ax, , $az] = $t->pos($doorX, 0, 0);
			[$bx, , $bz] = $t->pos($doorX, 0, -1);
			if($ax >> 4 !== $bx >> 4 || $az >> 4 !== $bz >> 4){
				$kind = "oak_door";
			}
		}
		self::entrance($t, $kind, $doorX, $floorY + 1);
		foreach($exits as [$x, $z, $rise, $turn]){
			$y = $floorY + $rise + 1;
			$t->fill($turn === 0 ? $x - 1 : $x, $y, $turn === 0 ? $z : $z - 1, $turn === 0 ? $x + 1 : $x, $y + 2, $turn === 0 ? $z : $z + 1, $air);
		}
		$bricks = VanillaBlocks::STONE_BRICKS();
		$slab = VanillaBlocks::SMOOTH_STONE_SLAB();
		$bars = VanillaBlocks::IRON_BARS();
		$torch = static function(int $x, int $y, int $z, string $facing) use ($t) : void{
			$t->put($x, $y, $z, "wall_torch", ["facing" => $facing]);
		};
		switch($type){
			case "spiral":
				foreach([[2, 6, 1], [1, 5, 1], [1, 5, 2], [1, 4, 3], [2, 4, 3], [3, 3, 3], [3, 3, 2], [3, 2, 1], [2, 2, 1], [1, 1, 1], [1, 1, 2]] as [$x, $y, $z]){
					$t->set($x, $y, $z, $bricks);
				}
				foreach([[1, 6, 1], [1, 5, 3], [3, 4, 3], [3, 3, 1], [1, 2, 1], [1, 1, 3]] as [$x, $y, $z]){
					$t->set($x, $y, $z, $slab);
				}
				self::bricks($t, 2, 1, 2, 2, 9, 2);
				break;
			case "corridor":
				foreach([[1, 1, "east"], [3, 1, "west"], [1, 5, "east"], [3, 5, "west"]] as [$x, $z, $facing]){
					if($r->nextBoundedInt(10) === 0){
						$torch($x, 2, $z, $facing);
					}
				}
				break;
			case "chest":
				$t->fill(3, 1, 2, 3, 1, 4, $bricks);
				foreach([[3, 1, 1], [3, 1, 5], [3, 2, 2], [3, 2, 4], [2, 1, 2], [2, 1, 3], [2, 1, 4]] as [$x, $y, $z]){
					$t->set($x, $y, $z, $slab);
				}
				$t->put(3, 2, 3, "chest", ["facing" => "west"], LootTables::chestNbt("stronghold_corridor", $r));
				break;
			case "stairs":
				for($i = 0; $i < 6; ++$i){
					$t->putAll(1, 6 - $i, 1 + $i, 3, 6 - $i, 1 + $i, "cobblestone_stairs", ["facing" => "north", "half" => "bottom"]);
					if($i < 5){
						$t->fill(1, 5 - $i, 1 + $i, 3, 5 - $i, 1 + $i, $bricks);
					}
				}
				break;
			case "crossing":
				$this->crossing($t, $r, $torch);
				break;
			case "prison":
				foreach([1, 3, 7, 9] as $z){
					self::bricks($t, 4, 1, $z, 4, 3, $z);
				}
				$t->fill(4, 1, 4, 4, 3, 6, $bars);
				$t->fill(5, 1, 5, 7, 3, 5, $bars);
				foreach([2, 8] as $z){
					$t->set(4, 3, $z, $bars);
					foreach(["lower", "upper"] as $i => $half){
						$t->put(4, 1 + $i, $z, "iron_door", ["facing" => "west", "half" => $half, "hinge" => "left", "open" => "false", "powered" => "false"]);
					}
				}
				break;
			case "junction":
				self::bricks($t, 1, 2, 1, 8, 2, 6);
				self::bricks($t, 4, 1, 5, 4, 4, 9);
				self::bricks($t, 8, 1, 5, 8, 4, 9);
				self::bricks($t, 1, 4, 7, 3, 4, 9);
				self::bricks($t, 1, 3, 5, 3, 3, 6);
				$t->fill(1, 3, 4, 3, 3, 4, $slab);
				$t->fill(1, 4, 6, 3, 4, 6, $slab);
				self::bricks($t, 5, 1, 7, 7, 1, 8);
				$t->fill(5, 1, 9, 7, 1, 9, $slab);
				$t->fill(5, 2, 7, 7, 2, 7, $slab);
				$t->fill(4, 5, 7, 4, 5, 9, $slab);
				$t->fill(8, 5, 7, 8, 5, 9, $slab);
				$t->fill(5, 5, 7, 7, 5, 9, VanillaBlocks::SMOOTH_STONE_SLAB()->setSlabType(SlabType::DOUBLE));
				$torch(6, 5, 6, "north");
				break;
			case "library":
			case "low_library":
				$this->library($t, $r, $type === "library", $torch);
				break;
			case "portal":
				$this->portal($t, $r);
				break;
		}
	}

	/** @param \Closure(int, int, int, string) : void $torch */
	private function crossing(Transform $t, Random $r, \Closure $torch) : void{
		$bricks = VanillaBlocks::STONE_BRICKS();
		$slab = VanillaBlocks::SMOOTH_STONE_SLAB();
		$cobble = VanillaBlocks::COBBLESTONE();
		$planks = VanillaBlocks::OAK_PLANKS();
		switch($r->nextBoundedInt(5)){
			case 0: //a pillar with torches
				$t->fill(5, 1, 5, 5, 3, 5, $bricks);
				$torch(4, 3, 5, "west");
				$torch(6, 3, 5, "east");
				$torch(5, 3, 4, "north");
				$torch(5, 3, 6, "south");
				$t->fill(4, 1, 4, 4, 1, 6, $slab);
				$t->fill(6, 1, 4, 6, 1, 6, $slab);
				$t->set(5, 1, 4, $slab);
				$t->set(5, 1, 6, $slab);
				break;
			case 1: //a fountain
				$t->fill(3, 1, 3, 3, 1, 7, $bricks);
				$t->fill(7, 1, 3, 7, 1, 7, $bricks);
				$t->fill(3, 1, 3, 7, 1, 3, $bricks);
				$t->fill(3, 1, 7, 7, 1, 7, $bricks);
				$t->fill(5, 1, 5, 5, 3, 5, $bricks);
				$t->set(5, 4, 5, VanillaBlocks::WATER());
				break;
			case 2: //a store with an upper floor
				$t->fill(1, 3, 1, 9, 3, 1, $cobble);
				$t->fill(1, 3, 9, 9, 3, 9, $cobble);
				$t->fill(1, 3, 1, 1, 3, 9, $cobble);
				$t->fill(9, 3, 1, 9, 3, 9, $cobble);
				foreach([1, 3] as $y){
					foreach([[5, 4], [5, 6], [4, 5], [6, 5]] as [$x, $z]){
						$t->set($x, $y, $z, $cobble);
					}
				}
				foreach([[4, 4], [6, 4], [4, 6], [6, 6]] as [$x, $z]){
					$t->fill($x, 1, $z, $x, 3, $z, $cobble);
				}
				$t->put(5, 3, 5, "torch");
				$t->fill(2, 3, 2, 3, 3, 8, $planks);
				$t->fill(7, 3, 2, 8, 3, 8, $planks);
				$t->fill(4, 3, 2, 6, 3, 3, $planks);
				$t->fill(4, 3, 7, 6, 3, 8, $planks);
				$t->putAll(9, 1, 3, 9, 3, 3, "ladder", ["facing" => "west"]);
				$t->put(3, 4, 8, "chest", ["facing" => "north"], LootTables::chestNbt("stronghold_crossing", $r));
				break;
		}
	}

	/** @param \Closure(int, int, int, string) : void $torch */
	private function library(Transform $t, Random $r, bool $tall, \Closure $torch) : void{
		$planks = VanillaBlocks::OAK_PLANKS();
		$shelf = VanillaBlocks::BOOKSHELF();
		$fence = VanillaBlocks::OAK_FENCE();
		//cobwebs hang everywhere, the furniture takes their place
		for($x = 2; $x <= 11; ++$x){
			for($y = 1; $y <= 4; ++$y){
				for($z = 1; $z <= 13; ++$z){
					if($r->nextBoundedInt(100) < 7){
						$t->set($x, $y, $z, VanillaBlocks::COBWEB());
					}
				}
			}
		}
		for($z = 1; $z <= 13; ++$z){
			$post = ($z - 1) % 4 === 0;
			foreach([1, 12] as $x){
				$t->fill($x, 1, $z, $x, 4, $z, $post ? $planks : $shelf);
				if($tall){
					$t->fill($x, 6, $z, $x, 9, $z, $post ? $planks : $shelf);
				}
			}
			if($post){
				$torch(2, 3, $z, "east");
				$torch(11, 3, $z, "west");
			}
		}
		for($z = 3; $z < 12; $z += 2){
			foreach([3, 6, 9] as $x){
				$t->fill($x, 1, $z, $x + 1, 3, $z, $shelf);
			}
		}
		if($tall){
			$t->fill(1, 5, 1, 3, 5, 13, $planks);
			$t->fill(10, 5, 1, 12, 5, 13, $planks);
			$t->fill(4, 5, 1, 9, 5, 2, $planks);
			$t->fill(4, 5, 12, 9, 5, 13, $planks);
			foreach([[9, 11], [8, 11], [9, 10]] as [$x, $z]){
				$t->set($x, 5, $z, $planks);
			}
			$t->fill(3, 6, 2, 3, 6, 12, $fence);
			$t->fill(10, 6, 2, 10, 6, 9, $fence);
			$t->fill(4, 6, 2, 9, 6, 2, $fence);
			$t->fill(4, 6, 12, 7, 6, 12, $fence);
			foreach([[8, 12], [9, 11], [10, 10], [8, 11], [9, 10]] as [$x, $z]){
				$t->set($x, 6, $z, $fence); //the balustrade goes round the way to the ladder
			}
			$t->putAll(10, 1, 13, 10, 7, 13, "ladder", ["facing" => "north"]);
			//the chandelier
			$t->fill(6, 7, 7, 7, 9, 7, $fence);
			foreach([[5, 7], [8, 7], [6, 6], [6, 8], [7, 6], [7, 8]] as [$x, $z]){
				$t->set($x, 7, $z, $fence);
				$t->put($x, 8, $z, "torch");
			}
			$t->put(12, 8, 1, "chest", ["facing" => "west"], LootTables::chestNbt("stronghold_library", $r));
			$t->set(12, 9, 1, VanillaBlocks::AIR());
		}
		$t->put(3, 3, 5, "chest", ["facing" => "west"], LootTables::chestNbt("stronghold_library", $r));
		$t->set(3, 4, 5, VanillaBlocks::AIR());
	}

	private function portal(Transform $t, Random $r) : void{
		$lava = VanillaBlocks::LAVA();
		$bars = VanillaBlocks::IRON_BARS();
		//a ledge below the ceiling
		self::bricks($t, 1, 6, 1, 1, 6, 14);
		self::bricks($t, 9, 6, 1, 9, 6, 14);
		self::bricks($t, 2, 6, 1, 8, 6, 2);
		self::bricks($t, 2, 6, 14, 8, 6, 14);
		//two basins of lava beside the entrance
		self::bricks($t, 1, 1, 1, 2, 1, 4);
		self::bricks($t, 8, 1, 1, 9, 1, 4);
		$t->fill(1, 1, 1, 1, 1, 3, $lava);
		$t->fill(9, 1, 1, 9, 1, 3, $lava);
		//the lava below the portal
		self::bricks($t, 3, 1, 8, 7, 1, 12);
		$t->fill(4, 1, 9, 6, 1, 11, $lava);
		for($z = 3; $z < 14; $z += 2){
			$t->fill(0, 3, $z, 0, 4, $z, $bars);
			$t->fill(10, 3, $z, 10, 4, $z, $bars);
		}
		for($x = 2; $x < 9; $x += 2){
			$t->fill($x, 3, 15, $x, 4, 15, $bars);
		}
		//stairs with the silverfish
		self::bricks($t, 4, 1, 5, 6, 1, 7);
		self::bricks($t, 4, 2, 6, 6, 2, 7);
		self::bricks($t, 4, 3, 7, 6, 3, 7);
		for($i = 0; $i < 3; ++$i){
			$t->putAll(4, 1 + $i, 4 + $i, 6, 1 + $i, 4 + $i, "stone_brick_stairs", ["facing" => "south", "half" => "bottom"]);
		}
		$t->set(5, 3, 6, VanillaBlocks::MONSTER_SPAWNER(), LootTables::spawnerNbt("minecraft:silverfish"));
		//twelve frames that look at the middle, one in ten with an eye
		foreach([[4, 8, Facing::SOUTH], [5, 8, Facing::SOUTH], [6, 8, Facing::SOUTH], [4, 12, Facing::NORTH], [5, 12, Facing::NORTH], [6, 12, Facing::NORTH],
			[3, 9, Facing::EAST], [3, 10, Facing::EAST], [3, 11, Facing::EAST], [7, 9, Facing::WEST], [7, 10, Facing::WEST], [7, 11, Facing::WEST]] as [$x, $z, $facing]){
			$t->set($x, 3, $z, VanillaBlocks::END_PORTAL_FRAME()->setFacing($t->facing($facing))->setEye($r->nextBoundedInt(10) === 0));
		}
	}
}
