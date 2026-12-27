<?php

/*
 * BetterPMMP - abandoned mineshafts.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\Liquid;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function abs;
use function count;
use function max;
use function min;
use function sqrt;

/**
 * Abandoned mineshaft: a room with a dirt floor and tunnels that branch out from it (70% corridors, 20% crossings,
 * 10% stairs, up to 8 parts deep and 80 blocks away). Corridors have wooden supports, a third of them rails, some
 * chest minecarts or a cave spider nest; over caves they stand on posts or hang from chains. Badlands use dark oak.
 * Vanilla gives every chunk a 0.4% chance to start one.
 */
final class Mineshaft extends Structure{

	private const CHANCE = 0.004;
	private const MAX_DEPTH = 8;
	private const MAX_EXTENT = 80;

	public function getName() : string{ return "mineshaft"; }
	protected function getSpacing() : int{ return 1; }
	protected function getSeparation() : int{ return 0; }
	protected function getSalt() : int{ return 0x4D696E65; }
	public function getMaxRadiusChunks() : int{ return 6; }
	public function isSurface() : bool{ return false; }

	public function startChunksNear(int $seed, int $chunkX, int $chunkZ) : array{
		$result = [];
		$radius = $this->getMaxRadiusChunks();
		for($cx = $chunkX - $radius; $cx <= $chunkX + $radius; ++$cx){
			for($cz = $chunkZ - $radius; $cz <= $chunkZ + $radius; ++$cz){
				$r = new Random(($seed ^ ($cx * 0x2E5BF271) ^ ($cz * 0x1B3A5C9D) ^ $this->getSalt()) & 0x7fffffffffff);
				if($r->nextFloat() < self::CHANCE){
					$result[] = [$cx, $cz];
				}
			}
		}
		return $result;
	}

	protected function createStart(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : ?StructureStart{
		$x = ($chunkX << 4) + 2;
		$z = ($chunkZ << 4) + 2;
		$surface = $ctx->heightAt($x, $z);
		$biome = $ctx->biomeAt($x, 64, $z);
		$mesa = $biome === B::MESA || $biome === B::MESA_BRYCE || $biome === B::MESA_PLATEAU_STONE;
		if(!$this->forced && ($biome === B::DEEP_OCEAN || $biome === B::DEEP_COLD_OCEAN || $biome === B::DEEP_FROZEN_OCEAN || $biome === B::DEEP_LUKEWARM_OCEAN)){
			return null;
		}
		$y = $mesa ? min($surface - 12, 40 + $random->nextBoundedInt(30)) : -40 + $random->nextBoundedInt(min(70, max(10, $surface - 50)));
		$start = new StructureStart($this->getName(), $chunkX, $chunkZ, false);

		//the room where the digging began: dirt floor and a vaulted ceiling
		$w = 7 + $random->nextBoundedInt(6);
		$d = 7 + $random->nextBoundedInt(6);
		$h = 5 + $random->nextBoundedInt(6);
		$start->add(new StructurePiece($x, $y - 1, $z, $x + $w, $y + $h, $z + $d, static function(StructureCanvas $c, Random $r) use ($x, $y, $z, $w, $h, $d) : void{
			$c->fill($x, $y - 1, $z, $x + $w, $y - 1, $z + $d, VanillaBlocks::DIRT());
			$c->fill($x, $y, $z, $x + $w, $y + 2, $z + $d, VanillaBlocks::AIR());
			for($i = 0; $i <= $w; ++$i){
				for($k = 0; $k <= $d; ++$k){
					$out = (($i - $w / 2) / ($w / 2 + 0.25)) ** 2 + (($k - $d / 2) / ($d / 2 + 0.25)) ** 2;
					if($out < 1){
						$c->fill($x + $i, $y + 3, $z + $k, $x + $i, $y + 3 + (int) (sqrt(1 - $out) * ($h - 3)), $z + $k, VanillaBlocks::AIR());
					}
				}
			}
		}));
		//tunnels leave from every side: [rotation, first column, step along the wall, length of the wall]
		foreach([[0, $x + 1, $z + $d + 1, 1, 0, $w], [2, $x + 1, $z - 1, 1, 0, $w], [1, $x - 1, $z + 1, 0, 1, $d], [3, $x + $w + 1, $z + 1, 0, 1, $d]] as [$rotation, $sx, $sz, $ax, $az, $wall]){
			for($at = $random->nextBoundedInt($wall); $at + 3 <= $wall; $at += 4 + $random->nextBoundedInt($wall)){
				$this->next($start, $sx + $ax * $at, $y + $random->nextBoundedInt(2), $sz + $az * $at, $rotation, 1, $random, $x, $z, $mesa);
			}
		}
		return $start;
	}

	/** The next part of a tunnel; its first floor-level air block (the middle one) is at the place. */
	private function next(StructureStart $start, int $x, int $y, int $z, int $rotation, int $depth, Random $random, int $originX, int $originZ, bool $mesa) : void{
		if($depth > self::MAX_DEPTH || abs($x - $originX) > self::MAX_EXTENT || abs($z - $originZ) > self::MAX_EXTENT || $y < -54){
			return;
		}
		$roll = $random->nextBoundedInt(100);
		if($roll >= 80){
			$this->crossing($start, $x, $y, $z, $rotation, $depth, $random, $originX, $originZ, $mesa);
		}elseif($roll >= 70){
			$this->stairs($start, $x, $y, $z, $rotation, $depth, $random, $originX, $originZ, $mesa);
		}else{
			$this->corridor($start, $x, $y, $z, $rotation, $depth, $random, $originX, $originZ, $mesa);
		}
	}

	/** @return array{Block, Block, Block} planks, fence, log */
	private static function wood(bool $mesa) : array{
		return $mesa
			? [VanillaBlocks::DARK_OAK_PLANKS(), VanillaBlocks::DARK_OAK_FENCE(), VanillaBlocks::DARK_OAK_LOG()]
			: [VanillaBlocks::OAK_PLANKS(), VanillaBlocks::OAK_FENCE(), VanillaBlocks::OAK_LOG()];
	}

	/** @param \Closure(Transform, Random) : void $draw */
	private function add(StructureStart $start, int $ox, int $y, int $oz, int $rotation, int $width, int $bottom, int $top, int $length, Random $random, \Closure $draw) : bool{
		[$minX, $minZ, $maxX, $maxZ] = Transform::bounds($ox, $oz, $rotation, $width, $length);
		$piece = new StructurePiece($minX, $y + $bottom, $minZ, $maxX, $y + $top, $maxZ, static function(StructureCanvas $c, Random $r) use ($draw, $ox, $y, $oz, $rotation) : void{
			$draw(new Transform($c, $ox, $y, $oz, $rotation), $r);
		}, $random->nextInt());
		if($start->collides($piece)){
			return false;
		}
		$start->add($piece);
		return true;
	}

	private function corridor(StructureStart $start, int $x, int $y, int $z, int $rotation, int $depth, Random $random, int $originX, int $originZ, bool $mesa) : void{
		$sections = 2 + $random->nextBoundedInt(3);
		$rails = $random->nextBoundedInt(3) === 0;
		$spiders = !$rails && $random->nextBoundedInt(23) === 0;
		$carts = [];
		for($i = 0; $i < $sections; ++$i){
			foreach([[2, 1], [0, 3]] as [$side, $dz]){
				if($random->nextBoundedInt(100) === 0){
					$carts[] = [$side, $i * 5 + $dz];
				}
			}
		}
		[$ox, $oz] = Transform::column($x, $z, $rotation, -1, 0);
		//a tunnel that does not fit is tried shorter
		for($placed = false; $sections > 0 && !$placed; $sections -= $placed ? 0 : 1){
			$n = $sections;
			$placed = $this->add($start, $ox, $y, $oz, $rotation, 3, 0, 2, $n * 5, $random, static function(Transform $t, Random $r) use ($n, $rails, $spiders, $carts, $mesa) : void{
				self::drawCorridor($t, $r, $n, $rails, $spiders, $carts, self::wood($mesa));
			});
		}
		if(!$placed){
			return;
		}
		$length = $sections * 5;
		foreach($carts as [$cx, $cz]){
			if($cz < $length){
				[$wx, $wz] = Transform::column($ox, $oz, $rotation, $cx, $cz);
				$start->markers["mob:chest_minecart:" . count($start->markers)] = [$wx, $y, $wz];
			}
		}
		$go = function(int $lx, int $lz, int $turn, int $depth, int $level) use ($start, $ox, $oz, $rotation, $random, $originX, $originZ, $mesa) : void{
			[$nx, $nz] = Transform::column($ox, $oz, $rotation, $lx, $lz);
			$this->next($start, $nx, $level, $nz, ($rotation - $turn) & 3, $depth, $random, $originX, $originZ, $mesa);
		};
		//on from the end: half of the time straight ahead, else round a corner; one block higher or lower now and then
		$level = $y - 1 + $random->nextBoundedInt(3);
		match($random->nextBoundedInt(4)){
			2 => $go(-1, $length - 2, -1, $depth + 1, $level),
			3 => $go(3, $length - 2, 1, $depth + 1, $level),
			default => $go(1, $length, 0, $depth + 1, $level)
		};
		//side tunnels
		for($at = 3; $at + 3 <= $length; $at += 5){
			$roll = $random->nextBoundedInt(5);
			if($roll === 0){
				$go(-1, $at + 1, -1, $depth + 1, $y);
			}elseif($roll === 1){
				$go(3, $at + 1, 1, $depth + 1, $y);
			}
		}
	}

	/**
	 * @param list<array{int, int}>       $carts
	 * @param array{Block, Block, Block} $wood
	 */
	private static function drawCorridor(Transform $t, Random $r, int $sections, bool $rails, bool $spiders, array $carts, array $wood) : void{
		[$planks, $fence, $log] = $wood;
		$length = $sections * 5;
		$web = VanillaBlocks::COBWEB();
		$t->fill(0, 0, 0, 2, 1, $length - 1, VanillaBlocks::AIR());
		//the ceiling was hewn roughly
		for($lz = 0; $lz < $length; ++$lz){
			for($lx = 0; $lx <= 2; ++$lx){
				if($r->nextBoundedInt(5) !== 0 || $lx === 1){
					$t->set($lx, 2, $lz, VanillaBlocks::AIR());
				}
				if($spiders){
					for($ly = 0; $ly <= 1; ++$ly){
						if($r->nextBoundedInt(5) < 3){
							$t->set($lx, $ly, $lz, $web);
						}
					}
				}
			}
		}
		$spawnerAt = 1 + $r->nextBoundedInt(3);
		for($i = 0; $i < $sections; ++$i){
			$at = 2 + $i * 5;
			$broken = $r->nextBoundedInt(4) === 0;
			$torches = [$r->nextBoundedInt(20) === 0, $r->nextBoundedInt(20) === 0];
			$held = true; //beams only where there is a ceiling to hold
			for($lx = 0; $lx <= 2; ++$lx){
				$held = $held && !$t->isAir($lx, 3, $at);
			}
			if($held){
				foreach([0, 2] as $lx){
					$t->fill($lx, 0, $at, $lx, 1, $at, $fence);
					$t->set($lx, 2, $at, $planks);
				}
				if($broken){
					$t->set(1, 2, $at, VanillaBlocks::AIR());
				}else{
					$t->set(1, 2, $at, $planks);
					foreach([[-1, "north"], [1, "south"]] as $n => [$dz, $facing]){
						if($torches[$n]){
							$t->put(1, 2, $at + $dz, "wall_torch", ["facing" => $facing]);
						}
					}
				}
			}
			foreach([[1, 10], [2, 20]] as [$far, $of]){
				foreach([0, 2] as $lx){
					foreach([-$far, $far] as $dz){
						if($r->nextBoundedInt($of) === 0){
							$t->set($lx, 2, $at + $dz, $web);
						}
					}
				}
			}
		}
		if($spiders){
			$t->set(1, 0, $spawnerAt, VanillaBlocks::MONSTER_SPAWNER(), LootTables::spawnerNbt("minecraft:cave_spider"));
		}
		//planks over caves, held by posts from below or chains from above
		for($lz = 0; $lz < $length; ++$lz){
			for($lx = 0; $lx <= 2; ++$lx){
				if(self::isOpen($t, $lx, -1, $lz)){
					$t->set($lx, -1, $lz, $planks);
				}
			}
		}
		foreach($sections > 1 ? [2, $length - 3] : [2] as $lz){
			foreach([0, 2] as $lx){
				self::hold($t, $lx, $lz, $fence, $log);
			}
		}
		for($lz = 0; $lz < $length; ++$lz){
			if($r->nextBoundedInt(10) < 7 && $rails && !self::isOpen($t, 1, -1, $lz)){
				$t->put(1, 0, $lz, "rail", ["shape" => "north_south"]);
			}
		}
		foreach($carts as [$lx, $lz]){
			if($lz < $length){
				$t->put($lx, 0, $lz, "rail", ["shape" => "north_south"]);
			}
		}
	}

	/** Air or a liquid. */
	private static function isOpen(Transform $t, int $lx, int $ly, int $lz) : bool{
		[$x, $y, $z] = $t->pos($lx, $ly, $lz);
		return $t->isAir($lx, $ly, $lz) || $t->canvas()->getBlock($x, $y, $z) instanceof Liquid;
	}

	private static function hold(Transform $t, int $lx, int $lz, Block $fence, Block $log) : void{
		if(!self::isOpen($t, $lx, -2, $lz)){
			return;
		}
		for($down = 2; $down <= 20; ++$down){
			if(!self::isOpen($t, $lx, -$down, $lz)){
				$t->fill($lx, 1 - $down, $lz, $lx, -2, $lz, $log);
				return;
			}
		}
		for($up = 3; $up <= 50; ++$up){
			if(!self::isOpen($t, $lx, $up, $lz)){
				if($up > 3){
					$t->set($lx, 3, $lz, $fence);
					$t->fill($lx, 4, $lz, $lx, $up - 1, $lz, VanillaBlocks::CHAIN());
				}
				return;
			}
		}
	}

	private function crossing(StructureStart $start, int $x, int $y, int $z, int $rotation, int $depth, Random $random, int $originX, int $originZ, bool $mesa) : void{
		$top = $random->nextBoundedInt(4) === 0 ? 6 : 2;
		[$ox, $oz] = Transform::column($x, $z, $rotation, -2, 0);
		$placed = $this->add($start, $ox, $y, $oz, $rotation, 5, 0, $top, 5, $random, static function(Transform $t, Random $r) use ($top, $mesa) : void{
			$planks = self::wood($mesa)[0];
			$air = VanillaBlocks::AIR();
			foreach($top === 6 ? [0, 4] : [0] as $floor){
				$t->fill(1, $floor, 0, 3, $floor + 2, 4, $air);
				$t->fill(0, $floor, 1, 4, $floor + 2, 3, $air);
			}
			if($top === 6){
				$t->fill(1, 3, 1, 3, 3, 3, $air);
			}
			foreach([1, 3] as $lx){
				foreach([1, 3] as $lz){
					$t->fill($lx, 0, $lz, $lx, $top, $lz, $planks);
				}
			}
			for($lx = 0; $lx <= 4; ++$lx){
				for($lz = 0; $lz <= 4; ++$lz){
					if(($lx % 4 !== 0 || $lz % 4 !== 0) && self::isOpen($t, $lx, -1, $lz)){
						$t->set($lx, -1, $lz, $planks);
					}
				}
			}
		});
		if(!$placed){
			return;
		}
		$ends = [[2, 5, 0, 0], [-1, 2, -1, 0], [5, 2, 1, 0]];
		if($top === 6){
			foreach([[2, 5, 0, 4], [-1, 2, -1, 4], [5, 2, 1, 4], [2, -1, 2, 4]] as $end){
				if($random->nextBoolean()){
					$ends[] = $end;
				}
			}
		}
		foreach($ends as [$lx, $lz, $turn, $rise]){
			[$nx, $nz] = Transform::column($ox, $oz, $rotation, $lx, $lz);
			$this->next($start, $nx, $y + $rise, $nz, ($rotation - $turn) & 3, $depth + 1, $random, $originX, $originZ, $mesa);
		}
	}

	private function stairs(StructureStart $start, int $x, int $y, int $z, int $rotation, int $depth, Random $random, int $originX, int $originZ, bool $mesa) : void{
		[$ox, $oz] = Transform::column($x, $z, $rotation, -1, 0);
		$placed = $this->add($start, $ox, $y, $oz, $rotation, 3, -5, 2, 9, $random, static function(Transform $t, Random $r) : void{
			$air = VanillaBlocks::AIR();
			$t->fill(0, 0, 0, 2, 2, 1, $air);
			$t->fill(0, -5, 7, 2, -3, 8, $air);
			for($i = 0; $i < 5; ++$i){
				$t->fill(0, $i < 4 ? -$i - 1 : -4, 2 + $i, 2, 2 - $i, 2 + $i, $air);
			}
			$t->fill(0, -5, 6, 2, -5, 6, $air);
		});
		if($placed){
			[$nx, $nz] = Transform::column($ox, $oz, $rotation, 1, 9);
			$this->next($start, $nx, $y - 5, $nz, $rotation, $depth + 1, $random, $originX, $originZ, $mesa);
		}
	}
}
