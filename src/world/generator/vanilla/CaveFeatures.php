<?php

/*
 * BetterPMMP - sulfur caves and ice caves
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\GenericBedrockBlock;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\structure\JavaTemplate;
use pocketmine\world\generator\vanilla\structure\StructureStart;
use pocketmine\world\generator\vanilla\structure\TemplateStructure;
use pocketmine\world\generator\vanilla\structure\VanillaTemplates;
use function abs;
use function cos;
use function count;
use function floor;
use function max;
use function min;
use function round;
use function sin;
use const M_PI;

/**
 * What grows in sulfur caves (spikes, pools with potent sulfur) and ice caves (icicles, ice crystals, snow, crevasses),
 * and the sulfur springs on the surface above sulfur caves.
 */
final class CaveFeatures{
	/** One chunk in this many above sulfur caves has a spring */
	private const SPRING_CHANCE = 24;
	/** Mojang's springs with their weights */
	private const SPRINGS = [
		"small_1" => 10, "small_2" => 10, "small_3" => 10, "small_4" => 10, "medium_1" => 6, "medium_2" => 6, "medium_3" => 6,
		"large_1" => 2, "large_2" => 2, "extra_large_1" => 1,
	];

	private int $air;
	private int $water;
	/** @var array<int, true> */
	private array $rock = [];
	/** @var array<int, true> what a pool or a crevasse may be cut into */
	private array $ground = [];
	private ?GenericBedrockBlock $spike;
	private ?GenericBedrockBlock $icicle;
	private ?GenericBedrockBlock $crystal;

	public function __construct(){
		$this->air = VanillaBlocks::AIR()->getStateId();
		$this->water = VanillaBlocks::WATER()->getStateId();
		foreach([VanillaBlocks::SULFUR(), VanillaBlocks::CINNABAR(), VanillaBlocks::PACKED_ICE(), VanillaBlocks::CALCITE()] as $block){
			$this->rock[$block->getStateId()] = true;
		}
		$this->ground = $this->rock;
		foreach([VanillaBlocks::STONE(), VanillaBlocks::DEEPSLATE(), VanillaBlocks::TUFF(), VanillaBlocks::GRANITE(), VanillaBlocks::DIORITE(), VanillaBlocks::ANDESITE(), VanillaBlocks::SNOW()] as $block){
			$this->ground[$block->getStateId()] = true;
		}
		$this->spike = ExtraVanillaBlocks::get("minecraft:sulfur_spike");
		$this->icicle = ExtraVanillaBlocks::get("minecraft:icicle");
		$this->crystal = ExtraVanillaBlocks::get("minecraft:ice_crystal");
	}

	public function isRock(int $state) : bool{ return isset($this->rock[$state]); }

	private static function roll(int $x, int $y, int $z, int $salt) : int{
		$h = ($x * 73428767) ^ ($y * 912931) ^ ($z * 42317861) ^ ($salt * 83492791);
		$h = ($h ^ (($h >> 13) & 0x7ffff)) * 1274126177;
		return ($h >> 16) & 0x7fffffff;
	}

	/** Pieces from the wall to the tip. */
	private function chain(BlockWriter $w, GenericBedrockBlock $block, int $x, int $y, int $z, int $length, bool $hanging) : void{
		$dir = $hanging ? -1 : 1;
		$room = 0;
		while($room < $length && $w->get($x, $y + $dir * $room, $z) === $this->air){
			++$room;
		}
		if($room < $length || $w->get($x, $y + $dir * $room, $z) !== $this->air){
			--$room; //never touches the other side
		}
		for($i = 0; $i < $room; ++$i){
			$thickness = match($room - $i){
				1 => "tip",
				2 => "frustum",
				default => $i === 0 ? "base" : "middle"
			};
			$w->setBlock($x, $y + $dir * $i, $z, $block->withProperties(["dripstone_thickness" => $thickness, "hanging" => $hanging ? 1 : 0]));
		}
	}

	/** The air at (x, y, z) has rock below. */
	public function floor(BlockWriter $w, int $x, int $y, int $z, int $biome) : void{
		$roll = self::roll($x, $y, $z, 1) % 100;
		if($biome === B::SULFUR_CAVES){
			//spikes stand in groups
			if($this->spike !== null && self::roll($x >> 2, $y >> 3, $z >> 2, 2) % 5 === 0 && $roll < 45 && $w->get($x, $y - 1, $z) === VanillaBlocks::SULFUR()->getStateId()){
				$this->chain($w, $this->spike, $x, $y, $z, 1 + self::roll($x, $y, $z, 3) % 3, false);
			}
			return;
		}
		$snowy = self::roll($x >> 3, $y >> 3, $z >> 3, 4) % 3 === 0;
		if($snowy && $roll < 80){
			$w->set($x, $y - 1, $z, VanillaBlocks::SNOW()->getStateId());
			if($roll < 30){
				$w->setBlock($x, $y, $z, VanillaBlocks::SNOW_LAYER());
			}
		}elseif($this->crystal !== null && $roll < 5){
			$w->setBlock($x, $y, $z, $this->crystal->withProperties(["minecraft:block_face" => "up"]));
		}
	}

	/** The air at (x, y, z) has rock above. */
	public function ceiling(BlockWriter $w, int $x, int $y, int $z, int $biome) : void{
		$roll = self::roll($x, $y, $z, 5) % 100;
		if($biome === B::SULFUR_CAVES){
			if($this->spike !== null && self::roll($x >> 2, $y >> 3, $z >> 2, 6) % 6 === 0 && $roll < 35){
				$this->chain($w, $this->spike, $x, $y, $z, 1 + self::roll($x, $y, $z, 7) % 3, true);
			}
		}elseif($this->icicle !== null && $roll < (self::roll($x >> 2, $y >> 3, $z >> 2, 8) % 3 === 0 ? 40 : 4)){
			$this->chain($w, $this->icicle, $x, $y, $z, 1 + self::roll($x, $y, $z, 9) % 5, true);
		}
	}

	/** @param StructureStart[] $starts structures overlapping this chunk */
	public function populate(BlockWriter $w, int $baseX, int $baseZ, Random $r, array $starts) : void{
		$x = $baseX + 8;
		$z = $baseZ + 8;
		$top = $w->highest($x, $z);
		if($top === null){
			return;
		}
		$under = $w->getBiome($x, min(20, $top - 32), $z);
		if($under !== B::SULFUR_CAVES && $under !== B::ICE_CAVES){
			return;
		}
		for($i = 0; $i < 3; ++$i){
			$fx = $baseX + $r->nextBoundedInt(16);
			$fz = $baseZ + $r->nextBoundedInt(16);
			$floor = $this->findFloor($w, $fx, $fz, $under, $top - 32, $r);
			if($floor !== null){
				$under === B::SULFUR_CAVES ? $this->pool($w, $fx, $floor, $fz, $r) : $this->crevasse($w, $fx, $floor, $fz, $r);
			}
		}
		if($under === B::SULFUR_CAVES && $r->nextBoundedInt(self::SPRING_CHANCE) === 0){
			foreach($starts as $start){
				if($start->surface && $start->coversColumn($x, $z, 10)){
					return;
				}
			}
			$this->spring($w, $x, $z, $r);
		}
	}

	/** A random cave floor of the biome in this column: the topmost block of the ground. */
	private function findFloor(BlockWriter $w, int $x, int $z, int $biome, int $limit, Random $r) : ?int{
		$found = [];
		for($y = Overworld::MIN_Y + 14; $y < $limit; ++$y){
			if(isset($this->ground[$w->get($x, $y, $z)]) && $this->isOpen($w, $x, $y + 1, $z) && $this->isOpen($w, $x, $y + 3, $z) && $w->getBiome($x, $y, $z) === $biome){
				$found[] = $y;
			}
		}
		return $found === [] ? null : $found[$r->nextBoundedInt(count($found))];
	}

	/** Air or something small that grows there. */
	private function isOpen(BlockWriter $w, int $x, int $y, int $z) : bool{
		$id = $w->get($x, $y, $z);
		return $id === $this->air || ($id !== $this->water && !isset($this->ground[$id]) && $w->getBlock($x, $y, $z)->canBeReplaced());
	}

	private function isGround(BlockWriter $w, int $x, int $y, int $z) : bool{ return isset($this->ground[$w->get($x, $y, $z)]); }

	/** Liquid only goes where nothing lets it out. */
	private function canFill(BlockWriter $w, int $x, int $y, int $z) : bool{
		if(!$this->isGround($w, $x, $y, $z) || !$this->isGround($w, $x, $y - 1, $z)){
			return false;
		}
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			if(!$this->isGround($w, $x + $ox, $y, $z + $oz) && $w->get($x + $ox, $y, $z + $oz) !== $this->water){
				return false;
			}
		}
		return true;
	}

	/** Clears what stands on a block that turns into water. */
	private function clearAbove(BlockWriter $w, int $x, int $y, int $z) : void{
		for($up = 1; $up <= 3 && $w->get($x, $y + $up, $z) !== $this->air && !$this->isGround($w, $x, $y + $up, $z) && $w->get($x, $y + $up, $z) !== $this->water; ++$up){
			$w->set($x, $y + $up, $z, $this->air);
		}
	}

	/** Shallow pool with potent sulfur on its bottom: gas rises from it. */
	public function pool(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		$radius = 2 + $r->nextBoundedInt(3);
		$places = [];
		for($dx = -$radius; $dx <= $radius; ++$dx){
			for($dz = -$radius; $dz <= $radius; ++$dz){
				if($dx * $dx + $dz * $dz <= $radius * $radius + 1 && $this->canFill($w, $x + $dx, $y, $z + $dz) && $this->isOpen($w, $x + $dx, $y + 1, $z + $dz)){
					$places[] = [$x + $dx, $z + $dz];
				}
			}
		}
		if(count($places) < 5){
			return false;
		}
		$potent = VanillaBlocks::POTENT_SULFUR();
		foreach($places as $i => [$px, $pz]){
			$this->clearAbove($w, $px, $y, $pz);
			$w->set($px, $y, $pz, $this->water);
			if($i === 0 || $r->nextBoundedInt(6) === 0){
				$w->setBlock($px, $y - 1, $pz, $potent);
			}
		}
		return true;
	}

	/** Winding crack full of water under a lid of thin ice. */
	public function crevasse(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
		$angle = $r->nextFloat() * 2 * M_PI;
		$length = 4 + $r->nextBoundedInt(13);
		$width = 1 + $r->nextBoundedInt(2);
		$depth = 6 + $r->nextBoundedInt(5);
		$places = [];
		$px = $x - cos($angle) * $length / 2;
		$pz = $z - sin($angle) * $length / 2;
		for($i = 0; $i <= $length; ++$i){
			$taper = max(0, (int) round($width * (1 - abs(2 * $i / $length - 1) ** 2)));
			for($dx = -$taper; $dx <= $taper; ++$dx){
				for($dz = -$taper; $dz <= $taper; ++$dz){
					$cx = (int) floor($px) + $dx;
					$cz = (int) floor($pz) + $dz;
					for($cy = $y + 2; $cy >= $y - 2; --$cy){
						if($dx * $dx + $dz * $dz <= $taper * $taper && $this->isGround($w, $cx, $cy, $cz) && $this->isOpen($w, $cx, $cy + 1, $cz)){
							$places["$cx:$cz"] = [$cx, $cy, $cz];
							break;
						}
					}
				}
			}
			$px += cos($angle);
			$pz += sin($angle);
			$angle += ($r->nextFloat() - 0.5) * 0.8;
		}
		if(count($places) < 8){
			return false;
		}
		$ice = VanillaBlocks::ICE()->getStateId();
		foreach($places as [$cx, $cy, $cz]){
			$filled = 0;
			while($filled < $depth && $cy - 1 - $filled > Overworld::MIN_Y + 6 && $this->canFill($w, $cx, $cy - 1 - $filled, $cz)){
				$w->set($cx, $cy - 1 - $filled, $cz, $this->water);
				++$filled;
			}
			if($filled > 0){
				$this->clearAbove($w, $cx, $cy, $cz);
				$w->set($cx, $cy, $cz, $ice);
			}
		}
		return true;
	}

	/** Pond with a geyser on the surface: Mojang's own if the templates are there, else ours. */
	public function spring(BlockWriter $w, int $x, int $z, Random $r) : bool{
		$y = $w->highest($x, $z);
		if($y === null || !$w->getBlock($x, $y, $z)->isSolid()){
			return false;
		}
		foreach([[-5, -5], [5, -5], [-5, 5], [5, 5]] as [$dx, $dz]){
			$other = $w->highest($x + $dx, $z + $dz);
			if($other === null || abs($other - $y) > 2 || $w->get($x + $dx, $other, $z + $dz) === $this->water){
				return false;
			}
			$y = min($y, $other);
		}
		if(VanillaTemplates::available()){
			$roll = $r->nextBoundedInt(63);
			foreach(self::SPRINGS as $size => $weight){
				if(($roll -= $weight) < 0){
					$name = "spring/sulfur_spring_" . $size;
					$level = null;
					foreach(JavaTemplate::get($name)?->blocks ?? [] as [, $by, , $block]){
						if($block === "water"){
							$level = max($level ?? $by, $by);
						}
					}
					if($level !== null && TemplateStructure::stamp($w, $r, $name, $x, $y - $level, $z, $r->nextBoundedInt(4))){
						return true;
					}
					break;
				}
			}
		}
		$radius = 2 + $r->nextBoundedInt(3);
		$rim = [VanillaBlocks::SULFUR()->getStateId(), VanillaBlocks::CINNABAR()->getStateId(), VanillaBlocks::TUFF()->getStateId(), VanillaBlocks::GRANITE()->getStateId()];
		for($dx = -$radius - 2; $dx <= $radius + 2; ++$dx){
			for($dz = -$radius - 2; $dz <= $radius + 2; ++$dz){
				$distance = $dx * $dx + $dz * $dz;
				if($distance > ($radius + 1.8) ** 2){
					continue;
				}
				for($dy = -4; $dy <= 0; ++$dy){
					$w->set($x + $dx, $y + $dy, $z + $dz, $rim[$r->nextBoundedInt(4)]);
				}
				for($dy = 1; $dy <= 4; ++$dy){
					$w->set($x + $dx, $y + $dy, $z + $dz, $this->air);
				}
				if($distance <= $radius * $radius){
					$w->set($x + $dx, $y, $z + $dz, $this->water);
					if($distance <= 2){
						$w->set($x + $dx, $y - 1, $z + $dz, $this->water);
					}
				}elseif($this->spike !== null && $r->nextBoundedInt(6) === 0){
					$this->chain($w, $this->spike, $x + $dx, $y + 1, $z + $dz, 1 + $r->nextBoundedInt(2), false);
				}
			}
		}
		$w->setBlock($x, $y - 2, $z, VanillaBlocks::POTENT_SULFUR());
		$w->set($x, $y - 3, $z, VanillaBlocks::MAGMA()->getStateId());
		return true;
	}
}
