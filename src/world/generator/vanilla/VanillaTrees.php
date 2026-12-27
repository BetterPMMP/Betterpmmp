<?php

/*
 * BetterPMMP - trees and huge mushrooms in the proportions of vanilla.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\Block;
use pocketmine\block\Leaves;
use pocketmine\block\MushroomStem;
use pocketmine\block\RedMushroomBlock;
use pocketmine\block\Sapling;
use pocketmine\block\utils\MushroomBlockType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wood;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use function abs;
use function array_values;
use function cos;
use function floor;
use function intdiv;
use function max;
use function min;
use function sin;
use function sqrt;
use const M_PI;

/**
 * Grows one tree. $y is always the ground block, the trunk starts above it.
 * Every crown closes above its trunk, so no log looks out of the top.
 */
final class VanillaTrees{

	/** @var array<string, array{int, int, int}> leaves of this tree */
	private array $crown = [];

	public function __construct(
		private BlockWriter $w,
		private Random $r,
		private Block $log,
		private Block $leaves
	){}

	/** Poplar leaves are blocks of the Bedrock palette and have a class of their own. */
	public static function isLeaves(Block $block) : bool{
		return $block instanceof Leaves || $block instanceof \pocketmine\block\VanillaDecayingLeaves;
	}

	private function free(int $x, int $y, int $z) : bool{
		$block = $this->w->getBlock($x, $y, $z);
		return $block->canBeReplaced() || self::isLeaves($block) || $block instanceof Sapling;
	}

	/**
	 * Room for the tree: only the trunk itself up to $limit, a wider area above.
	 * $size is the width of the trunk (1 or 2).
	 */
	private function hasRoom(int $x, int $y, int $z, int $height, int $limit = 1, int $upper = 1, int $size = 1) : bool{
		if($y < Overworld::MIN_Y + 1 || $y + $height + 2 >= Overworld::MAX_Y){
			return false;
		}
		for($yy = 1; $yy <= $height + 2; ++$yy){
			$radius = $yy <= $limit ? 0 : $upper;
			for($dx = -$radius; $dx < $radius + $size; ++$dx){
				for($dz = -$radius; $dz < $radius + $size; ++$dz){
					if(!$this->free($x + $dx, $y + $yy, $z + $dz)){
						return false;
					}
				}
			}
		}
		return true;
	}

	private function putLog(int $x, int $y, int $z, int $axis = Axis::Y) : void{
		if($this->free($x, $y, $z)){
			$this->w->setBlock($x, $y, $z, match(true){
				$axis === Axis::Y => $this->log,
				$this->log instanceof Wood => (clone $this->log)->setAxis($axis),
				$this->log instanceof \pocketmine\block\VanillaPillarLog => $this->log->withProperties(["pillar_axis" => $axis === Axis::X ? "x" : "z"]),
				default => $this->log
			});
			unset($this->crown["$x:$y:$z"]);
		}
	}

	private function putLeaf(int $x, int $y, int $z) : void{
		if($this->free($x, $y, $z)){
			$this->w->setBlock($x, $y, $z, $this->leaves);
			$this->crown["$x:$y:$z"] = [$x, $y, $z];
		}
	}

	private function trunk(int $x, int $y, int $z, int $height) : void{
		for($yy = 1; $yy <= $height; ++$yy){
			$this->putLog($x, $y + $yy, $z);
		}
	}

	/**
	 * One flat layer of leaves. $skip gets the distances from the trunk (x, z)
	 * and tells which places stay empty.
	 *
	 * @phpstan-param \Closure(int, int) : bool $skip
	 */
	private function layer(int $x, int $y, int $z, int $radius, bool $wide, \Closure $skip) : void{
		$extra = $wide ? 1 : 0;
		for($dx = -$radius; $dx <= $radius + $extra; ++$dx){
			for($dz = -$radius; $dz <= $radius + $extra; ++$dz){
				$ax = $wide ? min(abs($dx), abs($dx - 1)) : abs($dx);
				$az = $wide ? min(abs($dz), abs($dz - 1)) : abs($dz);
				if(!$skip($ax, $az)){
					$this->putLeaf($x + $dx, $y, $z + $dz);
				}
			}
		}
	}

	/** Round crown of oak, birch, jungle and swamp trees; $top is the layer above the trunk. */
	private function blob(int $x, int $top, int $z, int $radius) : void{
		for($layer = 0; $layer <= 3; ++$layer){
			$size = max(0, $radius - 1 + intdiv($layer, 2));
			$this->layer($x, $top - $layer, $z, $size, false, fn(int $ax, int $az) : bool => $ax === $size && $az === $size && ($layer === 0 || $this->r->nextBoolean()));
		}
	}

	/** Vines that hang from the sides of the crown. */
	private function crownVines(int $chance) : void{
		foreach($this->crown as [$x, $y, $z]){
			foreach(Facing::HORIZONTAL as $face){
				if($this->r->nextBoundedInt($chance) !== 0){
					continue;
				}
				[$ox, , $oz] = Facing::OFFSET[$face];
				$vine = VanillaBlocks::VINES()->setFace(Facing::opposite($face), true);
				for($d = 0; $d < 5 && $this->isAir($x + $ox, $y - $d, $z + $oz); ++$d){
					$this->w->setBlock($x + $ox, $y - $d, $z + $oz, $vine);
				}
			}
		}
	}

	private function trunkVines(int $x, int $y, int $z, int $height, int $size) : void{
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			$vine = VanillaBlocks::VINES()->setFace(Facing::opposite($face), true);
			for($side = 0; $side < $size; ++$side){
				$vx = $x + ($ox > 0 ? $size : ($ox < 0 ? -1 : $side));
				$vz = $z + ($oz > 0 ? $size : ($oz < 0 ? -1 : $side));
				for($yy = 1; $yy <= $height; ++$yy){
					if($this->r->nextBoundedInt(3) !== 0 && $this->isAir($vx, $y + $yy, $vz)){
						$this->w->setBlock($vx, $y + $yy, $vz, $vine);
					}
				}
			}
		}
	}

	private function isAir(int $x, int $y, int $z) : bool{
		return $this->w->get($x, $y, $z) === Block::EMPTY_STATE_ID;
	}

	/** @return list<array{int, int, int}> */
	public function getCrown() : array{
		return array_values($this->crown);
	}

	/** Snow on top of the crown in cold biomes. */
	public function snow() : void{
		$snow = VanillaBlocks::SNOW_LAYER();
		foreach($this->crown as [$x, $y, $z]){
			if($this->w->highest($x, $z) === $y){
				$this->w->setBlock($x, $y + 1, $z, $snow);
			}
		}
	}

	//---------------------------------------------------------------- simple trees

	/** Straight trunk with a round crown: oak, birch, jungle tree, swamp oak. */
	public function round(int $x, int $y, int $z, int $height, int $radius = 2) : bool{
		if(!$this->hasRoom($x, $y, $z, $height)){
			return false;
		}
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$this->trunk($x, $y, $z, $height);
		$this->blob($x, $y + $height + 1, $z, $radius);
		return true;
	}

	public function swampOak(int $x, int $y, int $z) : bool{
		if(!$this->round($x, $y, $z, 5 + $this->r->nextBoundedInt(4), 3)){
			return false;
		}
		$this->crownVines(4);
		return true;
	}

	public function jungle(int $x, int $y, int $z) : bool{
		$height = 4 + $this->r->nextBoundedInt(9);
		if(!$this->round($x, $y, $z, $height)){
			return false;
		}
		if($height > 5 && $this->r->nextBoundedInt(5) === 0){
			for($yy = $height - 2; $yy <= $height; ++$yy){
				foreach(Facing::HORIZONTAL as $face){
					[$ox, , $oz] = Facing::OFFSET[$face];
					if($this->r->nextBoundedInt(4) === 0 && $this->isAir($x + $ox, $y + $yy - 2, $z + $oz)){
						$this->w->setBlock($x + $ox, $y + $yy - 2, $z + $oz, VanillaBlocks::COCOA_POD()->setFacing($face)->setAge($this->r->nextBoundedInt(3)));
					}
				}
			}
		}
		$this->trunkVines($x, $y, $z, $height, 1);
		$this->crownVines(4);
		return true;
	}

	/** Low bush of the jungle: one log under a small dome. */
	public function bush(int $x, int $y, int $z) : bool{
		if(!$this->free($x, $y + 1, $z)){
			return false;
		}
		$this->putLog($x, $y + 1, $z);
		for($layer = 0; $layer <= 2; ++$layer){
			$this->layer($x, $y + 3 - $layer, $z, $layer, false, fn(int $ax, int $az) : bool => $layer > 0 && $ax === $layer && $az === $layer && $this->r->nextBoolean());
		}
		return true;
	}

	/** Poplar: one straight trunk under a very wide, domed crown; shelf mushrooms grow on its bark. */
	public function poplar(int $x, int $y, int $z) : bool{
		$height = 7 + $this->r->nextBoundedInt(5);
		if(!$this->hasRoom($x, $y, $z, $height)){
			return false;
		}
		$radius = 4 + $this->r->nextBoundedInt($height > 8 ? 3 : 2);
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$this->trunk($x, $y, $z, $height);
		$bottom = 3 + $this->r->nextBoundedInt(2);
		$layers = $height + 1 - $bottom;
		for($layer = 0; $layer <= $layers; ++$layer){
			$bend = ($layer / $layers - 0.35) / 0.68;
			$size = $radius * sqrt(max(0.0, 1 - $bend * $bend));
			$this->layer($x, $y + $bottom + $layer, $z, (int) floor($size + 0.5), false, function(int $ax, int $az) use ($size) : bool{
				$distance = $ax * $ax + $az * $az;
				$edge = ($size + 0.4) * ($size + 0.4);
				return $distance > $edge || ($distance > $edge * 0.72 && $this->r->nextBoundedInt(5) === 0);
			});
		}
		//branches inside the crown carry its far leaves
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			for($i = 1; $i <= $radius - 2; ++$i){
				foreach($layers > 5 ? [1, 4] : [2] as $level){
					$this->putLog($x + $ox * $i, $y + $bottom + $level, $z + $oz * $i, $ox !== 0 ? Axis::X : Axis::Z);
				}
			}
		}
		for($yy = 1; $yy < $bottom; ++$yy){
			if($this->r->nextBoundedInt(3) === 0){
				$this->shelfMushroom($x, $y + $yy, $z);
			}
		}
		return true;
	}

	/** A shelf mushroom on a random side of a log. */
	private function shelfMushroom(int $x, int $y, int $z) : void{
		$face = Facing::HORIZONTAL[$this->r->nextBoundedInt(4)];
		[$ox, , $oz] = Facing::OFFSET[$face];
		$mushroom = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:shelf_mushroom");
		if($mushroom !== null && $this->isAir($x + $ox, $y, $z + $oz)){
			$this->w->setBlock($x + $ox, $y, $z + $oz, $mushroom->withProperties(["minecraft:cardinal_direction" => Facing::toString($face), "growth" => $this->r->nextBoundedInt(2)]));
		}
	}

	/** Fallen poplar: the stump is mostly overgrown, mushrooms sit on and beside the wood. */
	public function fallenPoplar(int $x, int $y, int $z) : bool{
		if(!$this->fallen($x, $y, $z, 4 + $this->r->nextBoundedInt(4))){
			return false;
		}
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			if($this->r->nextBoundedInt(4) !== 0 && $this->isAir($x + $ox, $y + 1, $z + $oz)){
				$this->w->setBlock($x + $ox, $y + 1, $z + $oz, VanillaBlocks::VINES()->setFace(Facing::opposite($face), true));
			}
		}
		for($dx = -11; $dx <= 11; ++$dx){
			for($dz = -11; $dz <= 11; ++$dz){
				if(($dx !== 0 && $dz !== 0) || ($dx === 0 && $dz === 0) || !$this->w->getBlock($x + $dx, $y + 1, $z + $dz)->hasSameTypeId($this->log)){
					continue;
				}
				$roll = $this->r->nextBoundedInt(8);
				if($roll === 0){
					$this->shelfMushroom($x + $dx, $y + 1, $z + $dz);
				}elseif($roll === 1 && $this->isAir($x + $dx, $y + 2, $z + $dz)){
					$this->w->setBlock($x + $dx, $y + 2, $z + $dz, $this->r->nextBoolean() ? VanillaBlocks::RED_MUSHROOM() : VanillaBlocks::BROWN_MUSHROOM());
				}
			}
		}
		return true;
	}

	//---------------------------------------------------------------- conifers

	public function spruce(int $x, int $y, int $z) : bool{
		$height = 5 + $this->r->nextBoundedInt(3) + $this->r->nextBoundedInt(2);
		if(!$this->hasRoom($x, $y, $z, $height, 2, 2)){
			return false;
		}
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$this->trunk($x, $y, $z, $height);
		$top = $y + $height + 1 + $this->r->nextBoundedInt(3);
		$widest = 2 + $this->r->nextBoundedInt(2);
		$bottom = $y + $height + 1 - max(4, $height - 1 - $this->r->nextBoundedInt(2));
		$radius = $this->r->nextBoundedInt(2);
		$limit = 1;
		$start = 0;
		for($yy = $top; $yy >= $bottom; --$yy){
			$this->layer($x, $yy, $z, $radius, false, fn(int $ax, int $az) : bool => $radius > 0 && $ax === $radius && $az === $radius);
			if($radius >= $limit){
				$radius = $start;
				$start = 1;
				$limit = min($limit + 1, $widest);
			}else{
				++$radius;
			}
		}
		return true;
	}

	/** Tall bare trunk with a small tuft on top. */
	public function pine(int $x, int $y, int $z) : bool{
		$height = 6 + $this->r->nextBoundedInt(5);
		if(!$this->hasRoom($x, $y, $z, $height, 2, 2)){
			return false;
		}
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$this->trunk($x, $y, $z, $height);
		$tuft = 3 + $this->r->nextBoundedInt(2);
		$widest = 1 + $this->r->nextBoundedInt($height - $tuft + 1);
		$radius = 0;
		for($layer = 0; $layer <= $tuft; ++$layer){
			$this->layer($x, $y + $height + 2 - $layer, $z, $radius, false, fn(int $ax, int $az) : bool => $radius > 0 && $ax === $radius && $az === $radius);
			if($radius >= 1 && $layer === $tuft - 1){
				--$radius;
			}elseif($radius < min(3, $widest)){
				++$radius;
			}
		}
		return true;
	}

	/** Giant spruce, or giant pine with its crown only at the top. */
	public function mega(int $x, int $y, int $z, bool $pine) : bool{
		$height = 13 + $this->r->nextBoundedInt(3) + $this->r->nextBoundedInt(15);
		if(!$this->hasRoom($x, $y, $z, $height, 1, 1, 2)){
			return false;
		}
		for($dx = 0; $dx < 2; ++$dx){
			for($dz = 0; $dz < 2; ++$dz){
				$this->w->setBlock($x + $dx, $y, $z + $dz, VanillaBlocks::DIRT());
				$this->trunk($x + $dx, $y, $z + $dz, $dx === 0 && $dz === 0 ? $height : $height - 1);
			}
		}
		$crown = $pine ? 3 + $this->r->nextBoundedInt(5) : 13 + $this->r->nextBoundedInt(5);
		$last = 0;
		for($layer = 0; $layer <= $crown; ++$layer){
			$yy = $y + $height + 1 - $layer;
			$base = (int) floor($layer / $crown * 3.5);
			$radius = $layer > 0 && $base === $last && ($yy & 1) === 0 ? $base + 1 : $base;
			$this->layer($x, $yy, $z, $radius, true, fn(int $ax, int $az) : bool => $ax + $az >= 7 || $ax * $ax + $az * $az > $radius * $radius);
			$last = $base;
		}
		$this->podzol($x, $y, $z);
		return true;
	}

	/** Patches of podzol around the foot of a giant spruce. */
	private function podzol(int $x, int $y, int $z) : void{
		$spots = [[-1, -1], [2, -1], [-1, 2], [2, 2]];
		for($i = 0; $i < 5; ++$i){
			$px = $this->r->nextBoundedInt(8);
			$pz = $this->r->nextBoundedInt(8);
			if($px === 0 || $px === 7 || $pz === 0 || $pz === 7){
				$spots[] = [$px - 3, $pz - 3];
			}
		}
		$soil = [VanillaBlocks::GRASS()->getStateId(), VanillaBlocks::DIRT()->getStateId()];
		$podzol = VanillaBlocks::PODZOL()->getStateId();
		foreach($spots as [$sx, $sz]){
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					if(abs($dx) === 2 && abs($dz) === 2){
						continue;
					}
					for($dy = 2; $dy >= -3; --$dy){
						$id = $this->w->get($x + $sx + $dx, $y + $dy, $z + $sz + $dz);
						if($id === $soil[0] || $id === $soil[1]){
							if(!$this->w->getBlock($x + $sx + $dx, $y + $dy + 1, $z + $sz + $dz)->isSolid()){
								$this->w->set($x + $sx + $dx, $y + $dy, $z + $sz + $dz, $podzol);
							}
							break;
						}
						if($id !== Block::EMPTY_STATE_ID && $dy < 0){
							break;
						}
					}
				}
			}
		}
	}

	//---------------------------------------------------------------- dark and pale oak

	/** Thick, slightly bent trunk with a wide flat crown and a few side stubs. */
	public function darkOak(int $x, int $y, int $z) : bool{
		$height = 6 + $this->r->nextBoundedInt(3) + $this->r->nextBoundedInt(2);
		if(!$this->hasRoom($x, $y, $z, $height, 1, 1, 2)){
			return false;
		}
		for($dx = 0; $dx < 2; ++$dx){
			for($dz = 0; $dz < 2; ++$dz){
				$this->w->setBlock($x + $dx, $y, $z + $dz, VanillaBlocks::DIRT());
			}
		}
		[$ox, , $oz] = Facing::OFFSET[Facing::HORIZONTAL[$this->r->nextBoundedInt(4)]];
		$bendFrom = $height - $this->r->nextBoundedInt(4);
		$bend = 2 - $this->r->nextBoundedInt(3);
		$tx = $x;
		$tz = $z;
		for($yy = 1; $yy <= $height; ++$yy){
			if($yy > $bendFrom && $bend > 0){
				$tx += $ox;
				$tz += $oz;
				--$bend;
			}
			for($dx = 0; $dx < 2; ++$dx){
				for($dz = 0; $dz < 2; ++$dz){
					$this->putLog($tx + $dx, $y + $yy, $tz + $dz);
				}
			}
		}
		$top = $y + $height;
		$corner = fn(int $radius) : \Closure => fn(int $ax, int $az) : bool => $ax === $radius && $az === $radius;
		$this->layer($tx, $top - 1, $tz, 2, true, fn() : bool => false);
		$this->layer($tx, $top, $tz, 3, true, $corner(3));
		$this->layer($tx, $top + 1, $tz, 2, true, fn(int $ax, int $az) : bool => $ax + $az > 2);
		if($this->r->nextBoolean()){
			$this->layer($tx, $top + 2, $tz, 0, true, fn() : bool => false);
		}
		//stubs growing out of the crown beside the trunk
		for($dx = -1; $dx <= 2; ++$dx){
			for($dz = -1; $dz <= 2; ++$dz){
				if(($dx >= 0 && $dx <= 1 && $dz >= 0 && $dz <= 1) || $this->r->nextBoundedInt(3) !== 0){
					continue;
				}
				for($length = 2 + $this->r->nextBoundedInt(3), $d = 1; $d <= $length; ++$d){
					$this->putLog($x + $dx, $top - $d, $z + $dz);
				}
				$this->layer($x + $dx, $top - 1, $z + $dz, 2, false, $corner(2));
				$this->layer($x + $dx, $top, $z + $dz, 1, false, fn() : bool => false);
			}
		}
		return true;
	}

	//---------------------------------------------------------------- big oak

	/** Large oak with branches that each carry their own ball of leaves. */
	public function fancyOak(int $x, int $y, int $z) : bool{
		$size = 3 + $this->r->nextBoundedInt(12) + 2;
		for($yy = 1; $yy <= $size + 1; ++$yy){
			if(!$this->free($x, $y + $yy, $z)){
				return false;
			}
		}
		$trunk = (int) floor($size * 0.618);
		$perLayer = min(1, (int) floor(1.382 + ($size / 13) ** 2));
		$branches = [[$x, $y + 1 + $size - 5, $z, $y + 1 + $trunk]];
		for($h = $size - 5; $h >= 0; --$h){
			$spread = $this->fancyWidth($size, $h);
			if($spread < 0){
				continue;
			}
			for($i = 0; $i < $perLayer; ++$i){
				$length = $spread * ($this->r->nextFloat() + 0.328);
				$angle = $this->r->nextFloat() * 2 * M_PI;
				$bx = $x + (int) floor($length * sin($angle) + 0.5);
				$bz = $z + (int) floor($length * cos($angle) + 0.5);
				$by = $y + 1 + $h - 1;
				if(!$this->canReach([$bx, $by, $bz], [$bx, $by + 5, $bz])){
					continue;
				}
				$from = min($y + 1 + $trunk, (int) floor($by - sqrt(($x - $bx) ** 2 + ($z - $bz) ** 2) * 0.381));
				if($this->canReach([$x, $from, $z], [$bx, $by, $bz])){
					$branches[] = [$bx, $by, $bz, $from];
				}
			}
		}
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$this->trunk($x, $y, $z, $trunk + 1);
		$tops = [];
		foreach($branches as [$bx, $by, $bz, $from]){
			if($from - $y - 1 < $size * 0.2){
				continue; //would start too close to the ground
			}
			$this->limb([$x, $from, $z], [$bx, $by, $bz]);
			$tops[] = [$bx, $by, $bz];
		}
		foreach($tops as [$bx, $by, $bz]){
			for($layer = 0; $layer <= 4; ++$layer){
				$radius = $layer === 0 || $layer === 4 ? 2 : 3;
				$this->layer($bx, $by + $layer, $bz, $radius, false, fn(int $ax, int $az) : bool => ($ax + 0.5) ** 2 + ($az + 0.5) ** 2 > $radius * $radius);
			}
		}
		return true;
	}

	private function fancyWidth(int $size, int $h) : float{
		if($h < $size * 0.3){
			return -1.0;
		}
		$half = $size / 2;
		$offset = $half - $h;
		if(abs($offset) >= $half){
			return 0.0;
		}
		return sqrt($half * $half - $offset * $offset) * 0.5;
	}

	/**
	 * @param array{int, int, int} $from
	 * @param array{int, int, int} $to
	 *
	 * @return list<array{int, int, int}>
	 */
	private function line(array $from, array $to) : array{
		$dx = $to[0] - $from[0];
		$dy = $to[1] - $from[1];
		$dz = $to[2] - $from[2];
		$steps = max(abs($dx), abs($dy), abs($dz));
		if($steps === 0){
			return [$from];
		}
		$points = [];
		for($i = 0; $i <= $steps; ++$i){
			$points[] = [$from[0] + (int) floor(0.5 + $i * $dx / $steps), $from[1] + (int) floor(0.5 + $i * $dy / $steps), $from[2] + (int) floor(0.5 + $i * $dz / $steps)];
		}
		return $points;
	}

	/**
	 * @param array{int, int, int} $from
	 * @param array{int, int, int} $to
	 */
	private function canReach(array $from, array $to) : bool{
		foreach($this->line($from, $to) as [$x, $y, $z]){
			if(!$this->free($x, $y, $z)){
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array{int, int, int} $from
	 * @param array{int, int, int} $to
	 */
	private function limb(array $from, array $to) : void{
		foreach($this->line($from, $to) as [$x, $y, $z]){
			$dx = abs($x - $from[0]);
			$dz = abs($z - $from[2]);
			$this->putLog($x, $y, $z, max($dx, $dz) === 0 ? Axis::Y : ($dx >= $dz ? Axis::X : Axis::Z));
		}
	}

	//---------------------------------------------------------------- jungle giant

	public function megaJungle(int $x, int $y, int $z) : bool{
		$height = 10 + $this->r->nextBoundedInt(3) + $this->r->nextBoundedInt(20);
		if(!$this->hasRoom($x, $y, $z, $height, 1, 1, 2)){
			return false;
		}
		for($dx = 0; $dx < 2; ++$dx){
			for($dz = 0; $dz < 2; ++$dz){
				$this->w->setBlock($x + $dx, $y, $z + $dz, VanillaBlocks::DIRT());
				$this->trunk($x + $dx, $y, $z + $dz, $dx === 0 && $dz === 0 ? $height : $height - 1);
			}
		}
		$round = fn(int $radius) : \Closure => fn(int $ax, int $az) : bool => $ax + $az >= 7 || $ax * $ax + $az * $az > $radius * $radius;
		for($by = $height - 2 - $this->r->nextBoundedInt(4); $by > $height / 2; $by -= 2 + $this->r->nextBoundedInt(4)){
			$angle = $this->r->nextFloat() * 2 * M_PI;
			$bx = $x;
			$bz = $z;
			for($i = 0; $i < 5; ++$i){
				$bx = $x + (int) floor(1.5 + cos($angle) * $i);
				$bz = $z + (int) floor(1.5 + sin($angle) * $i);
				$this->putLog($bx, $y + 1 + $by - 3 + intdiv($i, 2), $bz);
			}
			for($layer = 0, $layers = 1 + $this->r->nextBoundedInt(2); $layer <= $layers; ++$layer){
				$this->layer($bx, $y + 1 + $by - $layer, $bz, 1 + $layer, false, $round(1 + $layer));
			}
		}
		for($layer = 0; $layer <= 2; ++$layer){
			$this->layer($x, $y + $height + 1 - $layer, $z, 3 + $layer, true, $round(3 + $layer));
		}
		$this->trunkVines($x, $y, $z, $height - 1, 2);
		$this->crownVines(4);
		return true;
	}

	//---------------------------------------------------------------- cherry

	/** Trunk with one to three bent arms below wide pink clouds. */
	public function cherry(int $x, int $y, int $z) : bool{
		$height = 7 + $this->r->nextBoundedInt(2);
		if(!$this->hasRoom($x, $y, $z, $height, 1, 1)){
			return false;
		}
		$this->w->setBlock($x, $y, $z, VanillaBlocks::DIRT());
		$first = $height - 1 - 3 - $this->r->nextBoundedInt(2);
		$second = $height - 1 - 3 - $this->r->nextBoundedInt(2);
		if($second >= $first){
			++$second;
		}
		$arms = 1 + $this->r->nextBoundedInt(3);
		$length = match($arms){
			3 => $height,
			2 => max($first, $second) + 1,
			default => $first + 1,
		};
		$this->trunk($x, $y, $z, $length);
		$tops = [];
		if($arms === 3){
			$tops[] = [$x, $y + 1 + $length, $z];
		}
		$face = Facing::HORIZONTAL[$this->r->nextBoundedInt(4)];
		$tops[] = $this->cherryArm($x, $y + 1, $z, $face, $first, $first < $length - 1, $height);
		if($arms >= 2){
			$tops[] = $this->cherryArm($x, $y + 1, $z, Facing::opposite($face), $second, $second < $length - 1, $height);
		}
		$edge = fn(int $radius) : \Closure => fn(int $ax, int $az) : bool => $radius > 2
			? ($ax === $radius && $az === $radius) || ($ax + $az > $radius * 2 - 2 && $this->r->nextBoundedInt(4) === 0)
			: $ax === $radius && $az === $radius && $this->r->nextBoundedInt(4) === 0;
		foreach($tops as [$tx, $ty, $tz]){
			$this->layer($tx, $ty + 2, $tz, 1, false, $edge(1));
			$this->layer($tx, $ty + 1, $tz, 2, false, $edge(2));
			$this->layer($tx, $ty, $tz, 3, false, $edge(3));
			$this->layer($tx, $ty - 1, $tz, 3, false, fn(int $ax, int $az) : bool => (($ax === 3 || $az === 3) && $this->r->nextBoundedInt(4) === 0) || $edge(3)($ax, $az));
			$this->layer($tx, $ty - 2, $tz, 2, false, $edge(2));
			//single leaves hanging from the rim
			for($side = -3; $side <= 3; ++$side){
				foreach([[$side, -3], [$side, 3], [-3, $side], [3, $side]] as [$dx, $dz]){
					if($this->r->nextBoundedInt(6) === 0 && isset($this->crown[($tx + $dx) . ":" . ($ty - 1) . ":" . ($tz + $dz)])){
						$this->putLeaf($tx + $dx, $ty - 2, $tz + $dz);
						if($this->r->nextBoundedInt(3) === 0){
							$this->putLeaf($tx + $dx, $ty - 3, $tz + $dz);
						}
					}
				}
			}
		}
		return true;
	}

	/** @return array{int, int, int} place above the end of the arm */
	private function cherryArm(int $x, int $y, int $z, int $face, int $start, bool $trunkGoesOn, int $height) : array{
		[$ox, , $oz] = Facing::OFFSET[$face];
		$end = $height - 1 - $this->r->nextBoundedInt(2);
		$far = $trunkGoesOn || $end < $start;
		$reach = 2 + $this->r->nextBoundedInt(3) + ($far ? 1 : 0);
		$axis = $ox !== 0 ? Axis::X : Axis::Z;
		$out = 0;
		$up = $start;
		for($i = $far ? 2 : 1; $i > 0; --$i){
			++$out;
			$this->putLog($x + $ox * $out, $y + $up, $z + $oz * $out, $axis);
		}
		while(($left = abs($end - $up) + $reach - $out) > 0){
			if($this->r->nextFloat() < abs($end - $up) / $left){
				$up += $end > $up ? 1 : -1;
				$this->putLog($x + $ox * $out, $y + $up, $z + $oz * $out);
			}else{
				++$out;
				$this->putLog($x + $ox * $out, $y + $up, $z + $oz * $out, $axis);
			}
		}
		return [$x + $ox * $reach, $y + $end + 1, $z + $oz * $reach];
	}

	//---------------------------------------------------------------- fallen tree

	/** Stump with its trunk lying next to it. */
	public function fallen(int $x, int $y, int $z, int $length) : bool{
		$face = Facing::HORIZONTAL[$this->r->nextBoundedInt(4)];
		[$ox, , $oz] = Facing::OFFSET[$face];
		$start = 2 + $this->r->nextBoundedInt(2);
		$supported = 0;
		for($i = 0; $i < $length; ++$i){
			$lx = $x + $ox * ($start + $i);
			$lz = $z + $oz * ($start + $i);
			$block = $this->w->getBlock($lx, $y + 1, $lz);
			if(!$block->canBeReplaced() || $block instanceof \pocketmine\block\Liquid){
				return false;
			}
			$below = $this->w->getBlock($lx, $y, $lz);
			if($below->isSolid() && !self::isLeaves($below)){
				++$supported;
			}
		}
		if($supported < $length - 1){
			return false;
		}
		$this->putLog($x, $y + 1, $z);
		for($i = 0; $i < $length; ++$i){
			$this->putLog($x + $ox * ($start + $i), $y + 1, $z + $oz * ($start + $i), $ox !== 0 ? Axis::X : Axis::Z);
			//a plant cut in half would float
			$over = $this->w->getBlock($x + $ox * ($start + $i), $y + 2, $z + $oz * ($start + $i));
			if($over instanceof \pocketmine\block\DoublePlant){
				$this->w->setBlock($x + $ox * ($start + $i), $y + 2, $z + $oz * ($start + $i), VanillaBlocks::AIR());
			}
		}
		return true;
	}

	//---------------------------------------------------------------- huge mushrooms

	/** Huge mushroom: the stem ends below the cap, the outside of the cap shows skin and the inside pores. */
	public static function mushroom(BlockWriter $w, int $x, int $y, int $z, Random $r, bool $red) : bool{
		$height = 4 + $r->nextBoundedInt(3);
		if($r->nextBoundedInt(12) === 0){
			$height *= 2;
		}
		$radius = $red ? 2 : 3;
		$top = $y + $height + 1;
		if($top + 1 >= Overworld::MAX_Y){
			return false;
		}
		//needs open space: never inside the crown of a tree
		for($yy = $y + 1; $yy <= $top + 1; ++$yy){
			$size = $yy >= $top - ($red ? 3 : 1) ? $radius : 0;
			for($dx = -$size; $dx <= $size; ++$dx){
				for($dz = -$size; $dz <= $size; ++$dz){
					$block = $w->getBlock($x + $dx, $yy, $z + $dz);
					if(!$block->canBeReplaced() || $block instanceof \pocketmine\block\Liquid){
						return false;
					}
				}
			}
		}
		for($yy = $y + 1; $yy < $top; ++$yy){
			$w->setBlock($x, $yy, $z, VanillaBlocks::MUSHROOM_STEM());
		}
		$cap = $red ? VanillaBlocks::RED_MUSHROOM_BLOCK() : VanillaBlocks::BROWN_MUSHROOM_BLOCK();
		for($yy = $red ? $top - 3 : $top; $yy <= $top; ++$yy){
			$size = $red && $yy === $top ? 1 : $radius;
			for($dx = -$size; $dx <= $size; ++$dx){
				for($dz = -$size; $dz <= $size; ++$dz){
					$edgeX = abs($dx) === $size;
					$edgeZ = abs($dz) === $size;
					if($red && $yy < $top ? $edgeX === $edgeZ : !$red && $edgeX && $edgeZ){
						continue;
					}
					//blocks next to a missing corner show two sides
					$rounded = !$red || $yy < $top;
					$west = $dx === -$size || ($rounded && $edgeZ && $dx === 1 - $size);
					$east = $dx === $size || ($rounded && $edgeZ && $dx === $size - 1);
					$north = $dz === -$size || ($rounded && $edgeX && $dz === 1 - $size);
					$south = $dz === $size || ($rounded && $edgeX && $dz === $size - 1);
					$w->setBlock($x + $dx, $yy, $z + $dz, (clone $cap)->setMushroomBlockType(self::capType($north, $south, $west, $east)));
				}
			}
		}
		return true;
	}

	private static function capType(bool $north, bool $south, bool $west, bool $east) : MushroomBlockType{
		return match(true){
			$north && $west => MushroomBlockType::CAP_NORTHWEST,
			$north && $east => MushroomBlockType::CAP_NORTHEAST,
			$south && $west => MushroomBlockType::CAP_SOUTHWEST,
			$south && $east => MushroomBlockType::CAP_SOUTHEAST,
			$north => MushroomBlockType::CAP_NORTH,
			$south => MushroomBlockType::CAP_SOUTH,
			$west => MushroomBlockType::CAP_WEST,
			$east => MushroomBlockType::CAP_EAST,
			default => MushroomBlockType::CAP_MIDDLE,
		};
	}

	/** Whether a huge mushroom stands where the crown of a tree of this height would grow. */
	public static function mushroomNear(BlockWriter $w, int $x, int $y, int $z, int $height = 9) : bool{
		for($yy = $y + 4; $yy <= $y + $height; ++$yy){
			for($dx = -3; $dx <= 4; ++$dx){
				for($dz = -3; $dz <= 4; ++$dz){
					$block = $w->getBlock($x + $dx, $yy, $z + $dz);
					if($block instanceof RedMushroomBlock || $block instanceof MushroomStem){
						return true;
					}
				}
			}
		}
		return false;
	}
}
