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
use function min;

/**
 * 58x58 prismarine monument on the floor of deep oceans: a stepped body on
 * pillars, two wings in front with a colonnade between them, the penthouse on
 * top, flooded rooms, wet sponge rooms and the core with eight gold blocks.
 * Placement: spacing 32, separation 5, triangular.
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
			if($ctx->heightAt($cx, $cz) > 50){
				return false;
			}
		}
		$y = 39;
		//vanilla: three elder guardians, one in each wing and one in the top room
		$start->markers["mob:elder_guardian:0"] = [$x0 + 12, $y + 2, $z0 + 10];
		$start->markers["mob:elder_guardian:1"] = [$x0 + 45, $y + 2, $z0 + 10];
		$start->markers["mob:elder_guardian:2"] = [$x0 + 28, $y + 19, $z0 + 39];
		$start->add(new StructurePiece($x0, $y - 20, $z0, $x0 + 57, $y + 24, $z0 + 57, function(StructureCanvas $c, Random $r) use ($x0, $y, $z0) : void{
			$this->draw($c, $r, $x0, $y, $z0);
		}, $random->nextInt()));
		return true;
	}

	private function draw(StructureCanvas $c, Random $r, int $x0, int $y, int $z0) : void{
		$t = new Transform($c, $x0, $y, $z0, 0);
		$bricks = VanillaBlocks::PRISMARINE_BRICKS();
		$prismarine = VanillaBlocks::PRISMARINE();
		$dark = VanillaBlocks::DARK_PRISMARINE();
		$lantern = VanillaBlocks::SEA_LANTERN();
		$water = VanillaBlocks::WATER();

		//base platform on pillars, water above it
		$t->fill(0, 0, 0, 57, 0, 57, $prismarine);
		for($lx = 0; $lx <= 57; $lx += 5){
			for($lz = 0; $lz <= 57; $lz += 5){
				$t->foundation($lx, 0, $lz, $prismarine, 22);
			}
		}
		$t->fill(0, 1, 0, 57, 23, 57, $water);

		/** One step: hollow, with a parapet, corner posts and lanterns, and a rim that hangs over the step below. */
		$step = static function(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) use ($t, $bricks, $prismarine, $dark, $lantern, $water) : void{
			$t->box($x1, $y1, $z1, $x2, $y2, $z2, $bricks, $water);
			$t->fill($x1 + 1, $y2, $z1 + 1, $x2 - 1, $y2, $z2 - 1, $prismarine);
			foreach([[$x1, $z1], [$x2, $z1], [$x1, $z2], [$x2, $z2]] as [$cx, $cz]){
				$t->fill($cx, $y1, $cz, $cx, $y2 + 2, $cz, $bricks);
				$t->set($cx, $y2 + 1, $cz, $lantern);
			}
			//parapet with gaps, dark band below it
			for($lx = $x1 + 1; $lx < $x2; ++$lx){
				$t->set($lx, $y2 - 1, $z1, $dark);
				$t->set($lx, $y2 - 1, $z2, $dark);
				if(($lx - $x1) % 4 < 2){
					$t->set($lx, $y2 + 1, $z1, $bricks);
					$t->set($lx, $y2 + 1, $z2, $bricks);
				}
			}
			for($lz = $z1 + 1; $lz < $z2; ++$lz){
				$t->set($x1, $y2 - 1, $lz, $dark);
				$t->set($x2, $y2 - 1, $lz, $dark);
				if(($lz - $z1) % 4 < 2){
					$t->set($x1, $y2 + 1, $lz, $bricks);
					$t->set($x2, $y2 + 1, $lz, $bricks);
				}
			}
			//lanterns in the walls
			$ly = $y1 + 1;
			for($lx = $x1 + 4; $lx <= $x2 - 4; $lx += 6){
				$t->set($lx, $ly, $z1, $lantern);
				$t->set($lx, $ly, $z2, $lantern);
			}
			for($lz = $z1 + 4; $lz <= $z2 - 4; $lz += 6){
				$t->set($x1, $ly, $lz, $lantern);
				$t->set($x2, $ly, $lz, $lantern);
			}
		};

		//the stepped body
		$step(0, 1, 21, 57, 5, 57);
		$step(4, 5, 25, 53, 9, 53);
		$step(9, 9, 29, 48, 13, 49);
		$step(16, 13, 32, 41, 17, 46);
		//the wings in front
		foreach([[0, 23], [34, 57]] as [$a, $b]){
			$step($a, 1, 0, $b, 5, 21);
			$step($a + 4, 5, 4, $b - 4, 9, 25);
		}

		//penthouse on legs that reach over the step below
		$step(22, 17, 33, 35, 21, 45);
		$t->fill(24, 22, 35, 33, 22, 43, $dark);
		foreach([[20, 31], [37, 31], [20, 47], [37, 47]] as [$lx, $lz]){
			$t->fill($lx, 17, $lz, $lx, 20, $lz, $prismarine);
			$t->fill($lx < 28 ? $lx : 36, 20, $lz, $lx < 28 ? 21 : $lx, 20, $lz, $bricks);
			$t->fill($lx < 28 ? 21 : 36, 20, $lz < 39 ? $lz : 46, $lx < 28 ? 21 : 36, 20, $lz < 39 ? 32 : $lz, $bricks);
		}

		//colonnade between the wings and the entrance
		for($lz = 2; $lz <= 18; $lz += 4){
			foreach([25, 32] as $lx){
				$t->fill($lx, 1, $lz, $lx, 6, $lz, $prismarine);
				$t->set($lx, 7, $lz, $lantern);
			}
			$t->fill(24, 6, $lz, 33, 6, $lz, $bricks);
		}
		$t->fill(26, 1, 21, 31, 4, 21, $water);
		$t->fill(25, 1, 21, 25, 5, 21, $dark);
		$t->fill(32, 1, 21, 32, 5, 21, $dark);
		$t->fill(26, 5, 21, 31, 6, 21, $dark);

		//rooms: walls every eight blocks with openings to swim through
		$rooms = static function(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) use ($t, $bricks, $lantern, $water) : void{
			for($lx = $x1 + 8; $lx < $x2 - 3; $lx += 8){
				$t->fill($lx, $y1, $z1 + 1, $lx, $y2, $z2 - 1, $bricks);
			}
			for($lz = $z1 + 8; $lz < $z2 - 3; $lz += 8){
				$t->fill($x1 + 1, $y1, $lz, $x2 - 1, $y2, $lz, $bricks);
			}
			for($lx = $x1 + 8; $lx < $x2 - 3; $lx += 8){
				for($lz = $z1; $lz < $z2; $lz += 8){
					$t->fill($lx, $y1, $lz + 3, $lx, min($y2, $y1 + 1), min($z2 - 1, $lz + 5), $water);
				}
			}
			for($lz = $z1 + 8; $lz < $z2 - 3; $lz += 8){
				for($lx = $x1; $lx < $x2; $lx += 8){
					$t->fill($lx + 3, $y1, $lz, min($x2 - 1, $lx + 5), min($y2, $y1 + 1), $lz, $water);
				}
			}
			for($lx = $x1 + 8; $lx < $x2 - 3; $lx += 8){
				for($lz = $z1 + 8; $lz < $z2 - 3; $lz += 8){
					$t->set($lx, $y1 + 1, $lz, $lantern);
				}
			}
		};
		$rooms(0, 1, 21, 57, 4, 57);
		$rooms(4, 6, 25, 53, 8, 53);
		$rooms(9, 10, 29, 48, 12, 49);
		//the hall behind the entrance leads straight to the core
		$t->fill(26, 1, 22, 31, 4, 34, $water);
		foreach([[0, 23], [34, 57]] as [$a, $b]){
			$t->fill($a + 9, 1, 21, $a + 14, 3, 21, $water); //wing to body
			$t->fill($a + 10, 5, 10, $a + 13, 5, 13, $water); //wing: up
			$t->fill($a + 9, 6, 25, $a + 14, 8, 25, $water);
			$t->fill($a + 9, 1, 0, $a + 14, 3, 0, $water); //openings in front
			$t->fill($a + 9, 6, 4, $a + 14, 7, 4, $water);
		}
		//shafts between the storeys
		foreach([[14, 5, 28], [42, 5, 28], [12, 9, 40], [44, 9, 40], [20, 13, 38], [36, 13, 38], [28, 17, 36]] as [$lx, $ly, $lz]){
			$t->fill($lx, $ly, $lz, $lx + 1, $ly, $lz + 1, $water);
		}
		//core: 8 gold blocks in dark prismarine
		$t->box(25, 1, 36, 32, 8, 43, $dark, $water);
		$t->fill(28, 1, 36, 29, 2, 36, $water);
		$t->fill(27, 3, 38, 30, 6, 41, $dark);
		$t->fill(28, 4, 39, 29, 5, 40, VanillaBlocks::GOLD());
		//sponge rooms
		$sponge = VanillaBlocks::SPONGE()->setWet(true);
		foreach([[13, 12, 31], [38, 12, 42]] as [$lx, $ly, $lz]){
			for($i = 0; $i < 15; ++$i){
				$t->set($lx + $r->nextBoundedInt(6), $ly, $lz + $r->nextBoundedInt(5), $sponge);
			}
		}
	}
}
