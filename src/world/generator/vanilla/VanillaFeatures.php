<?php

/*
 * BetterPMMP - vanilla-style world features (trees, mushrooms, spikes, ...).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use function max;

/**
 * Feature placers that PocketMine's tree objects don't cover. All of them
 * write through {@link BlockWriter}, only replace air/plants/leaves, and stay
 * within ~7 blocks of their origin so they fit the population area.
 */
final class VanillaFeatures{

	private static function canReplace(BlockWriter $w, int $x, int $y, int $z) : bool{
		$block = $w->getBlock($x, $y, $z);
		return $block->canBeReplaced() || $block->getTypeId() === BlockTypeIds::AIR || $block instanceof \pocketmine\block\Leaves || $block instanceof \pocketmine\block\Sapling;
	}

	private static function leaf(BlockWriter $w, int $x, int $y, int $z, Block $leaves) : void{
		if(self::canReplace($w, $x, $y, $z)){
			$w->setBlock($x, $y, $z, $leaves);
		}
	}

	private static function log(BlockWriter $w, int $x, int $y, int $z, Block $log) : void{
		if(self::canReplace($w, $x, $y, $z)){
			$w->setBlock($x, $y, $z, $log);
		}
	}

	/** Small and large trees of the usual kinds; false if there was no room. */
	public static function tree(BlockWriter $w, int $x, int $y, int $z, string $kind, Random $r, bool $snow = false) : bool{
		[$log, $leaves] = match($kind){
			"poplar", "red_poplar", "orange_poplar", "yellow_poplar", "fallen_poplar" => [
				\pocketmine\block\ExtraVanillaBlocks::get("minecraft:poplar_log") ?? VanillaBlocks::BIRCH_LOG(),
				\pocketmine\block\ExtraVanillaBlocks::get("minecraft:" . (match($kind){
					"red_poplar", "orange_poplar", "yellow_poplar" => $kind,
					default => ["red_poplar", "orange_poplar", "yellow_poplar"][$r->nextBoundedInt(3)]
				}) . "_leaves") ?? VanillaBlocks::BIRCH_LEAVES()
			],
			"birch", "tall_birch", "fallen_birch" => [VanillaBlocks::BIRCH_LOG(), VanillaBlocks::BIRCH_LEAVES()],
			"spruce", "pine", "fallen_spruce", "mega_spruce", "mega_pine" => [VanillaBlocks::SPRUCE_LOG(), VanillaBlocks::SPRUCE_LEAVES()],
			"jungle", "jungle_plain", "fallen_jungle" => [VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::JUNGLE_LEAVES()],
			default => [VanillaBlocks::OAK_LOG(), VanillaBlocks::OAK_LEAVES()],
		};
		$tree = new VanillaTrees($w, $r, $log, $leaves);
		$grown = match($kind){
			"poplar", "red_poplar", "orange_poplar", "yellow_poplar" => $tree->poplar($x, $y, $z),
			"fallen_poplar" => $tree->fallenPoplar($x, $y, $z),
			"birch" => $tree->round($x, $y, $z, 5 + $r->nextBoundedInt(3)),
			"tall_birch" => $tree->round($x, $y, $z, 5 + $r->nextBoundedInt(3) + $r->nextBoundedInt(7)),
			"spruce" => $tree->spruce($x, $y, $z),
			"pine" => $tree->pine($x, $y, $z),
			"mega_spruce" => $tree->mega($x, $y, $z, false),
			"mega_pine" => $tree->mega($x, $y, $z, true),
			"jungle" => $tree->jungle($x, $y, $z),
			"jungle_plain" => $tree->round($x, $y, $z, 4 + $r->nextBoundedInt(9)), //grown from a sapling: no vines
			"fancy_oak" => $tree->fancyOak($x, $y, $z),
			"fallen_oak", "fallen_birch", "fallen_spruce", "fallen_jungle" => $tree->fallen($x, $y, $z, 4 + $r->nextBoundedInt(4)),
			default => $tree->round($x, $y, $z, 4 + $r->nextBoundedInt(3)),
		};
		if($grown && $snow){
			$tree->snow();
		}
		return $grown;
	}

	private static function hasSpace(BlockWriter $w, int $x, int $y, int $z, int $height, int $radius) : bool{
		for($yy = 1; $yy <= $height; ++$yy){
			for($xx = -$radius; $xx <= $radius; ++$xx){
				for($zz = -$radius; $zz <= $radius; ++$zz){
					if(!self::canReplace($w, $x + $xx, $y + $yy, $z + $zz)){
						return false;
					}
				}
			}
		}
		return true;
	}

	/** Roofed (dark) oak: 2x2 trunk with a wide, flat canopy. */
	public static function darkOak(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		return (new VanillaTrees($w, $r, VanillaBlocks::DARK_OAK_LOG(), VanillaBlocks::DARK_OAK_LEAVES()))->darkOak($x, $y, $z);
	}

	/**
	 * Pale oak (pale garden): 2x2 trunk like a dark oak with a wide canopy,
	 * pale hanging moss below the leaves, pale moss on the ground around it and,
	 * in about one tree in ten, a dormant natural creaking heart in the trunk.
	 */
	public static function paleOak(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		$tree = new VanillaTrees($w, $r, VanillaBlocks::PALE_OAK_LOG(), VanillaBlocks::PALE_OAK_LEAVES());
		if(!$tree->darkOak($x, $y, $z)){
			return false;
		}
		$air = VanillaBlocks::AIR()->getStateId();
		$moss = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:pale_hanging_moss");
		if($moss !== null){
			foreach($tree->getCrown() as [$lx, $ly, $lz]){
				if($r->nextBoundedInt(5) !== 0){
					continue;
				}
				$length = 0;
				for($wanted = 1 + $r->nextBoundedInt(3); $length < $wanted && $w->get($lx, $ly - 1 - $length, $lz) === $air;){
					++$length;
				}
				for($m = 1; $m <= $length; ++$m){
					$w->setBlock($lx, $ly - $m, $lz, $moss->withProperties(["tip" => $m === $length]));
				}
			}
		}
		// pale moss around the trunk
		$carpet = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:pale_moss_carpet");
		$mossBlock = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:pale_moss_block");
		if($carpet !== null && $mossBlock !== null){
			for($i = 0; $i < 10; ++$i){
				$mx = $x + $r->nextRange(-3, 4);
				$mz = $z + $r->nextRange(-3, 4);
				$ground = null;
				for($gy = $y + 2; $gy >= $y - 2; --$gy){
					if($w->getBlock($mx, $gy + 1, $mz)->getTypeId() === \pocketmine\block\BlockTypeIds::AIR && $w->getBlock($mx, $gy, $mz)->isSolid()){
						$ground = $gy;
						break;
					}
				}
				if($ground === null){
					continue;
				}
				$below = $w->getBlock($mx, $ground, $mz);
				if($below->getTypeId() === \pocketmine\block\BlockTypeIds::GRASS || $below->getTypeId() === \pocketmine\block\BlockTypeIds::DIRT){
					$w->setBlock($mx, $ground, $mz, $mossBlock);
					if($w->getBlock($mx, $ground + 1, $mz)->getTypeId() === \pocketmine\block\BlockTypeIds::AIR && $r->nextBoolean()){
						$w->setBlock($mx, $ground + 1, $mz, $carpet);
					}
				}
			}
		}
		// natural creaking heart in one of ten trees
		$heart = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:creaking_heart");
		if($heart !== null && $r->nextBoundedInt(10) === 0){
			$hx = $x + $r->nextBoundedInt(2);
			$hy = $y + 2 + $r->nextBoundedInt(3);
			$hz = $z + $r->nextBoundedInt(2);
			if($w->getBlock($hx, $hy, $hz) instanceof \pocketmine\block\Wood){
				$w->setBlock($hx, $hy, $hz, $heart->withProperties(["creaking_heart_state" => "dormant", "natural" => true, "pillar_axis" => "y"]));
			}
		}
		return true;
	}

	/** Old growth (mega) spruce / pine: 2x2 trunk, tall, narrow conical canopy. */
	public static function megaSpruce(BlockWriter $w, int $x, int $y, int $z, Random $r, bool $pine) : bool{
		return (new VanillaTrees($w, $r, VanillaBlocks::SPRUCE_LOG(), VanillaBlocks::SPRUCE_LEAVES()))->mega($x, $y, $z, $pine);
	}

	/** Cherry tree: short trunk that forks into two arms with round pink canopies. */
	public static function cherry(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		return (new VanillaTrees($w, $r, VanillaBlocks::CHERRY_LOG(), VanillaBlocks::CHERRY_LEAVES()))->cherry($x, $y, $z);
	}

	/** Mangrove: trunk standing on arched roots, irregular canopy with hanging leaves. */
	public static function mangrove(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		if(!self::hasSpace($w, $x, $y + 2, $z, 4, 0)){
			return false;
		}
		$log = VanillaBlocks::MANGROVE_LOG();
		$roots = VanillaBlocks::MANGROVE_ROOTS();
		$leaves = VanillaBlocks::MANGROVE_LEAVES();
		$rootHeight = 2 + $r->nextBoundedInt(2);
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			for($yy = 0; $yy <= $rootHeight; ++$yy){
				$reach = $rootHeight - $yy + 1;
				self::log($w, $x + $ox * $reach, $y + $yy, $z + $oz * $reach, $roots);
				if($yy > 0){
					self::log($w, $x + $ox * $reach, $y + $yy - 1, $z + $oz * $reach, $roots); //every step rests on the next one
				}
			}
		}
		$height = 5 + $r->nextBoundedInt(4);
		for($yy = 1; $yy <= $rootHeight + $height; ++$yy){
			self::log($w, $x, $y + $yy, $z, $yy <= $rootHeight ? $roots : $log);
		}
		$top = $y + $rootHeight + $height;
		self::blob($w, $x, $top, $z, 3, 2, $leaves, $r);
		for($i = 0; $i < 6; ++$i){
			$hx = $x + $r->nextRange(-2, 2);
			$hz = $z + $r->nextRange(-2, 2);
			for($d = 1; $d <= 1 + $r->nextBoundedInt(2); ++$d){
				if(!$w->getBlock($hx, $top - 1 - $d, $hz) instanceof \pocketmine\block\Leaves){
					break; //only below other leaves
				}
				self::leaf($w, $hx, $top - 2 - $d, $hz, $leaves);
			}
		}
		return true;
	}

	/** Swamp oak: plain oak with a wider canopy draped in vines. */
	public static function swampOak(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		return (new VanillaTrees($w, $r, VanillaBlocks::OAK_LOG(), VanillaBlocks::OAK_LEAVES()))->swampOak($x, $y, $z);
	}

	/** Huge red or brown mushroom. */
	public static function hugeMushroom(BlockWriter $w, int $x, int $y, int $z, Random $r, bool $red) : bool{
		return VanillaTrees::mushroom($w, $x, $y, $z, $r, $red);
	}

	/** Ice spike: a tall tapering column of packed ice. */
	public static function iceSpike(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$ice = VanillaBlocks::PACKED_ICE();
		$tall = $r->nextBoundedInt(16) === 0;
		$height = $tall ? 25 + $r->nextBoundedInt(25) : 6 + $r->nextBoundedInt(8);
		$baseRadius = $tall ? 2 : 1 + $r->nextBoundedInt(2);
		for($yy = -2; $yy <= $height; ++$yy){
			$radius = (int) ($baseRadius * (1 - max(0, $yy) / ($height + 1)) + 0.5);
			for($dx = -$radius; $dx <= $radius; ++$dx){
				for($dz = -$radius; $dz <= $radius; ++$dz){
					if($dx * $dx + $dz * $dz <= $radius * $radius + ($yy < 0 ? 1 : 0)){
						$w->setBlock($x + $dx, $y + $yy, $z + $dz, $ice);
					}
				}
			}
		}
	}

	/** Mossy cobblestone boulder (old growth taiga). */
	public static function boulder(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$stone = VanillaBlocks::MOSSY_COBBLESTONE();
		for($i = 0; $i < 3; ++$i){
			$radius = 1 + $r->nextBoundedInt(2);
			$cx = $x + $r->nextRange(-1, 1);
			$cz = $z + $r->nextRange(-1, 1);
			for($dx = -$radius; $dx <= $radius; ++$dx){
				for($dy = -$radius; $dy <= $radius; ++$dy){
					for($dz = -$radius; $dz <= $radius; ++$dz){
						if($dx * $dx + $dy * $dy + $dz * $dz <= $radius * $radius){
							$w->setBlock($cx + $dx, $y + $dy, $cz + $dz, $stone);
						}
					}
				}
			}
		}
	}

	/** Jungle bush: one log with a small leaf mound. */
	public static function jungleBush(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		(new VanillaTrees($w, $r, VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::OAK_LEAVES()))->bush($x, $y, $z);
	}

	/** Mega jungle tree: 2x2 trunk, vines and a big canopy. */
	public static function megaJungle(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		return (new VanillaTrees($w, $r, VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::JUNGLE_LEAVES()))->megaJungle($x, $y, $z);
	}

	private static function blob(BlockWriter $w, int $x, int $y, int $z, int $radius, int $vertical, Block $leaves, Random $r) : void{
		for($dy = -$vertical; $dy <= $vertical; ++$dy){
			for($dx = -$radius; $dx <= $radius; ++$dx){
				for($dz = -$radius; $dz <= $radius; ++$dz){
					$dist = ($dx * $dx + $dz * $dz) / ($radius * $radius + 0.5) + ($dy * $dy) / ($vertical * $vertical + 1);
					if($dist <= 1.0 || ($dist <= 1.25 && $r->nextBoolean())){
						self::leaf($w, $x + $dx, $y + $dy, $z + $dz, $leaves);
					}
				}
			}
		}
	}
}
