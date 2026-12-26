<?php

/*
 * BetterPMMP - vanilla-style nether generator.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\generator\Generator;
use pocketmine\world\generator\noise\Simplex;
use pocketmine\world\generator\object\TreeFactory;
use pocketmine\world\generator\object\TreeType;
use pocketmine\world\generator\vanilla\structure\Bastion;
use pocketmine\world\generator\vanilla\structure\NetherFortress;
use pocketmine\world\generator\vanilla\structure\RuinedPortal;
use pocketmine\world\generator\vanilla\structure\StructureContext;
use pocketmine\world\generator\vanilla\structure\JigsawStructure;
use pocketmine\world\generator\vanilla\structure\StructureManager;
use pocketmine\world\generator\vanilla\structure\TemplateStructure;
use pocketmine\world\generator\vanilla\structure\VanillaTemplates;
use function abs;
use function array_keys;
use function count;
use function in_array;
use function intdiv;
use function max;
use function min;

/**
 * Nether generator modelled on vanilla 1.16+: height 0..127, bedrock floor
 * and roof, lava sea at y 31, large caverns, and the five nether biomes
 * (nether wastes, soul sand valley, crimson forest, warped forest, basalt
 * deltas) with their surfaces, vegetation, glowstone, ores and ancient debris.
 */
class VanillaNether extends Generator{

	public const HEIGHT = 128;
	public const LAVA_LEVEL = 31;
	private const CELL = 4;
	/** How much faster the biome climate changes vertically than horizontally (vanilla nether biomes are 3D). */
	private const BIOME_Y_SCALE = 0.6;

	private Simplex $temperature;
	private Simplex $humidity;
	private BlendedNoise $terrain;
	private Simplex $detail;
	private Simplex $patch;

	private int $air;
	private int $bedrock;
	private int $netherrack;
	private int $lava;
	private int $soulSand;
	private int $soulSoil;
	private int $gravel;
	private int $crimsonNylium;
	private int $warpedNylium;
	private int $basalt;
	private int $netherWart;
	private int $warpedWart;
	private int $blackstone;
	private int $magma;
	private StructureManager $structures;

	public function __construct(int $seed, string $preset){
		parent::__construct($seed, $preset);
		$r = new Random($seed ^ 0x6E657468);
		$this->temperature = new Simplex($r, 3, 0.5, 1 / 260);
		$this->humidity = new Simplex($r, 3, 0.5, 1 / 260);
		$this->terrain = new BlendedNoise($r, 0.25, 0.375, 80, 60, 8);
		$this->detail = new Simplex($r, 2, 0.5, 1 / 28);
		$this->patch = new Simplex($r, 2, 0.5, 1 / 18);

		$this->air = VanillaBlocks::AIR()->getStateId();
		$this->bedrock = VanillaBlocks::BEDROCK()->getStateId();
		$this->netherrack = VanillaBlocks::NETHERRACK()->getStateId();
		$this->lava = VanillaBlocks::LAVA()->getStateId();
		$this->soulSand = VanillaBlocks::SOUL_SAND()->getStateId();
		$this->soulSoil = VanillaBlocks::SOUL_SOIL()->getStateId();
		$this->gravel = VanillaBlocks::GRAVEL()->getStateId();
		$this->crimsonNylium = VanillaBlocks::CRIMSON_NYLIUM()->getStateId();
		$this->warpedNylium = VanillaBlocks::WARPED_NYLIUM()->getStateId();
		$this->basalt = VanillaBlocks::BASALT()->getStateId();
		$this->netherWart = VanillaBlocks::NETHER_WART_BLOCK()->getStateId();
		$this->warpedWart = VanillaBlocks::WARPED_WART_BLOCK()->getStateId();
		$this->blackstone = VanillaBlocks::BLACKSTONE()->getStateId();
		$this->magma = VanillaBlocks::MAGMA()->getStateId();
		$ctx = new StructureContext($seed, fn(int $x, int $y, int $z) : int => $this->biomeAt3D($x, $y, $z), fn(int $x, int $z) : int => 64);
		$this->structures = new StructureManager($ctx, [
			new NetherFortress(),
			VanillaTemplates::available()
				? JigsawStructure::bastion(static fn(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : bool => !NetherFortress::isFortress($ctx->seed, $chunkX, $chunkZ))
				: new Bastion(),
			VanillaTemplates::available() ? TemplateStructure::ruinedPortal(true) : new RuinedPortal(true),
		]);
	}

	public function getStructureManager() : StructureManager{
		return $this->structures;
	}

	/**
	 * Biome in the middle of the nether (y 64), for callers that only know a column.
	 */
	public function biomeAt(float $x, float $z) : int{
		return $this->biomeAt3D($x, 64, $z);
	}

	/**
	 * Nearest of the vanilla nether biome climate points (temperature, humidity, offset). Like vanilla the
	 * climate is sampled in 3D, so a cave can be a warped forest above a soul sand valley.
	 */
	public function biomeAt3D(float $x, float $y, float $z) : int{
		$sy = $y * self::BIOME_Y_SCALE;
		$t = $this->temperature->noise3D($x, $sy, $z, true) * 1.6;
		$h = $this->humidity->noise3D($x + 3000, $sy, $z - 3000, true) * 1.6;
		static $points = [
			[B::HELL, 0.0, 0.0, 0.0],
			[B::SOULSAND_VALLEY, 0.0, -0.5, 0.0],
			[B::CRIMSON_FOREST, 0.4, 0.0, 0.0],
			[B::WARPED_FOREST, 0.0, 0.5, 0.375],
			[B::BASALT_DELTAS, -0.5, 0.0, 0.175],
		];
		$best = B::HELL;
		$bestDist = PHP_FLOAT_MAX;
		foreach($points as [$biome, $pt, $ph, $offset]){
			$d = ($t - $pt) ** 2 + ($h - $ph) ** 2 + $offset ** 2;
			if($d < $bestDist){
				$bestDist = $d;
				$best = $biome;
			}
		}
		return $best;
	}

	public function generateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$chunk = $world->getChunk($chunkX, $chunkZ) ?? throw new \InvalidArgumentException("Chunk $chunkX $chunkZ does not yet exist");
		$baseX = $chunkX << 4;
		$baseZ = $chunkZ << 4;
		$random = new Random($this->seed ^ ($chunkX * 0x1B873593) ^ ($chunkZ * 0x5BD1E995));

		//biome climate on a 4 x 8 x 4 grid of world positions (shared by neighbouring chunks, so terrain
		//roughness has no seams); the client stores biomes per block, filled per 4x4x4 cell from the grid
		$ny = intdiv(self::HEIGHT, self::CELL);
		$biomeGrid = [];
		for($gx = 0; $gx <= 4; ++$gx){
			for($gz = 0; $gz <= 4; ++$gz){
				for($k = 0; $k <= ($ny >> 1); ++$k){
					$biomeGrid[$gx][$gz][$k] = $this->biomeAt3D($baseX + ($gx << 2), $k << 3, $baseZ + ($gz << 2));
				}
			}
		}
		$cellBiome = [];
		for($cx = 0; $cx < 4; ++$cx){
			for($cz = 0; $cz < 4; ++$cz){
				for($gy = 0; $gy < $ny; ++$gy){
					$cellBiome[$cx][$cz][$gy] = $biomeGrid[$cx][$cz][$gy >> 1];
				}
			}
		}
		$biomeArrays = [];
		for($sy = 0; $sy < (self::HEIGHT >> 4); ++$sy){
			$array = new PalettedBlockArray(B::HELL);
			for($x = 0; $x < 16; ++$x){
				for($z = 0; $z < 16; ++$z){
					$cells = $cellBiome[$x >> 2][$z >> 2];
					for($y = 0; $y < 16; ++$y){
						$array->set($x, $y, $z, $cells[(($sy << 4) + $y) >> 2]);
					}
				}
			}
			$biomeArrays[$sy] = $array;
		}

		//vanilla density in cells of 4x8x4 blocks, closed towards floor and roof
		$density = [];
		for($gx = 0; $gx <= 4; ++$gx){
			for($gz = 0; $gz <= 4; ++$gz){
				$col = [];
				for($gy = 0; $gy <= $ny; $gy += 2){
					$y = $gy * 4;
					$d = $this->terrain->get($baseX + $gx * 4, $y, $baseZ + $gz * 4);
					if($y > 104){
						$d = 0.9375 + (128 - $y) / 24 * ($d - 0.9375);
					}
					if($y < 24){
						$d = 2.5 + ($y + 8) / 32 * ($d - 2.5);
					}
					$col[$gy] = $d;
					if($gy > 0){
						$col[$gy - 1] = ($col[$gy - 2] + $d) / 2;
					}
				}
				$density[$gx][$gz] = $col;
			}
		}

		$subChunks = [];
		for($sy = Chunk::MIN_SUBCHUNK_INDEX; $sy <= Chunk::MAX_SUBCHUNK_INDEX; ++$sy){
			$subChunks[$sy] = new SubChunk($this->air, [], $biomeArrays[$sy] ?? new PalettedBlockArray(B::HELL));
		}
		for($cx = 0; $cx < 4; ++$cx){
			for($cz = 0; $cz < 4; ++$cz){
				$d00 = $density[$cx][$cz];
				$d10 = $density[$cx + 1][$cz];
				$d01 = $density[$cx][$cz + 1];
				$d11 = $density[$cx + 1][$cz + 1];
				for($gy = 0; $gy < $ny; ++$gy){
					for($ly = 0; $ly < 4; ++$ly){
						$y = $gy * 4 + $ly;
						$fy = $ly / 4;
						$v0 = $d00[$gy] + ($d00[$gy + 1] - $d00[$gy]) * $fy;
						$v1 = $d10[$gy] + ($d10[$gy + 1] - $d10[$gy]) * $fy;
						$v2 = $d01[$gy] + ($d01[$gy + 1] - $d01[$gy]) * $fy;
						$v3 = $d11[$gy] + ($d11[$gy + 1] - $d11[$gy]) * $fy;
						$sub = $subChunks[$y >> 4];
						for($lx = 0; $lx < 4; ++$lx){
							$fx = $lx / 4;
							$w0 = $v0 + ($v1 - $v0) * $fx;
							$w1 = $v2 + ($v3 - $v2) * $fx;
							for($lz = 0; $lz < 4; ++$lz){
								$value = $w0 + ($w1 - $w0) * ($lz / 4);
								if($value > 0){
									$sub->setBlockStateId(($cx << 2) + $lx, $y & 15, ($cz << 2) + $lz, $this->netherrack);
								}elseif($y <= self::LAVA_LEVEL){
									$sub->setBlockStateId(($cx << 2) + $lx, $y & 15, ($cz << 2) + $lz, $this->lava);
								}
							}
						}
					}
				}
			}
		}
		foreach($subChunks as $sy => $sub){
			$chunk->setSubChunk($sy, $sub);
		}

		//bedrock floor and roof
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$chunk->setBlockStateId($x, 0, $z, $this->bedrock);
				$chunk->setBlockStateId($x, self::HEIGHT - 1, $z, $this->bedrock);
				for($i = 1; $i < 5; ++$i){
					if($random->nextBoundedInt(5) >= $i){
						$chunk->setBlockStateId($x, $i, $z, $this->bedrock);
					}
					if($random->nextBoundedInt(5) >= $i){
						$chunk->setBlockStateId($x, self::HEIGHT - 1 - $i, $z, $this->bedrock);
					}
				}
			}
		}

		$this->buildSurfaces($chunk, $baseX, $baseZ, $cellBiome, $random);
	}

	/**
	 * @param int[][][] $cellBiome biome per 4x4x4 cell [x >> 2][z >> 2][y >> 2]
	 */
	private function buildSurfaces(Chunk $chunk, int $baseX, int $baseZ, array $cellBiome, Random $random) : void{
		$ny = intdiv(self::HEIGHT, self::CELL);
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$cells = $cellBiome[$x >> 2][$z >> 2];
				$wx = $baseX + $x;
				$wz = $baseZ + $z;
				$patch = $this->patch->noise2D($wx, $wz, true);
				$detail = $this->detail->noise2D($wx, $wz, true);
				$thick = 3 + (int) ($detail * 2);
				$above = $this->air;
				$depth = 99; //blocks below the last floor
				$floorY = 0;
				for($y = self::HEIGHT - 6; $y > 4; --$y){
					$id = $chunk->getBlockStateId($x, $y, $z);
					if($id !== $this->netherrack){
						$depth = $id === $this->bedrock ? 99 : -1;
						$above = $id;
						continue;
					}
					if(++$depth === 0){
						$floorY = $y;
					}
					$biome = $cells[min($ny - 1, $y >> 2)];
					//vanilla: a strip of gravel or soul sand along the lava sea
					$beach = $floorY >= self::LAVA_LEVEL - 1 && $floorY <= self::LAVA_LEVEL + 4;
					$state = null;
					if($depth < $thick){
						$state = match($biome){
							B::CRIMSON_FOREST => $depth > 0 || $above !== $this->air || $detail > 0.75 ? null : ($patch > 0.7 ? $this->netherWart : $this->crimsonNylium),
							B::WARPED_FOREST => $depth > 0 || $above !== $this->air || $detail > 0.75 ? null : ($patch > 0.7 ? $this->warpedWart : $this->warpedNylium),
							B::SOULSAND_VALLEY => $beach && $detail > 0.3 ? $this->gravel : ($patch > 0 ? $this->soulSand : $this->soulSoil),
							B::BASALT_DELTAS => $beach && $detail > 0.3 ? $this->gravel : ($patch > 0 ? $this->basalt : $this->blackstone),
							default => $beach && $patch > 0.15 ? $this->soulSand : ($beach && $detail > 0.3 ? $this->gravel : null),
						};
					}elseif($biome === B::SOULSAND_VALLEY || $biome === B::BASALT_DELTAS){
						//ceilings are covered as well
						for($d = 1; $d <= $thick; ++$d){
							$below = $chunk->getBlockStateId($x, $y - $d, $z);
							if($below === $this->air){
								$state = $biome === B::BASALT_DELTAS ? $this->basalt : ($patch > 0 ? $this->soulSand : $this->soulSoil);
							}
							if($below !== $this->netherrack){
								break;
							}
						}
					}
					if($state !== null){
						$chunk->setBlockStateId($x, $y, $z, $state);
					}
				}
			}
		}
	}

	public function populateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$r = new Random($this->seed ^ ($chunkX * 0x3C6EF372) ^ ($chunkZ * 0x7F4A7C15) ^ 0x1234567);
		$w = new BlockWriter($world);
		$baseX = $chunkX << 4;
		$baseZ = $chunkZ << 4;

		//ores
		$quartz = VanillaBlocks::NETHER_QUARTZ_ORE()->getStateId();
		$gold = VanillaBlocks::NETHER_GOLD_ORE()->getStateId();
		$debris = VanillaBlocks::ANCIENT_DEBRIS()->getStateId();
		$this->veins($w, $baseX, $baseZ, $r, $quartz, 16, 14, 10, 117);
		$this->veins($w, $baseX, $baseZ, $r, $gold, 10, 10, 10, 117);
		$this->veins($w, $baseX, $baseZ, $r, $this->magma, 4, 33, 27, 36);
		$this->veins($w, $baseX, $baseZ, $r, $debris, 1, 3, 8, 24, true);
		$this->veins($w, $baseX, $baseZ, $r, $debris, 1, 2, 8, 119, true);
		$this->veins($w, $baseX, $baseZ, $r, $this->gravel, 2, 33, 5, 41);
		$this->veins($w, $baseX, $baseZ, $r, $this->blackstone, 2, 33, 5, 31);

		$this->structures->populate($w, $chunkX, $chunkZ);


		//glowstone clusters hanging from ceilings
		$glowstone = VanillaBlocks::GLOWSTONE()->getStateId();
		for($i = 0, $n = 14 + $r->nextBoundedInt(6); $i < $n; ++$i){
			$x = $baseX + $r->nextBoundedInt(16);
			$z = $baseZ + $r->nextBoundedInt(16);
			$y = 4 + $r->nextBoundedInt(120);
			if($w->get($x, $y, $z) !== $this->air || !$this->isRock($w->get($x, $y + 1, $z))){
				continue;
			}
			$w->set($x, $y, $z, $glowstone);
			for($j = 0; $j < 1500; ++$j){
				$gx = $x + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
				$gy = $y - $r->nextBoundedInt(12);
				$gz = $z + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
				if($w->get($gx, $gy, $gz) !== $this->air){
					continue;
				}
				$neighbours = 0;
				foreach([[1, 0, 0], [-1, 0, 0], [0, 1, 0], [0, -1, 0], [0, 0, 1], [0, 0, -1]] as [$dx, $dy, $dz]){
					if($w->get($gx + $dx, $gy + $dy, $gz + $dz) === $glowstone){
						++$neighbours;
					}
				}
				if($neighbours === 1){
					$w->set($gx, $gy, $gz, $glowstone);
				}
			}
		}

		//skeletons of giant animals in the soul sand valleys
		if($r->nextBoundedInt(3) === 0 && VanillaTemplates::available()){
			$x = $baseX + $r->nextBoundedInt(16);
			$z = $baseZ + $r->nextBoundedInt(16);
			for($y = 34 + $r->nextBoundedInt(60); $y > self::LAVA_LEVEL; --$y){
				$ground = $w->get($x, $y, $z);
				if($ground === $this->air || $w->get($x, $y + 1, $z) !== $this->air){
					continue;
				}
				if(($ground === $this->soulSand || $ground === $this->soulSoil) && $this->biomeAt3D($x, $y, $z) === B::SOULSAND_VALLEY){
					TemplateStructure::stamp($w, $r, "nether_fossils/fossil_" . (1 + $r->nextBoundedInt(14)), $x, $y + 1, $z, $r->nextBoundedInt(4));
				}
				break;
			}
		}

		$this->springs($w, $baseX, $baseZ, $r);
		$this->floorFeatures($w, $baseX, $baseZ, $r);
		$this->hangingFeatures($w, $baseX, $baseZ, $r);
	}

	private function isRock(int $id) : bool{
		return $id === $this->netherrack || $id === $this->basalt || $id === $this->blackstone;
	}

	/** Lava running out of the rock into the caverns. */
	private function springs(BlockWriter $w, int $baseX, int $baseZ, Random $r) : void{
		$falling = VanillaBlocks::LAVA()->setFalling(true)->getStateId();
		for($i = 0; $i < 24; ++$i){
			$open = $i < 8; //the others sit closed in the rock
			$x = $baseX + $r->nextBoundedInt(16);
			$y = 10 + $r->nextBoundedInt(108);
			$z = $baseZ + $r->nextBoundedInt(16);
			if($w->get($x, $y, $z) !== $this->netherrack && $w->get($x, $y, $z) !== $this->air){
				continue;
			}
			if(!$this->isRock($w->get($x, $y + 1, $z))){
				continue;
			}
			$rock = 0;
			$holes = [];
			foreach([[0, -1, 0], [1, 0, 0], [-1, 0, 0], [0, 0, 1], [0, 0, -1]] as [$ox, $oy, $oz]){
				$id = $w->get($x + $ox, $y + $oy, $z + $oz);
				if($id === $this->air){
					$holes[] = [$ox, $oy, $oz];
				}elseif($this->isRock($id)){
					++$rock;
				}
			}
			if(!$open){
				if($rock === 5 && $w->get($x, $y, $z) === $this->netherrack){
					$w->set($x, $y, $z, $this->lava);
				}
				continue;
			}
			if($rock !== 4 || count($holes) !== 1){
				continue;
			}
			$w->set($x, $y, $z, $this->lava);
			[$ox, $oy, $oz] = $holes[0];
			for($fy = $y + $oy; $fy > 4 && $w->isAvailable($x + $ox, $z + $oz) && $w->get($x + $ox, $fy, $z + $oz) === $this->air; --$fy){
				$w->set($x + $ox, $fy, $z + $oz, $falling);
			}
		}
	}

	/**
	 * Floors of a column (air above ground, not the lava sea), from top to bottom.
	 * @return list<int>
	 */
	private function floors(BlockWriter $w, int $x, int $z) : array{
		$floors = [];
		$above = $this->bedrock;
		for($y = self::HEIGHT - 6; $y >= self::LAVA_LEVEL; --$y){
			$id = $w->get($x, $y, $z);
			if($above === $this->air && $id !== $this->air && $id !== $this->lava){
				$floors[] = $y;
			}
			$above = $id;
		}
		return $floors;
	}

	/** Vanilla features that are placed "on every layer": each cavern above another gets its own share. */
	private function floorFeatures(BlockWriter $w, int $baseX, int $baseZ, Random $r) : void{
		$fire = VanillaBlocks::FIRE()->getStateId();
		$soulFire = VanillaBlocks::SOUL_FIRE()->getStateId();
		for($i = 0; $i < 40; ++$i){
			$x = $baseX + $r->nextBoundedInt(16);
			$z = $baseZ + $r->nextBoundedInt(16);
			foreach($this->floors($w, $x, $z) as $y){
				$ground = $w->get($x, $y, $z);
				switch($w->getBiome($x, $y, $z)){
					case B::CRIMSON_FOREST:
						if($i < 8 && $ground === $this->crimsonNylium){
							$this->fungusTree($w, $x, $y, $z, TreeType::CRIMSON, $r);
						}elseif($i >= 8 && $i < 14){
							$this->vegetation($w, $x, $y + 1, $z, $r, [87 => VanillaBlocks::CRIMSON_ROOTS(), 98 => VanillaBlocks::CRIMSON_FUNGUS(), 99 => VanillaBlocks::WARPED_FUNGUS()]);
						}
						break;
					case B::WARPED_FOREST:
						if($i < 8 && $ground === $this->warpedNylium){
							$this->fungusTree($w, $x, $y, $z, TreeType::WARPED, $r);
						}elseif($i >= 8 && $i < 13){
							$this->vegetation($w, $x, $y + 1, $z, $r, [85 => VanillaBlocks::WARPED_ROOTS(), 86 => VanillaBlocks::CRIMSON_ROOTS(), 99 => VanillaBlocks::WARPED_FUNGUS(), 100 => VanillaBlocks::CRIMSON_FUNGUS()]);
						}elseif($i >= 13 && $i < 17){
							$this->vegetation($w, $x, $y + 1, $z, $r, [1 => VanillaBlocks::NETHER_SPROUTS()]);
						}elseif($i === 17){
							$this->twistingVines($w, $x, $y + 1, $z, $r);
						}
						break;
					case B::BASALT_DELTAS:
						if($i < 36){
							$this->delta($w, $x, $y, $z, $r);
						}elseif($i < 38){
							$this->basaltColumns($w, $x, $y + 1, $z, $r, 1 + $r->nextBoundedInt(4), 1);
						}else{
							$this->basaltColumns($w, $x, $y + 1, $z, $r, 5 + $r->nextBoundedInt(6), 2 + $r->nextBoundedInt(2));
						}
						break;
					case B::SOULSAND_VALLEY:
						if($r->nextBoundedInt(60) === 0){
							$this->patch($w, $x, $y + 1, $z, $r, $soulFire, [$this->soulSand, $this->soulSoil]);
						}
						break;
					default:
						if($r->nextBoundedInt(45) === 0){
							$this->patch($w, $x, $y + 1, $z, $r, $fire, [$this->netherrack]);
						}elseif($r->nextBoundedInt(150) === 0){
							$this->patch($w, $x, $y + 1, $z, $r, ($r->nextBoolean() ? VanillaBlocks::RED_MUSHROOM() : VanillaBlocks::BROWN_MUSHROOM())->getStateId(), [$this->netherrack]);
						}
				}
			}
		}
	}

	/** @param int[] $grounds */
	private function patch(BlockWriter $w, int $x, int $y, int $z, Random $r, int $state, array $grounds) : void{
		for($i = 0; $i < 48; ++$i){
			$px = $x + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
			$py = $y + $r->nextBoundedInt(4) - $r->nextBoundedInt(4);
			$pz = $z + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
			if($w->get($px, $py, $pz) === $this->air && in_array($w->get($px, $py - 1, $pz), $grounds, true)){
				$w->set($px, $py, $pz, $state);
			}
		}
	}

	/**
	 * Roots, fungi and sprouts on nylium.
	 * @param array<int, \pocketmine\block\Block> $weights upper limit of the roll => block
	 */
	private function vegetation(BlockWriter $w, int $x, int $y, int $z, Random $r, array $weights) : void{
		$limits = array_keys($weights);
		$total = $limits[count($limits) - 1];
		for($i = 0; $i < 64; ++$i){
			$px = $x + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
			$py = $y + $r->nextBoundedInt(4) - $r->nextBoundedInt(4);
			$pz = $z + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
			$ground = $w->get($px, $py - 1, $pz);
			if(($ground !== $this->crimsonNylium && $ground !== $this->warpedNylium) || $w->get($px, $py, $pz) !== $this->air){
				continue;
			}
			$roll = $r->nextBoundedInt($total);
			foreach($weights as $limit => $block){
				if($roll < $limit){
					$w->set($px, $py, $pz, $block->getStateId());
					break;
				}
			}
		}
	}

	private function vineLength(Random $r) : int{
		$length = 1 + $r->nextBoundedInt(8);
		if($r->nextBoundedInt(6) === 0){
			$length *= 2;
		}
		return $r->nextBoundedInt(5) === 0 ? 1 : $length;
	}

	private function twistingVines(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$vine = VanillaBlocks::TWISTING_VINES();
		for($i = 0; $i < 64; ++$i){
			$px = $x + $r->nextRange(-8, 8);
			$py = $y + $r->nextRange(-4, 4);
			$pz = $z + $r->nextRange(-8, 8);
			$ground = $w->get($px, $py - 1, $pz);
			if($w->get($px, $py, $pz) !== $this->air || ($ground !== $this->netherrack && $ground !== $this->warpedNylium && $ground !== $this->warpedWart)){
				continue;
			}
			for($d = 0, $length = $this->vineLength($r); $d < $length && $w->get($px, $py + $d, $pz) === $this->air; ++$d){
				$w->setBlock($px, $py + $d, $pz, $vine);
			}
		}
	}

	/** Shallow lava pools with a rim of magma. */
	private function delta(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$rimmed = $r->nextBoundedInt(10) !== 0;
		$rimX = $rimmed ? $r->nextBoundedInt(3) : 0;
		$rimZ = $rimmed ? $r->nextBoundedInt(3) : 0;
		$sizeX = 3 + $r->nextBoundedInt(5);
		$sizeZ = 3 + $r->nextBoundedInt(5);
		$limit = max($sizeX, $sizeZ);
		for($dx = -$sizeX; $dx <= $sizeX; ++$dx){
			for($dz = -$sizeZ; $dz <= $sizeZ; ++$dz){
				if(abs($dx) + abs($dz) > $limit || !$this->isBasin($w, $x + $dx, $y, $z + $dz)){
					continue;
				}
				if($rimX !== 0 && $rimZ !== 0){
					$w->set($x + $dx, $y, $z + $dz, $this->magma);
				}
				if($this->isBasin($w, $x + $dx + $rimX, $y, $z + $dz + $rimZ)){
					$w->set($x + $dx + $rimX, $y, $z + $dz + $rimZ, $this->lava);
				}
			}
		}
	}

	private function isBasin(BlockWriter $w, int $x, int $y, int $z) : bool{
		$id = $w->get($x, $y, $z);
		if((!$this->isRock($id) && $id !== $this->magma && $id !== $this->gravel) || !$w->isAvailable($x, $z) || $w->get($x, $y + 1, $z) !== $this->air){
			return false;
		}
		foreach([[0, -1, 0], [1, 0, 0], [-1, 0, 0], [0, 0, 1], [0, 0, -1]] as [$ox, $oy, $oz]){
			if($w->get($x + $ox, $y + $oy, $z + $oz) === $this->air){
				return false;
			}
		}
		return true;
	}

	/** Groups of basalt columns of falling height. */
	private function basaltColumns(BlockWriter $w, int $x, int $y, int $z, Random $r, int $height, int $reach) : void{
		$ground = $w->get($x, $y - 1, $z);
		if($ground === $this->lava || $ground === $this->magma){
			return;
		}
		$dense = $r->nextBoundedInt(10) !== 0;
		$spread = min($height, $dense ? 5 : 8);
		for($i = $dense ? 50 : 15; $i > 0; --$i){
			$ox = $r->nextRange(-$spread, $spread);
			$oz = $r->nextRange(-$spread, $spread);
			$column = $height - abs($ox) - abs($oz);
			if($column < 0){
				continue;
			}
			for($dx = -$reach; $dx <= $reach; ++$dx){
				for($dz = -$reach; $dz <= $reach; ++$dz){
					$left = $column - intdiv(abs($dx) + abs($dz), 2);
					$cx = $x + $ox + $dx;
					$cz = $z + $oz + $dz;
					$cy = $y;
					if($this->isOpen($w, $cx, $cy, $cz)){
						for($k = 0; $k < 10 && $this->isOpen($w, $cx, $cy - 1, $cz); ++$k){
							--$cy;
						}
					}else{
						for($k = 0; $k < 10 && !$this->isOpen($w, $cx, $cy, $cz); ++$k){
							++$cy;
						}
					}
					for(; $left >= 0 && $cy < self::HEIGHT - 6; --$left, ++$cy){
						if($this->isOpen($w, $cx, $cy, $cz)){
							$w->set($cx, $cy, $cz, $this->basalt);
						}elseif($w->get($cx, $cy, $cz) !== $this->basalt){
							break;
						}
					}
				}
			}
		}
	}

	private function isOpen(BlockWriter $w, int $x, int $y, int $z) : bool{
		$id = $w->get($x, $y, $z);
		return $id === $this->air || ($id === $this->lava && $y <= self::LAVA_LEVEL);
	}

	/** Weeping vines, basalt pillars and the blobs in the deltas. */
	private function hangingFeatures(BlockWriter $w, int $baseX, int $baseZ, Random $r) : void{
		$vine = VanillaBlocks::WEEPING_VINES();
		for($i = 0; $i < 20; ++$i){
			$x = $baseX + $r->nextBoundedInt(16);
			$y = 24 + $r->nextBoundedInt(100);
			$z = $baseZ + $r->nextBoundedInt(16);
			$biome = $w->getBiome($x, $y, $z);
			if($biome === B::BASALT_DELTAS){
				$this->blob($w, $x, $y, $z, $r, $i % 4 === 0 ? $this->blackstone : $this->basalt);
				continue;
			}
			if($w->get($x, $y, $z) !== $this->air){
				continue;
			}
			//up to the ceiling, so that a hit in the open still counts
			for($k = 0; $k < 6 && $w->get($x, $y + 1, $z) === $this->air; ++$k){
				++$y;
			}
			$roof = $w->get($x, $y + 1, $z);
			if($biome === B::CRIMSON_FOREST && ($roof === $this->netherrack || $roof === $this->netherWart)){
				$w->set($x, $y, $z, $this->netherWart);
				for($j = 0; $j < 200; ++$j){
					$px = $x + $r->nextBoundedInt(6) - $r->nextBoundedInt(6);
					$py = $y + $r->nextBoundedInt(2) - $r->nextBoundedInt(5);
					$pz = $z + $r->nextBoundedInt(6) - $r->nextBoundedInt(6);
					if($w->get($px, $py, $pz) !== $this->air){
						continue;
					}
					$neighbours = 0;
					foreach([[1, 0, 0], [-1, 0, 0], [0, 1, 0], [0, -1, 0], [0, 0, 1], [0, 0, -1]] as [$ox, $oy, $oz]){
						$id = $w->get($px + $ox, $py + $oy, $pz + $oz);
						if($id === $this->netherrack || $id === $this->netherWart){
							++$neighbours;
						}
					}
					if($neighbours === 1){
						$w->set($px, $py, $pz, $this->netherWart);
					}
				}
				for($j = 0; $j < 100; ++$j){
					$px = $x + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
					$py = $y + $r->nextBoundedInt(2) - $r->nextBoundedInt(7);
					$pz = $z + $r->nextBoundedInt(8) - $r->nextBoundedInt(8);
					$id = $w->get($px, $py + 1, $pz);
					if($w->get($px, $py, $pz) !== $this->air || ($id !== $this->netherrack && $id !== $this->netherWart)){
						continue;
					}
					for($d = 0, $length = $this->vineLength($r); $d < $length && $w->get($px, $py - $d, $pz) === $this->air; ++$d){
						$w->setBlock($px, $py - $d, $pz, $vine);
					}
				}
			}elseif($biome === B::SOULSAND_VALLEY && $i < 3 && $roof !== $this->air){
				$this->basaltPillar($w, $x, $y, $z, $r);
			}
		}
	}

	private function blob(BlockWriter $w, int $x, int $y, int $z, Random $r, int $state) : void{
		$rx = 3 + $r->nextBoundedInt(5);
		$ry = 3 + $r->nextBoundedInt(5);
		$rz = 3 + $r->nextBoundedInt(5);
		$limit = max($rx, $ry, $rz);
		for($dx = -$rx; $dx <= $rx; ++$dx){
			for($dy = -$ry; $dy <= $ry; ++$dy){
				for($dz = -$rz; $dz <= $rz; ++$dz){
					if(abs($dx) + abs($dy) + abs($dz) <= $limit && $w->get($x + $dx, $y + $dy, $z + $dz) === $this->netherrack){
						$w->set($x + $dx, $y + $dy, $z + $dz, $state);
					}
				}
			}
		}
	}

	private function fungusTree(BlockWriter $w, int $x, int $y, int $z, TreeType $type, Random $r) : void{
		$tree = TreeFactory::get($r, $type);
		$transaction = $tree?->getBlockTransaction($w->getWorld(), $x, $y + 1, $z, $r);
		if($transaction === null){
			return;
		}
		foreach($transaction->getBlocks() as [$bx, $by, $bz]){
			if(!$w->isAvailable($bx, $bz) || $by >= self::HEIGHT - 4){
				return;
			}
		}
		$transaction->apply();
	}

	/** A frayed basalt pillar from the ceiling down to the ground. */
	private function basaltPillar(BlockWriter $w, int $x, int $y, int $z, Random $r) : void{
		$sides = [[1, 0], [-1, 0], [0, 1], [0, -1]];
		$open = [true, true, true, true];
		for(; $y > 4 && $w->get($x, $y, $z) === $this->air; --$y){
			$w->set($x, $y, $z, $this->basalt);
			foreach($sides as $k => [$ox, $oz]){
				if($open[$k] && $r->nextBoundedInt(10) !== 0){
					if($w->get($x + $ox, $y, $z + $oz) === $this->air){
						$w->set($x + $ox, $y, $z + $oz, $this->basalt);
					}
				}else{
					$open[$k] = false;
				}
			}
		}
		for($dx = -3; $dx <= 3; ++$dx){
			for($dz = -3; $dz <= 3; ++$dz){
				if($r->nextBoundedInt(10) >= 10 - abs($dx * $dz)){
					continue;
				}
				for($d = 0, $py = $y + 1; $d < 3 && $w->get($x + $dx, $py - 1, $z + $dz) === $this->air; ++$d){
					--$py;
				}
				if($w->get($x + $dx, $py, $z + $dz) === $this->air && $w->get($x + $dx, $py - 1, $z + $dz) !== $this->air && $w->get($x + $dx, $py - 1, $z + $dz) !== $this->lava){
					$w->set($x + $dx, $py, $z + $dz, $this->basalt);
				}
			}
		}
	}

	private function veins(BlockWriter $w, int $baseX, int $baseZ, Random $r, int $ore, int $count, int $size, int $minY, int $maxY, bool $hidden = false) : void{
		for($i = 0; $i < $count; ++$i){
			$x = $baseX + $r->nextBoundedInt(16);
			$y = $minY + $r->nextBoundedInt(max(1, $maxY - $minY + 1));
			$z = $baseZ + $r->nextBoundedInt(16);
			$radius = max(1, (int) (($size / 3.5) ** (1 / 2.2) + 0.5));
			$placed = 0;
			for($a = 0; $a < $size * 2 && $placed < $size; ++$a){
				$dx = $r->nextRange(-$radius, $radius);
				$dy = $r->nextRange(-$radius, $radius);
				$dz = $r->nextRange(-$radius, $radius);
				$px = $x + $dx;
				$py = min(self::HEIGHT - 2, max(1, $y + $dy));
				$pz = $z + $dz;
				$id = $w->get($px, $py, $pz);
				if($id !== $this->netherrack && !($ore === $this->magma && ($id === $this->basalt || $id === $this->blackstone))){
					continue;
				}
				if($hidden){
					//ancient debris is never exposed to air
					$exposed = false;
					foreach([[1, 0, 0], [-1, 0, 0], [0, 1, 0], [0, -1, 0], [0, 0, 1], [0, 0, -1]] as [$ox, $oy, $oz]){
						if($w->get($px + $ox, $py + $oy, $pz + $oz) === $this->air){
							$exposed = true;
							break;
						}
					}
					if($exposed){
						continue;
					}
				}
				$w->set($px, $py, $pz, $ore);
				++$placed;
			}
		}
	}
}
