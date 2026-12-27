<?php

/*
 * BetterPMMP - jungle temple (jungle pyramid).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function crc32;

/**
 * Jungle temple, 12x15 blocks after the measurements of the game: two storeys and a cellar with two arrow traps
 * (tripwires that fire dispensers), a chest behind them and a second one behind a door that three levers and
 * sticky pistons open.
 */
final class JungleTemple extends SimpleStructure{

	public function __construct(){
		parent::__construct("jungle_temple", 32, 8, 14357619, 2 + self::SEARCH, [B::JUNGLE, B::BAMBOO_JUNGLE, B::JUNGLE_EDGE]);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		$rot = $random->nextBoundedInt(4);
		[$x, $z] = self::levelPlace($ctx, $x, $z, 7, [B::JUNGLE, B::BAMBOO_JUNGLE]);
		[$ox, $oz] = self::origin($x, $z, $rot, 12, 15);
		[$minX, $minZ, $maxX, $maxZ] = Transform::bounds($ox, $oz, $rot, 12, 15);
		$y = self::averageLevel($ctx, $minX, $minZ, $maxX, $maxZ);
		self::levelGround($start, [$minX, $y, $minZ, $maxX, $y + 14, $maxZ], false);
		$start->add(new StructurePiece($minX, $y - 4, $minZ, $maxX, $y + 14, $maxZ, static function(StructureCanvas $c, Random $r) use ($ox, $y, $oz, $rot) : void{
			$t = new Transform($c, $ox, $y, $oz, $rot);
			self::building($t);
			self::cellar($t, $r);
		}, $random->nextInt()));
		return true;
	}

	/** Two fifths cobblestone, the rest overgrown with moss; hangs on the position only. */
	private static function stone(Transform $t, int $x1, int $y1, int $z1, ?int $x2 = null, ?int $y2 = null, ?int $z2 = null) : void{
		for($x = $x1; $x <= ($x2 ?? $x1); ++$x){
			for($y = $y1; $y <= ($y2 ?? $y1); ++$y){
				for($z = $z1; $z <= ($z2 ?? $z1); ++$z){
					$t->set($x, $y, $z, self::stoneAt($x, $y, $z));
				}
			}
		}
	}

	private static function stoneAt(int $x, int $y, int $z) : Block{
		return (crc32($x . "," . $y . "," . $z) >> 4) % 5 < 2 ? VanillaBlocks::COBBLESTONE() : VanillaBlocks::MOSSY_COBBLESTONE();
	}

	private static function building(Transform $t) : void{
		$air = VanillaBlocks::AIR();
		$stairs = static function(int $x, int $y, int $z, string $facing) use ($t) : void{
			$t->put($x, $y, $z, "cobblestone_stairs", ["facing" => $facing, "half" => "bottom"]);
		};
		$t->fill(0, 1, 0, 11, 10, 14, $air);
		self::stone($t, 0, -4, 0, 11, 0, 14);
		for($x = 0; $x <= 11; ++$x){
			for($z = 0; $z <= 14; ++$z){
				$t->foundation($x, -4, $z, VanillaBlocks::COBBLESTONE(), 10);
			}
		}
		//ground floor, wider upper floor, stepped roof
		self::stone($t, 2, 1, 2, 9, 2, 12);
		self::stone($t, 1, 3, 1, 10, 6, 13);
		self::stone($t, 3, 7, 3, 8, 7, 11);
		self::stone($t, 4, 8, 4, 7, 8, 10);
		$t->fill(3, 1, 3, 8, 2, 11, $air);
		$t->fill(4, 3, 6, 7, 3, 9, $air);
		$t->fill(2, 4, 2, 9, 5, 12, $air);
		$t->fill(4, 6, 5, 7, 6, 9, $air);
		$t->fill(5, 7, 6, 6, 7, 8, $air);
		//entrance and windows
		$t->fill(5, 1, 2, 6, 2, 2, $air);
		$t->fill(5, 2, 12, 6, 2, 12, $air);
		$t->fill(5, 5, 1, 6, 5, 1, $air);
		$t->fill(5, 5, 13, 6, 5, 13, $air);
		foreach([1, 10] as $x){
			$t->set($x, 5, 5, $air);
			$t->set($x, 5, 9, $air);
		}
		//buttresses around the upper floor and posts on the corners
		foreach([0, 14] as $z){
			foreach([2, 4, 7, 9] as $x){
				self::stone($t, $x, 4, $z, $x, 5, $z);
			}
		}
		self::stone($t, 5, 6, 0, 6, 6, 0);
		foreach([0, 11] as $x){
			for($z = 2; $z <= 12; $z += 2){
				self::stone($t, $x, 4, $z, $x, 5, $z);
			}
			self::stone($t, $x, 6, 5);
			self::stone($t, $x, 6, 9);
		}
		foreach([2, 12] as $z){
			self::stone($t, 2, 7, $z, 2, 9, $z);
			self::stone($t, 9, 7, $z, 9, 9, $z);
		}
		foreach([4, 10] as $z){
			self::stone($t, 4, 9, $z);
			self::stone($t, 7, 9, $z);
		}
		self::stone($t, 5, 9, 7, 6, 9, 7);
		foreach([5, 6] as $x){
			$stairs($x, 9, 6, "south");
			$stairs($x, 9, 8, "north");
		}
		//steps in front, both flights up to the upper floor
		for($x = 4; $x <= 7; ++$x){
			$stairs($x, 0, 0, "south");
		}
		self::stone($t, 4, 1, 9, 4, 1, 9);
		self::stone($t, 7, 1, 9, 7, 1, 9);
		self::stone($t, 4, 1, 10, 7, 2, 10);
		foreach([4, 7] as $x){
			for($i = 0; $i < 3; ++$i){
				$stairs($x, 1 + $i, 8 + $i, "south");
			}
		}
		self::stone($t, 5, 4, 5, 6, 4, 5);
		$stairs(4, 4, 5, "east");
		$stairs(7, 4, 5, "west");
		//down into the cellar
		for($i = 0; $i < 4; ++$i){
			$t->fill(5, -$i, 7 + $i, 6, -$i, 9 + $i, $air);
			$stairs(5, -$i, 6 + $i, "north");
			$stairs(6, -$i, 6 + $i, "north");
		}
	}

	private static function cellar(Transform $t, Random $r) : void{
		$air = VanillaBlocks::AIR();
		$wire = static function(int $x, int $y, int $z) use ($t) : void{
			$t->put($x, $y, $z, "redstone_wire", ["power" => "0"]);
		};
		$vine = static function(int $x, int $y, int $z, string $side) use ($t) : void{
			$t->put($x, $y, $z, "vine", [$side => "true"]);
		};
		$t->fill(1, -3, 12, 10, -1, 13, $air);
		$t->fill(1, -3, 1, 3, -1, 13, $air);
		$t->fill(1, -3, 1, 9, -1, 5, $air);
		for($z = 1; $z <= 13; $z += 2){
			self::stone($t, 1, -3, $z, 1, -2, $z);
		}
		for($z = 2; $z <= 12; $z += 2){
			self::stone($t, 1, -1, $z, 3, -1, $z);
		}
		self::stone($t, 2, -2, 1, 5, -2, 1);
		self::stone($t, 7, -2, 1, 9, -2, 1);
		self::stone($t, 6, -3, 1);
		self::stone($t, 6, -1, 1);
		$arrows = static fn() => LootTables::chestNbt("jungle_temple_dispenser", $r, 9);
		$hook = static function(int $x, int $z, int $facing) use ($t) : void{
			$t->set($x, -3, $z, VanillaBlocks::TRIPWIRE_HOOK()->setFacing($t->facing($facing))->setConnected(true));
		};
		$string = VanillaBlocks::TRIPWIRE()->setConnected(true);
		//first trap: across the long corridor, wire along the wall to the dispenser at its end
		$hook(1, 8, Facing::EAST);
		$hook(4, 8, Facing::WEST);
		foreach([2, 3] as $x){
			$t->set($x, -3, 8, $string);
		}
		for($z = 7; $z >= 1; --$z){
			$wire(5, -3, $z);
		}
		$wire(4, -3, 1);
		$t->set(3, -3, 1, VanillaBlocks::MOSSY_COBBLESTONE());
		$t->put(3, -2, 1, "dispenser", ["facing" => "south"], $arrows());
		$vine(3, -2, 2, "north");
		//second trap: in front of the chest
		$hook(7, 1, Facing::SOUTH);
		$hook(7, 5, Facing::NORTH);
		foreach([2, 3, 4] as $z){
			$t->set(7, -3, $z, $string);
		}
		$wire(8, -3, 6);
		$wire(9, -3, 6);
		$wire(9, -3, 5);
		$t->set(9, -3, 4, VanillaBlocks::MOSSY_COBBLESTONE());
		$wire(9, -2, 4);
		$t->put(9, -2, 3, "dispenser", ["facing" => "west"], $arrows());
		$vine(8, -1, 3, "east");
		$vine(8, -2, 3, "east");
		$t->put(8, -3, 3, "chest", ["facing" => "west", "type" => "single"], LootTables::chestNbt("jungle_temple", $r));
		foreach([[9, -3, 2], [8, -3, 1], [4, -3, 5], [5, -2, 5], [5, -1, 5], [6, -3, 5], [7, -2, 5], [7, -1, 5], [8, -3, 5]] as [$x, $y, $z]){
			$t->set($x, $y, $z, VanillaBlocks::MOSSY_COBBLESTONE());
		}
		self::stone($t, 9, -1, 1, 9, -1, 5);
		//the puzzle: three levers on chiseled bricks move the pistons in front of the hidden chest
		$t->fill(8, -3, 8, 10, -1, 10, $air);
		self::stone($t, 8, -3, 8, 8, -3, 10);
		self::stone($t, 10, -3, 8, 10, -3, 10);
		for($x = 8; $x <= 10; ++$x){
			$t->put($x, -2, 11, "chiseled_stone_bricks");
			$t->put($x, -2, 12, "lever", ["face" => "wall", "facing" => "south", "powered" => "false"]);
		}
		$t->set(10, -2, 9, VanillaBlocks::MOSSY_COBBLESTONE());
		$wire(8, -2, 9);
		$wire(8, -2, 10);
		$wire(10, -1, 9);
		$t->put(9, -2, 8, "sticky_piston", ["facing" => "up", "extended" => "false"]);
		$t->put(10, -2, 8, "sticky_piston", ["facing" => "west", "extended" => "false"]);
		$t->put(10, -1, 8, "sticky_piston", ["facing" => "west", "extended" => "false"]);
		$t->put(10, -2, 10, "repeater", ["facing" => "south", "delay" => "1", "locked" => "false", "powered" => "false"]);
		$t->put(9, -3, 10, "chest", ["facing" => "north", "type" => "single"], LootTables::chestNbt("jungle_temple", $r));
	}
}
