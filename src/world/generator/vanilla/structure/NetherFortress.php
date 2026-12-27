<?php

/*
 * BetterPMMP - nether fortress.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function abs;
use function array_splice;
use function count;
use function in_array;
use function max;
use function min;

/**
 * Nether fortress: brick bridges on pillars that lead into castles of narrow corridors. Sizes, frequencies and
 * limits of the pieces are those of the game; the bridges and the castles grow from open ends until every end is
 * used up or 112 blocks away.
 */
final class NetherFortress extends PiecewiseStructure{

	private const REACH = 104;
	private const MAX_DEPTH = 30;
	private const MAX_PIECES = 150;

	/** [width, height, length, entrance x, floor y] - the entrance is in the wall at z = 0 */
	private const SIZES = [
		"bridge" => [5, 10, 19, 2, 4],
		"bridge_crossing" => [19, 10, 19, 9, 4],
		"crossing" => [7, 9, 7, 3, 1],
		"stairs" => [7, 13, 7, 3, 1],
		"throne" => [7, 9, 9, 3, 1],
		"entrance" => [13, 14, 13, 6, 4],
		"corridor" => [5, 7, 5, 2, 1],
		"corridor_crossing" => [5, 7, 5, 2, 1],
		"corridor_right" => [5, 7, 5, 2, 1],
		"corridor_left" => [5, 7, 5, 2, 1],
		"corridor_stairs" => [5, 14, 10, 2, 8],
		"balcony" => [9, 7, 9, 4, 1],
		"wart" => [13, 14, 13, 6, 4],
		"end" => [5, 10, 8, 2, 4],
	];

	/** Open ends: [x, z of the wall, floor height difference, turn (-1 towards x = 0, 1 away from it), in the castle] */
	private const EXITS = [
		"bridge" => [[2, 18, 0, 0, false]],
		"bridge_crossing" => [[9, 18, 0, 0, false], [0, 9, 0, -1, false], [18, 9, 0, 1, false]],
		"crossing" => [[3, 6, 0, 0, false], [0, 3, 0, -1, false], [6, 3, 0, 1, false]],
		"stairs" => [[6, 3, 6, 1, false]],
		"throne" => [],
		"entrance" => [[6, 12, 0, 0, true]],
		"corridor" => [[2, 4, 0, 0, true]],
		"corridor_crossing" => [[2, 4, 0, 0, true], [0, 2, 0, -1, true], [4, 2, 0, 1, true]],
		"corridor_right" => [[4, 2, 0, 1, true]],
		"corridor_left" => [[0, 2, 0, -1, true]],
		"corridor_stairs" => [[2, 9, -7, 0, true]],
		"balcony" => [[0, 2, 0, -1, true], [8, 2, 0, 1, true]],
		"wart" => [[6, 12, 0, 0, true], [6, 12, 7, 0, true]],
		"end" => [],
	];

	/** type => [weight, how many at most (0 = any number), may follow itself, from which depth on] */
	private const BRIDGES = [
		"bridge" => [30, 0, true, 0],
		"bridge_crossing" => [10, 4, false, 0],
		"crossing" => [10, 4, false, 0],
		"stairs" => [10, 3, false, 0],
		"throne" => [5, 2, false, 0],
		"entrance" => [5, 1, false, 0],
	];
	private const CASTLE = [
		"corridor" => [25, 0, true, 0],
		"corridor_crossing" => [15, 5, false, 0],
		"corridor_right" => [5, 10, false, 0],
		"corridor_left" => [5, 10, false, 0],
		"corridor_stairs" => [10, 3, true, 0],
		"balcony" => [7, 2, false, 0],
		"wart" => [5, 2, false, 0],
	];

	public function getName() : string{ return "fortress"; }
	protected function getSpacing() : int{ return 27; }
	protected function getSeparation() : int{ return 4; }
	protected function getSalt() : int{ return 30084232; }
	public function getMaxRadiusChunks() : int{ return 8; }
	public function isSurface() : bool{ return false; }

	/** Fortresses and bastions share the same grid: 2 in 5 are fortresses. */
	public static function isFortress(int $seed, int $chunkX, int $chunkZ) : bool{
		$r = new Random(($seed ^ ($chunkX * 0x4F1BBCDD) ^ ($chunkZ * 0x2545F491) ^ 0x4E657468) & 0x7fffffffffff);
		return $r->nextBoundedInt(5) < 2;
	}

	protected function createStart(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : ?StructureStart{
		if(!$this->forced && !self::isFortress($ctx->seed, $chunkX, $chunkZ)){
			return null;
		}
		//a fortress without blazes or nether wart is no use to anybody: take the best of a few layouts
		$best = null;
		$bestScore = -1;
		for($try = 0; $try < 6 && $bestScore < 3; ++$try){
			[$start, $counts] = $this->layout($chunkX, $chunkZ, $random);
			$score = min(1, $counts["throne"] ?? 0) + min(1, $counts["wart"] ?? 0) + (count($start->pieces) >= 40 ? 1 : 0);
			if($score > $bestScore){
				$best = $start;
				$bestScore = $score;
			}
		}
		return $best;
	}

	/** @return array{StructureStart, array<string, int>} */
	private function layout(int $chunkX, int $chunkZ, Random $random) : array{
		$start = new StructureStart($this->getName(), $chunkX, $chunkZ, false);
		$centerX = ($chunkX << 4) + 2;
		$centerZ = ($chunkZ << 4) + 2;
		$counts = [];
		$queue = [];
		$this->place($start, "bridge_crossing", $centerX, 56 + $random->nextBoundedInt(15), $centerZ, $random->nextBoundedInt(4), 0, $random, $queue);
		while(count($queue) > 0 && count($start->pieces) < self::MAX_PIECES){
			$i = $random->nextBoundedInt(count($queue));
			[$x, $floor, $z, $rotation, $castle, $depth, $previous] = $queue[$i];
			array_splice($queue, $i, 1);
			$placed = false;
			if($depth <= self::MAX_DEPTH && abs($x - $centerX) <= self::REACH - 12 && abs($z - $centerZ) <= self::REACH - 12){
				for($try = 0; $try < 5 && !$placed; ++$try){
					$type = self::pick($castle ? self::CASTLE : self::BRIDGES, $counts, $previous, $depth, $random);
					if($type === null){
						break;
					}
					if($this->place($start, $type, $x, $floor, $z, $rotation, $depth, $random, $queue) !== null){
						$counts[$type] = ($counts[$type] ?? 0) + 1;
						$placed = true;
					}
				}
			}
			if(!$placed && !$castle){
				$this->place($start, "end", $x, $floor, $z, $rotation, $depth, $random, $queue);
			}
		}
		return [$start, $counts];
	}

	protected function room(string $type) : array{
		return self::SIZES[$type];
	}

	protected function exits(string $type, Random $random) : array{
		return self::EXITS[$type];
	}

	/** Pillars of a rectangle down to the ground. */
	private static function pillars(Transform $t, int $x1, int $z1, int $x2, int $z2) : void{
		$bricks = VanillaBlocks::NETHER_BRICKS();
		for($x = $x1; $x <= $x2; ++$x){
			for($z = $z1; $z <= $z2; ++$z){
				$t->foundation($x, 0, $z, $bricks, 60);
			}
		}
	}

	/** Half an arch of a bridge from its pillar at z towards the middle ($way = 1 or -1), 5 wide. */
	private static function arch(Transform $t, int $x, int $z, int $way) : void{
		$bricks = VanillaBlocks::NETHER_BRICKS();
		$t->fill($x, 0, $z, $x + 4, 2, $z + $way * 2, $bricks);
		$t->fill($x, 1, $z + $way * 3, $x + 4, 2, $z + $way * 3, $bricks);
		$t->fill($x, 2, $z + $way * 4, $x + 4, 2, $z + $way * 5, $bricks);
		for($i = 0; $i <= 4; ++$i){
			for($d = 0; $d <= 2; ++$d){
				$t->foundation($x + $i, 0, $z + $way * $d, $bricks, 60);
			}
		}
		$fence = VanillaBlocks::NETHER_BRICK_FENCE();
		foreach([$x, $x + 4] as $side){
			$t->set($side, 1, $z + $way, $fence);
			$t->set($side, 2, $z + $way, $fence);
			$t->set($side, 3, $z + $way * 4, $fence);
		}
	}

	/** Shell of the two castle halls: thick walls, windows high up, a crenellated roof. */
	private static function hall(Transform $t) : void{
		$bricks = VanillaBlocks::NETHER_BRICKS();
		$fence = VanillaBlocks::NETHER_BRICK_FENCE();
		$air = VanillaBlocks::AIR();
		$t->fill(0, 3, 0, 12, 4, 12, $bricks);
		$t->fill(0, 5, 0, 12, 12, 12, $bricks);
		$t->fill(2, 5, 2, 10, 10, 10, $air);
		foreach([[0, 1], [11, 12]] as [$z1, $z2]){
			$t->fill(5, 5, $z1, 7, 7, $z2, $air);
		}
		$t->fill(5, 8, 0, 7, 8, 0, $fence);
		for($i = 1; $i <= 11; ++$i){
			if($i % 2 === 1){
				foreach([[$i, 0], [$i, 12], [0, $i], [12, $i]] as [$x, $z]){
					$t->fill($x, 10, $z, $x, 11, $z, $fence);
					$t->set($x, 13, $z, $bricks);
				}
			}else{
				foreach([[$i, 0], [$i, 12], [0, $i], [12, $i]] as [$x, $z]){
					$t->set($x, 13, $z, $fence);
				}
			}
		}
		foreach([[0, 0], [0, 12], [12, 0], [12, 12]] as [$x, $z]){
			$t->set($x, 13, $z, $bricks);
		}
		//cross-shaped base on pillars
		$t->fill(4, 2, 0, 8, 2, 12, $bricks);
		$t->fill(0, 2, 4, 12, 2, 8, $bricks);
		foreach([[4, 0, 8, 2], [4, 10, 8, 12], [0, 4, 2, 8], [10, 4, 12, 8]] as [$x1, $z1, $x2, $z2]){
			$t->fill($x1, 0, $z1, $x2, 1, $z2, $bricks);
			self::pillars($t, $x1, $z1, $x2, $z2);
		}
	}

	private static function stairs(Transform $t, int $facing) : Block{
		return VanillaBlocks::NETHER_BRICK_STAIRS()->setFacing($t->facing($facing));
	}

	protected function draw(string $type, Transform $t, Random $r, array $exits) : void{
		$bricks = VanillaBlocks::NETHER_BRICKS();
		$fence = VanillaBlocks::NETHER_BRICK_FENCE();
		$air = VanillaBlocks::AIR();
		switch($type){
			case "bridge":
				$t->fill(0, 5, 0, 4, 9, 18, $air);
				$t->fill(0, 3, 0, 4, 4, 18, $bricks);
				$t->fill(0, 5, 0, 0, 5, 18, $bricks);
				$t->fill(4, 5, 0, 4, 5, 18, $bricks);
				self::arch($t, 0, 0, 1);
				self::arch($t, 0, 18, -1);
				break;
			case "bridge_crossing":
				$t->fill(7, 5, 0, 11, 9, 18, $air);
				$t->fill(0, 5, 7, 18, 9, 11, $air);
				$t->fill(7, 3, 0, 11, 4, 18, $bricks);
				$t->fill(0, 3, 7, 18, 4, 11, $bricks);
				foreach([[7, 0, 7, 7], [11, 0, 11, 7], [7, 11, 7, 18], [11, 11, 11, 18], [0, 7, 7, 7], [0, 11, 7, 11], [11, 7, 18, 7], [11, 11, 18, 11]] as [$x1, $z1, $x2, $z2]){
					$t->fill($x1, 5, $z1, $x2, 5, $z2, $bricks);
				}
				self::arch($t, 7, 0, 1);
				self::arch($t, 7, 18, -1);
				//the same arches crosswise
				foreach([[0, 1], [18, -1]] as [$x, $way]){
					$t->fill($x, 0, 7, $x + $way * 2, 2, 11, $bricks);
					$t->fill($x + $way * 3, 1, 7, $x + $way * 3, 2, 11, $bricks);
					$t->fill($x + $way * 4, 2, 7, $x + $way * 5, 2, 11, $bricks);
					self::pillars($t, min($x, $x + $way * 2), 7, max($x, $x + $way * 2), 11);
				}
				break;
			case "crossing":
				$t->fill(0, 0, 0, 6, 1, 6, $bricks);
				$t->fill(0, 2, 0, 6, 8, 6, $air);
				foreach([0, 5] as $x){
					foreach([0, 5] as $z){
						$t->fill($x, 2, $z, $x + 1, 6, $z + 1, $bricks);
						$t->set($x === 0 ? 1 : 5, 2, $z === 0 ? 1 : 5, $air);
						$t->fill($x === 0 ? 1 : 5, 3, $z === 0 ? 1 : 5, $x === 0 ? 1 : 5, 6, $z === 0 ? 1 : 5, $air);
					}
				}
				foreach([0, 6] as $edge){
					$t->fill(2, 6, $edge, 4, 6, $edge, $bricks);
					$t->fill(2, 5, $edge, 4, 5, $edge, $fence);
					$t->fill($edge, 6, 2, $edge, 6, 4, $bricks);
					$t->fill($edge, 5, 2, $edge, 5, 4, $fence);
				}
				self::pillars($t, 0, 0, 6, 6);
				break;
			case "stairs":
				$t->fill(0, 0, 0, 6, 1, 6, $bricks);
				$t->box(0, 1, 0, 6, 12, 6, $bricks, $air);
				$t->fill(2, 2, 0, 4, 4, 0, $air);
				$t->fill(2, 5, 0, 4, 5, 0, $fence);
				//up along the walls: forward on the left, along the back wall, to the door on the right
				for($i = 0; $i < 3; ++$i){
					$t->fill(1, 2, 2 + $i, 1, 1 + $i, 2 + $i, $bricks);
					$t->set(1, 2 + $i, 2 + $i, self::stairs($t, Facing::SOUTH));
				}
				$t->fill(1, 2, 5, 1, 4, 5, $bricks);
				for($i = 0; $i < 3; ++$i){
					$t->fill(2 + $i, 2, 5, 2 + $i, 4 + $i, 5, $bricks);
					$t->set(2 + $i, 5 + $i, 5, self::stairs($t, Facing::EAST));
				}
				$t->fill(5, 2, 2, 5, 7, 5, $bricks);
				$t->fill(4, 8, 2, 4, 8, 4, $fence);
				$t->fill(4, 7, 2, 4, 7, 4, $bricks);
				$t->set(5, 8, 1, $fence);
				$t->set(5, 7, 1, $bricks);
				$t->fill(6, 8, 2, 6, 10, 4, $air);
				foreach([2, 4] as $z){
					$t->fill(0, 4, $z, 0, 5, $z, $fence);
					$t->fill(0, 8, $z, 0, 9, $z, $fence);
				}
				self::pillars($t, 0, 0, 6, 6);
				break;
			case "throne":
				$t->fill(0, 2, 0, 6, 8, 8, $air);
				$t->fill(1, 0, 0, 5, 1, 7, $bricks);
				//three wide steps up to the spawner
				for($i = 0; $i < 3; ++$i){
					$t->fill(1, 2 + $i, 1 + $i, 5, 2 + $i, 7, $bricks);
					$t->fill(2, 2 + $i, 1 + $i, 4, 2 + $i, 1 + $i, self::stairs($t, Facing::SOUTH));
				}
				foreach([1, 5] as $x){
					$t->fill($x, 2, 0, $x, 4, 2, $bricks);
					$t->set($x, 5, 2, $bricks);
				}
				$t->fill(0, 5, 3, 0, 5, 8, $bricks);
				$t->fill(6, 5, 3, 6, 5, 8, $bricks);
				$t->fill(1, 5, 8, 5, 5, 8, $bricks);
				foreach([0, 6] as $x){
					$t->fill($x, 6, 3, $x, 6, 8, $fence);
					$t->fill($x, 7, 6, $x, 7, 8, $fence);
				}
				$t->fill(1, 6, 8, 5, 7, 8, $fence);
				$t->fill(2, 8, 8, 4, 8, 8, $fence);
				$t->fill(1, 3, 8, 5, 4, 8, $bricks);
				$t->set(3, 5, 5, VanillaBlocks::MONSTER_SPAWNER(), LootTables::spawnerNbt("minecraft:blaze"));
				self::pillars($t, 1, 0, 5, 7);
				break;
			case "entrance":
				self::hall($t);
				//the lava well in the middle
				$t->fill(5, 5, 5, 7, 5, 7, $bricks);
				$t->fill(6, 1, 6, 6, 4, 6, $air);
				$t->set(6, 0, 6, $bricks);
				$t->set(6, 5, 6, VanillaBlocks::LAVA());
				break;
			case "wart":
				self::hall($t);
				$t->fill(5, 12, 11, 7, 14, 12, $air);
				//wide stairs to the upper door; the lower one is reached through the middle of them
				for($i = 0; $i < 7; ++$i){
					$t->fill(5, 5, 4 + $i, 7, 5 + $i, 4 + $i, $bricks);
					$t->fill(5, 5 + $i, 4 + $i, 7, 5 + $i, 4 + $i, self::stairs($t, Facing::SOUTH));
				}
				$t->fill(5, 11, 11, 7, 11, 12, $bricks);
				$t->fill(5, 12, 10, 7, 13, 10, $air);
				$t->fill(5, 9, 6, 7, 13, 9, $air);
				for($i = 0; $i < 7; ++$i){
					$t->fill(5, 5 + $i, 4 + $i, 7, 5 + $i, 4 + $i, self::stairs($t, Facing::SOUTH));
				}
				$t->fill(6, 5, 8, 6, 7, 10, $air);
				$t->fill(5, 5, 11, 7, 7, 12, $air);
				$t->fill(2, 5, 9, 10, 7, 10, $air);
				$t->fill(4, 12, 8, 4, 12, 10, $fence);
				$t->fill(8, 12, 8, 8, 12, 10, $fence);
				//nether wart on both sides
				foreach([3, 9] as $x){
					$t->fill(min($x, $x === 3 ? 2 : 10), 4, 3, max($x, $x === 3 ? 2 : 10), 4, 8, VanillaBlocks::SOUL_SAND());
					for($z = 3; $z <= 8; ++$z){
						$t->set($x, 5, $z, VanillaBlocks::NETHER_WART()->setAge($r->nextBoundedInt(4)));
						$t->set($x === 3 ? 2 : 10, 5, $z, VanillaBlocks::NETHER_WART()->setAge($r->nextBoundedInt(4)));
					}
				}
				break;
			case "corridor":
			case "corridor_crossing":
			case "corridor_right":
			case "corridor_left":
				$t->fill(0, 0, 0, 4, 1, 4, $bricks);
				$t->fill(0, 2, 0, 4, 5, 4, $air);
				$t->fill(0, 6, 0, 4, 6, 4, $bricks);
				$open = match($type){
					"corridor" => ["front", "back"],
					"corridor_crossing" => ["front", "back", "left", "right"],
					"corridor_right" => ["front", "right"],
					default => ["front", "left"],
				};
				foreach([[0, 0], [0, 4], [4, 0], [4, 4]] as [$x, $z]){
					$t->fill($x, 2, $z, $x, 5, $z, $bricks);
				}
				foreach(["left" => 0, "right" => 4] as $side => $x){
					if(!in_array($side, $open, true)){
						$t->fill($x, 2, 0, $x, 5, 4, $bricks);
						foreach([1, 3] as $z){
							$t->fill($x, 3, $z, $x, 4, $z, $fence);
						}
					}
				}
				if(!in_array("back", $open, true)){
					$t->fill(0, 2, 4, 4, 5, 4, $bricks);
					foreach([1, 3] as $x){
						$t->fill($x, 3, 4, $x, 4, 4, $fence);
					}
					if($r->nextBoundedInt(3) === 0){
						$t->set($type === "corridor_right" ? 1 : 3, 2, 3, VanillaBlocks::CHEST()->setFacing($t->facing(Facing::NORTH)), LootTables::chestNbt("nether_bridge", $r));
					}
				}
				self::pillars($t, 0, 0, 4, 4);
				break;
			case "corridor_stairs":
				for($z = 0; $z <= 9; ++$z){
					$level = max(1, 8 - $z);
					$top = min($level + 5, 13);
					$t->fill(0, 0, $z, 4, $level, $z, $bricks);
					$t->fill(1, $level + 1, $z, 3, $top - 1, $z, $air);
					$t->fill(0, $level + 1, $z, 0, $top, $z, $bricks);
					$t->fill(4, $level + 1, $z, 4, $top, $z, $bricks);
					$t->fill(1, $top, $z, 3, $top, $z, $bricks);
					if($z >= 1 && $z <= 7){
						$t->fill(1, $level + 1, $z, 3, $level + 1, $z, self::stairs($t, Facing::NORTH));
						if($z < 7){
							$t->fill(1, $top, $z, 3, $top + 1, $z, $bricks);
						}
					}
					if($z % 2 === 1){
						$t->fill(0, $level + 2, $z, 0, $level + 3, $z, $fence);
						$t->fill(4, $level + 2, $z, 4, $level + 3, $z, $fence);
					}
				}
				self::pillars($t, 0, 0, 4, 9);
				break;
			case "balcony":
				$t->fill(0, 0, 0, 8, 1, 8, $bricks);
				$t->fill(0, 2, 0, 8, 6, 8, $air);
				$t->fill(0, 6, 0, 8, 6, 5, $bricks);
				$t->fill(0, 2, 0, 2, 5, 0, $bricks);
				$t->fill(6, 2, 0, 8, 5, 0, $bricks);
				foreach([1, 7] as $x){
					$t->fill($x, 3, 0, $x, 4, 0, $fence);
				}
				//wall towards the balcony with an open doorway
				$t->fill(0, 2, 4, 8, 5, 4, $bricks);
				$t->fill(3, 2, 4, 5, 4, 4, $air);
				foreach([1, 7] as $x){
					$t->fill($x, 3, 4, $x, 4, 4, $fence);
				}
				$t->fill(0, 2, 5, 0, 2, 8, $fence);
				$t->fill(8, 2, 5, 8, 2, 8, $fence);
				$t->fill(0, 2, 8, 8, 2, 8, $fence);
				foreach([0, 8] as $x){
					$t->fill($x, 2, 0, $x, 5, 0, $bricks);
					$t->fill($x, 2, 4, $x, 5, 5, $bricks);
				}
				self::pillars($t, 0, 0, 8, 5);
				break;
			case "end":
				//a bridge nobody finished: every row breaks off somewhere else
				for($x = 0; $x <= 4; ++$x){
					foreach([3, 4] as $y){
						$t->fill($x, $y, 0, $x, $y, $r->nextBoundedInt(8), $bricks);
					}
					$t->fill($x, 2, 0, $x, 2, $r->nextBoundedInt(5), $bricks);
					for($y = 0; $y <= 1; ++$y){
						$t->fill($x, $y, 0, $x, $y, $r->nextBoundedInt(3), $bricks);
					}
				}
				$t->fill(0, 5, 0, 0, 5, $r->nextBoundedInt(8), $bricks);
				$t->fill(4, 5, 0, 4, 5, $r->nextBoundedInt(8), $bricks);
				break;
		}
	}
}
