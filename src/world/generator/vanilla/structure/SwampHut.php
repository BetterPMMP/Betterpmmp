<?php

/*
 * BetterPMMP - swamp hut (witch hut).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\utils\Random;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function max;

/**
 * Witch hut after the measurements of the game: spruce planks on four oak posts in the swamp, a porch, a roof with
 * eaves all round, and inside a cauldron, a crafting table and a mushroom in a pot. A witch and her cat live there.
 */
final class SwampHut extends SimpleStructure{

	public function __construct(){
		parent::__construct("swamp_hut", 32, 8, 14357620, 1, [B::SWAMPLAND]);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		$rot = $random->nextBoundedInt(4);
		[$ox, $oz] = self::origin($x, $z, $rot, 7, 9);
		[$minX, $minZ, $maxX, $maxZ] = Transform::bounds($ox, $oz, $rot, 7, 9);
		$y = max(63, self::averageLevel($ctx, $minX, $minZ, $maxX, $maxZ) + 1);
		foreach(["witch" => [3, 4], "black_cat" => [2, 5]] as $mob => [$lx, $lz]){
			[$wx, $wz] = Transform::column($ox, $oz, $rot, $lx, $lz);
			$start->markers["mob:" . $mob . ":0"] = [$wx, $y + 2, $wz];
		}
		$start->add(new StructurePiece($minX, $y - 8, $minZ, $maxX, $y + 6, $maxZ, static function(StructureCanvas $c, Random $r) use ($ox, $y, $oz, $rot) : void{
			$t = new Transform($c, $ox, $y, $oz, $rot);
			$planks = VanillaBlocks::SPRUCE_PLANKS();
			$log = VanillaBlocks::OAK_LOG();
			$air = VanillaBlocks::AIR();
			$fence = VanillaBlocks::OAK_FENCE();
			$t->fill(0, 1, 0, 6, 6, 8, $air);
			$t->fill(1, 1, 1, 5, 1, 7, $planks);
			$t->fill(2, 1, 0, 4, 1, 0, $planks);
			$t->fill(1, 4, 2, 5, 4, 7, $planks);
			//walls; the door is the gap at x = 4
			$t->fill(2, 2, 2, 3, 3, 2, $planks);
			$t->fill(1, 2, 3, 1, 3, 6, $planks);
			$t->fill(5, 2, 3, 5, 3, 6, $planks);
			$t->fill(2, 2, 7, 4, 3, 7, $planks);
			foreach([1, 5] as $lx){
				foreach([2, 7] as $lz){
					$t->fill($lx, 0, $lz, $lx, 3, $lz, $log);
					$t->foundation($lx, 0, $lz, $log, 10);
				}
			}
			//windows and porch
			$t->set(2, 3, 2, $fence);
			$t->set(3, 3, 7, $fence);
			$t->set(1, 3, 4, $air);
			$t->set(5, 3, 4, $air);
			$t->set(5, 3, 5, $air);
			$t->set(1, 2, 1, $fence);
			$t->set(5, 2, 1, $fence);
			//furniture
			$t->put(1, 3, 5, "flower_pot", [], CompoundTag::create()->setTag("PlantBlock", GlobalBlockStateHandlers::getSerializer()->serialize(VanillaBlocks::RED_MUSHROOM()->getStateId())->toNbt()));
			$t->set(3, 2, 6, VanillaBlocks::CRAFTING_TABLE());
			$t->set(4, 2, 6, VanillaBlocks::CAULDRON());
			//eaves
			for($lx = 0; $lx <= 6; ++$lx){
				$t->put($lx, 4, 1, "spruce_stairs", ["facing" => "south", "half" => "bottom"]);
				$t->put($lx, 4, 8, "spruce_stairs", ["facing" => "north", "half" => "bottom"]);
			}
			for($lz = 2; $lz <= 7; ++$lz){
				$t->put(0, 4, $lz, "spruce_stairs", ["facing" => "east", "half" => "bottom"]);
				$t->put(6, 4, $lz, "spruce_stairs", ["facing" => "west", "half" => "bottom"]);
			}
		}, $random->nextInt()));
		return true;
	}
}
