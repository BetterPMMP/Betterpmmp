<?php

/*
 * BetterPMMP - vanilla-style End generator.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\Block;
use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\generator\Generator;
use pocketmine\world\generator\vanilla\structure\EndCity;
use pocketmine\world\generator\vanilla\structure\StructureContext;
use pocketmine\world\generator\vanilla\structure\StructureManager;
use pocketmine\world\EndDragonFight;
use function abs;
use function ceil;
use function count;
use function floor;
use function cos;
use function max;
use function min;
use function sin;
use function sqrt;
use const M_PI;

/**
 * End generator modelled on vanilla:
 *  - island shape from vanilla's end island density (main island of about
 *    100 blocks radius, void ring, outer islands beyond 1024 blocks)
 *  - ten obsidian spikes at radius 42 (heights 76..103, two caged)
 *  - unactivated exit portal (bedrock) at the centre, obsidian arrival
 *    platform at (100, 48, 0)
 *  - chorus plants on the outer islands and end cities (with end ships)
 */
class VanillaEnd extends Generator{

	private EndIslandNoise $islandNoise;
	private BlendedNoise $terrain;
	private StructureManager $structures;
	private int $endStone;
	private int $air;

	public function __construct(int $seed, string $preset){
		parent::__construct($seed, $preset);
		$r = new Random($seed ^ 0x456E6421);
		$this->islandNoise = new EndIslandNoise($seed);
		$this->terrain = new BlendedNoise($r, 0.25, 0.25, 80, 160, 4);
		$this->endStone = VanillaBlocks::END_STONE()->getStateId();
		$this->air = VanillaBlocks::AIR()->getStateId();
		$ctx = new StructureContext($seed, fn(int $x, int $y, int $z) : int => B::THE_END, fn(int $x, int $z) : int => $this->surfaceHeight($x, $z) ?? 0);
		$this->structures = new StructureManager($ctx, [new EndCity()]);
	}

	public function getStructureManager() : StructureManager{
		return $this->structures;
	}

	/** @var array<string, list<array{float, float, int}>> */
	private array $islandCache = [];

	/**
	 * Outer island centres (in 8-block units) that can influence a chunk:
	 * vanilla places one on every 16-block cell beyond 1024 blocks where the
	 * island noise is below -0.9, with a size factor derived from its position.
	 * @return list<array{float, float, int}>
	 */
	private function islandsNear(int $chunkX, int $chunkZ) : array{
		$key = $chunkX . ":" . $chunkZ;
		if(isset($this->islandCache[$key])){
			return $this->islandCache[$key];
		}
		if(count($this->islandCache) > 256){
			$this->islandCache = [];
		}
		$list = [];
		if($chunkX * $chunkX + $chunkZ * $chunkZ > 2500){ //closer than ~800 blocks no outer island can reach
			for($o = $chunkX - 12; $o <= $chunkX + 12; ++$o){
				for($p = $chunkZ - 12; $p <= $chunkZ + 12; ++$p){
					if($o * $o + $p * $p > 4096 && $this->islandNoise->get($o, $p) < -0.9){
						$list[] = [$o * 2.0, $p * 2.0, (abs($o) * 3439 + abs($p) * 147) % 13 + 9];
					}
				}
			}
		}
		return $this->islandCache[$key] = $list;
	}

	/**
	 * Vanilla end island density: positive inside an island (main island
	 * around the origin plus outer islands).
	 */
	public function islandValue(float $x, float $z) : float{
		$cx = $x / 8;
		$cz = $z / 8;
		$f = max(-100.0, min(80.0, 100.0 - sqrt($cx * $cx + $cz * $cz) * 8.0));
		foreach($this->islandsNear(((int) floor($x)) >> 4, ((int) floor($z)) >> 4) as [$ix, $iz, $g]){
			$h = $cx - $ix;
			$q = $cz - $iz;
			$f = max($f, min(80.0, 100.0 - sqrt($h * $h + $q * $q) * $g));
		}
		return $f;
	}

	private const CELLS_Y = 32;
	private const CELL_Y = 4;

	/** @var array<string, list<float>> */
	private array $columnCache = [];

	/**
	 * Vanilla end density of one 8x8 corner, every 4 blocks from y 0 to 128.
	 * @return list<float>
	 */
	private function column(int $gx, int $gz) : array{
		$key = $gx . ":" . $gz;
		if(isset($this->columnCache[$key])){
			return $this->columnCache[$key];
		}
		if(count($this->columnCache) > 1024){
			$this->columnCache = [];
		}
		$x = $gx * 8;
		$z = $gz * 8;
		$island = ($this->islandValue($x, $z) - 8) / 128;
		$column = [];
		for($i = 0; $i <= self::CELLS_Y; ++$i){
			$y = $i * self::CELL_Y;
			if($island < -0.6 || $y < 4 || $y > 76){
				$column[] = -0.234375; //void: the noise cannot lift it above zero
				continue;
			}
			$d = $island + $this->terrain->get($x, $y, $z);
			if($y > 56){
				$d = -23.4375 + (1 - ($y - 56) / 256) * ($d + 23.4375);
			}
			if($y < 32){
				$d = -0.234375 + ($y - 4) / 28 * ($d + 0.234375);
			}
			$column[] = $d;
		}
		return $this->columnCache[$key] = $column;
	}

	/** Surface height of the island at a column, or null over the void. */
	public function surfaceHeight(int $x, int $z) : ?int{
		$gx = $x >> 3;
		$gz = $z >> 3;
		$fx = ($x & 7) / 8;
		$fz = ($z & 7) / 8;
		$c00 = $this->column($gx, $gz);
		$c10 = $this->column($gx + 1, $gz);
		$c01 = $this->column($gx, $gz + 1);
		$c11 = $this->column($gx + 1, $gz + 1);
		$above = 0.0;
		for($i = self::CELLS_Y; $i >= 0; --$i){
			$a = $c00[$i] + ($c10[$i] - $c00[$i]) * $fx;
			$b = $c01[$i] + ($c11[$i] - $c01[$i]) * $fx;
			$d = $a + ($b - $a) * $fz;
			if($d > 0){
				for($l = self::CELL_Y - 1; $l > 0; --$l){
					if($d + ($above - $d) * $l / self::CELL_Y > 0){
						break;
					}
				}
				return $i * self::CELL_Y + $l;
			}
			$above = $d;
		}
		return null;
	}

	/**
	 * Vanilla spikes: [x, z, height above 65, caged, radius]. Top obsidian is
	 * at y 65 + height; the crystal sits one block above.
	 * @return list<array{int, int, int, bool, int}>
	 */
	public static function getPillars() : array{
		static $pillars = null;
		if($pillars !== null){
			return $pillars;
		}
		//vanilla shuffles the size index per world; use a fixed shuffle so the
		//dragon fight code can find the crystals without knowing the seed
		$order = [6, 2, 9, 0, 4, 7, 1, 8, 3, 5];
		$pillars = [];
		for($i = 0; $i < 10; ++$i){
			$angle = 2 * M_PI * (-$i) / 10 + M_PI;
			$x = (int) floor(42 * cos($angle));
			$z = (int) floor(42 * sin($angle));
			$size = $order[$i];
			$top = 76 + $size * 3;
			$pillars[] = [$x, $z, $top - 65, $size === 1 || $size === 2, 2 + intdiv($size, 3)];
		}
		return $pillars;
	}

	public function generateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$chunk = new Chunk([], false);
		$biomes = new PalettedBlockArray(B::THE_END);
		foreach($chunk->getSubChunks() as $y => $_){
			$chunk->setSubChunk($y, new SubChunk($this->air, [], clone $biomes));
		}
		$baseX = $chunkX << 4;
		$baseZ = $chunkZ << 4;
		//islands: vanilla density, interpolated in cells of 8x4x8 blocks
		for($cx = 0; $cx < 2; ++$cx){
			for($cz = 0; $cz < 2; ++$cz){
				$gx = ($chunkX << 1) + $cx;
				$gz = ($chunkZ << 1) + $cz;
				$c00 = $this->column($gx, $gz);
				$c10 = $this->column($gx + 1, $gz);
				$c01 = $this->column($gx, $gz + 1);
				$c11 = $this->column($gx + 1, $gz + 1);
				for($i = 0; $i < self::CELLS_Y; ++$i){
					if(max($c00[$i], $c10[$i], $c01[$i], $c11[$i], $c00[$i + 1], $c10[$i + 1], $c01[$i + 1], $c11[$i + 1]) <= 0){
						continue;
					}
					for($l = 0; $l < self::CELL_Y; ++$l){
						$f = $l / self::CELL_Y;
						$y = $i * self::CELL_Y + $l;
						$a = $c00[$i] + ($c00[$i + 1] - $c00[$i]) * $f;
						$b = $c10[$i] + ($c10[$i + 1] - $c10[$i]) * $f;
						$c = $c01[$i] + ($c01[$i + 1] - $c01[$i]) * $f;
						$d = $c11[$i] + ($c11[$i + 1] - $c11[$i]) * $f;
						for($x = 0; $x < 8; ++$x){
							$n = $a + ($b - $a) * $x / 8;
							$m = $c + ($d - $c) * $x / 8;
							for($z = 0; $z < 8; ++$z){
								if($n + ($m - $n) * $z / 8 > 0){
									$chunk->setBlockStateId(($cx << 3) + $x, $y, ($cz << 3) + $z, $this->endStone);
								}
							}
						}
					}
				}
			}
		}
		//spikes
		$obsidian = VanillaBlocks::OBSIDIAN()->getStateId();
		$bars = VanillaBlocks::IRON_BARS()->getStateId();
		$bedrock = VanillaBlocks::BEDROCK()->getStateId();
		foreach(self::getPillars() as [$px, $pz, $height, $caged, $radius]){
			if($px + $radius + 2 < $baseX || $px - $radius - 2 > $baseX + 15 || $pz + $radius + 2 < $baseZ || $pz - $radius - 2 > $baseZ + 15){
				continue;
			}
			$top = 65 + $height;
			for($x = 0; $x < 16; ++$x){
				for($z = 0; $z < 16; ++$z){
					$dx = $baseX + $x - $px;
					$dz = $baseZ + $z - $pz;
					if($dx * $dx + $dz * $dz <= $radius * $radius + 1){
						for($y = 0; $y < $top; ++$y){
							$chunk->setBlockStateId($x, $y, $z, $obsidian);
						}
						if($dx === 0 && $dz === 0){ //the crystal stands on bedrock, in a fire
							$chunk->setBlockStateId($x, $top, $z, $bedrock);
							$chunk->setBlockStateId($x, $top + 1, $z, VanillaBlocks::FIRE()->getStateId());
						}
					}
					if($caged && abs($dx) <= 2 && abs($dz) <= 2){
						for($y = $top; $y <= $top + 3; ++$y){
							if(abs($dx) === 2 || abs($dz) === 2 || $y === $top + 3){
								$chunk->setBlockStateId($x, $y, $z, $bars);
							}
						}
					}
				}
			}
		}
		//exit portal frame (activated by the dragon fight code at y 64/65)
		if($chunkX >= -1 && $chunkX <= 0 && $chunkZ >= -1 && $chunkZ <= 0){
			for($dx = -3; $dx <= 3; ++$dx){
				for($dz = -3; $dz <= 3; ++$dz){
					$wx = $dx;
					$wz = $dz;
					if(($wx >> 4) !== $chunkX || ($wz >> 4) !== $chunkZ){
						continue;
					}
					$d = $dx * $dx + $dz * $dz;
					if($d > 10){
						continue;
					}
					for($y = 63; $y > 0 && $chunk->getBlockStateId($wx & 15, $y, $wz & 15) === $this->air; --$y){
						$chunk->setBlockStateId($wx & 15, $y, $wz & 15, $this->endStone);
					}
					$chunk->setBlockStateId($wx & 15, 64, $wz & 15, $d > 5 ? $this->endStone : $bedrock);
					if($d > 5){
						$chunk->setBlockStateId($wx & 15, 65, $wz & 15, $bedrock);
					}
					for($y = $d > 5 ? 66 : 65; $y <= 80; ++$y){
						$chunk->setBlockStateId($wx & 15, $y, $wz & 15, $this->air);
					}
					if($dx === 0 && $dz === 0){
						for($y = 65; $y <= 68; ++$y){
							$chunk->setBlockStateId(0, $y, 0, $bedrock);
						}
					}
				}
			}
		}
		$world->setChunk($chunkX, $chunkZ, $chunk);
	}

	public function populateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$w = new BlockWriter($world);
		$baseX = $chunkX << 4;
		$baseZ = $chunkZ << 4;
		$r = new Random($this->seed ^ ($chunkX * 0x2F1B3C4D) ^ ($chunkZ * 0x5A6B7C8D));
		//torches on the exit portal pillar
		if($chunkX === 0 && $chunkZ === 0){
			foreach(Facing::HORIZONTAL as $face){
				[$ox, , $oz] = Facing::OFFSET[$face];
				$w->setBlock($ox, 67, $oz, VanillaBlocks::TORCH()->setFacing($face));
			}
		}
		//obsidian arrival platform (vanilla: 5x5 at x=100, y=48, z=0)
		if($baseX <= 102 && $baseX + 15 >= 98 && $baseZ <= 2 && $baseZ + 15 >= -2){
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					$w->setBlock(100 + $dx, 48, $dz, VanillaBlocks::OBSIDIAN());
					for($y = 49; $y <= 51; ++$y){
						$w->setBlock(100 + $dx, $y, $dz, VanillaBlocks::AIR());
					}
				}
			}
		}
		$this->structures->populate($w, $chunkX, $chunkZ);
		//outer islands: chorus plants and the odd return gateway on the highlands, tiny islands in the void between
		if($chunkX * $chunkX + $chunkZ * $chunkZ > 4096){
			$value = $this->islandValue($baseX + 8, $baseZ + 8);
			if($value > 40){
				for($i = 0, $n = $r->nextBoundedInt(5); $i < $n; ++$i){
					$x = $baseX + $r->nextBoundedInt(16);
					$z = $baseZ + $r->nextBoundedInt(16);
					$y = $w->highest($x, $z);
					if($y !== null && $w->get($x, $y, $z) === $this->endStone && $w->get($x, $y + 1, $z) === $this->air){
						$w->setBlock($x, $y + 1, $z, VanillaBlocks::CHORUS_PLANT());
						$this->chorus($w, $x, $y + 1, $z, $r, $x, $z, 0);
					}
				}
				if($r->nextBoundedInt(700) === 0){
					$x = $baseX + $r->nextBoundedInt(16);
					$z = $baseZ + $r->nextBoundedInt(16);
					$y = $w->highest($x, $z);
					$gateway = ExtraVanillaBlocks::get("minecraft:end_gateway");
					if($y !== null && $gateway !== null){
						$y += 3 + $r->nextBoundedInt(7);
						foreach(EndDragonFight::gatewayShape() as [$ox, $oy, $oz]){
							$w->setBlock($x + $ox, $y + $oy, $z + $oz, VanillaBlocks::BEDROCK());
						}
						$w->setBlock($x, $y, $z, $gateway);
					}
				}
			}elseif($value < -20 && $r->nextBoundedInt(14) === 0){
				for($i = 0, $n = $r->nextBoundedInt(4) === 0 ? 2 : 1; $i < $n; ++$i){
					$this->smallIsland($w, $baseX + $r->nextBoundedInt(16), 55 + $r->nextBoundedInt(16), $baseZ + $r->nextBoundedInt(16), $r);
				}
			}
		}
	}

	/** A small floating cone of end stone. */
	private function smallIsland(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$size = $r->nextBoundedInt(3) + 4.0;
		for($dy = 0; $size > 0.5; --$dy){
			$reach = (int) ceil($size);
			for($dx = -$reach; $dx <= $reach; ++$dx){
				for($dz = -$reach; $dz <= $reach; ++$dz){
					if($dx * $dx + $dz * $dz <= ($size + 1) * ($size + 1)){
						$w->set($x + $dx, $y + $dy, $z + $dz, $this->endStone);
					}
				}
			}
			$size -= $r->nextBoundedInt(2) + 0.5;
		}
	}

	private function freeAround(BlockWriter $w, int $x, int $y, int $z, ?int $except) : bool{
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			if($face !== $except && $w->get($x + $ox, $y, $z + $oz) !== $this->air){
				return false;
			}
		}
		return true;
	}

	/** Vanilla chorus growth: branches keep a block of air to each other and end in a flower. */
	private function chorus(BlockWriter $w, int $x, int $y, int $z, Random $r, int $rootX, int $rootZ, int $depth) : void{
		$plant = VanillaBlocks::CHORUS_PLANT();
		$height = 1 + $r->nextBoundedInt(4) + ($depth === 0 ? 1 : 0);
		for($i = 1; $i <= $height; ++$i){
			if($w->get($x, $y + $i, $z) !== $this->air || !$this->freeAround($w, $x, $y + $i, $z, null)){
				return;
			}
			$w->setBlock($x, $y + $i, $z, $plant);
		}
		$grown = false;
		if($depth < 4){
			for($b = $r->nextBoundedInt(4) + ($depth === 0 ? 1 : 0); $b > 0; --$b){
				$face = Facing::HORIZONTAL[$r->nextBoundedInt(4)];
				[$ox, , $oz] = Facing::OFFSET[$face];
				$nx = $x + $ox;
				$nz = $z + $oz;
				if(abs($nx - $rootX) < 8 && abs($nz - $rootZ) < 8 && $w->get($nx, $y + $height, $nz) === $this->air && $w->get($nx, $y + $height - 1, $nz) === $this->air && $this->freeAround($w, $nx, $y + $height, $nz, Facing::opposite($face))){
					$grown = true;
					$w->setBlock($nx, $y + $height, $nz, $plant);
					$this->chorus($w, $nx, $y + $height, $nz, $r, $rootX, $rootZ, $depth + 1);
				}
			}
		}
		if(!$grown){
			$w->setBlock($x, $y + $height, $z, VanillaBlocks::CHORUS_FLOWER()->setAge(5));
		}
	}
}
