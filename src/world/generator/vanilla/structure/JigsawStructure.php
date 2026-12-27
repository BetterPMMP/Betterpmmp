<?php

/*
 * BetterPMMP - structures built from the game's own templates.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\math\Facing;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\utils\Random;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\generator\vanilla\LootTables;
use pocketmine\world\generator\vanilla\OverworldClimate;
use function abs;
use function array_slice;
use function basename;
use function count;
use function floor;
use function in_array;
use function intdiv;
use function is_array;
use function max;
use function min;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function usort;

/**
 * Villages, pillager outposts, abandoned camps, trail ruins, ancient cities, trial chambers and bastions with the
 * original buildings (see {@link VanillaTemplates}). Placement numbers are those of the game.
 */
final class JigsawStructure extends Structure{
	private const SURFACE = "surface";

	/** chunks around the drawn chunk in which a building on the surface looks for a place */
	private const SEARCH = 6;
	/** how far the pieces of /place jigsaw may reach from the first one */
	private const POOL_DISTANCE = 80;
	/** @var array<string, string> biome group of the abandoned camps by biome */
	private const CAMPS = [
		B::BAMBOO_JUNGLE => "bamboo_jungle", B::BIRCH_FOREST => "birch_forest", B::CHERRY_GROVE => "cherry_grove", B::DAPPLED_FOREST => "dappled_forest", B::FLOWER_FOREST => "flower_forest", B::FOREST => "forest",
		B::MEADOW => "meadow", B::BIRCH_FOREST_MUTATED => "old_growth_birch_forest", B::MEGA_TAIGA => "old_growth_pine_taiga", B::REDWOOD_TAIGA_MUTATED => "old_growth_spruce_taiga",
		B::PALE_GARDEN => "pale_garden", B::SAVANNA => "savanna", B::COLD_TAIGA => "snowy_taiga", B::JUNGLE_EDGE => "sparse_jungle", B::SWAMPLAND => "swamp", B::TAIGA => "taiga",
		B::EXTREME_HILLS_PLUS_TREES => "windswept_forest", B::MESA_PLATEAU_STONE => "wooded_badlands",
	];

	/**
	 * @phpstan-param \Closure(int) : ?string $pool start pool by biome
	 * @phpstan-param array{int, int}|null $height range of the start height, null = on the surface
	 * @phpstan-param (\Closure(StructureContext, int, int, Random) : bool)|null $condition
	 * @phpstan-param (\Closure(Random) : array<string, string>)|null $aliases
	 */
	private function __construct(
		private string $name,
		private int $spacing,
		private int $separation,
		private int $salt,
		private \Closure $pool,
		private int $depth,
		private int $distance,
		private bool $expansionHack,
		private ?array $height,
		private int $offset,
		private string $terrain,
		private ?string $anchor = null,
		private ?\Closure $condition = null,
		private ?\Closure $aliases = null
	){}

	public static function village() : self{
		return new self("village", 34, 8, 10387312, static function(int $biome) : ?string{
			$group = VillageStructure::biomeGroup($biome);
			return $group === null ? null : "village/$group/town_centers";
		}, 6, 80, true, null, 0, self::SURFACE);
	}

	/** @phpstan-param \Closure(int, int) : bool $nearVillage */
	public static function pillagerOutpost(\Closure $nearVillage) : self{
		$biomes = [B::PLAINS, B::DESERT, B::SAVANNA, B::ICE_PLAINS, B::TAIGA, B::MEADOW, B::CHERRY_GROVE, B::GROVE, B::SNOWY_SLOPES, B::FROZEN_PEAKS, B::JAGGED_PEAKS, B::STONY_PEAKS];
		return new self("pillager_outpost", 32, 8, 165745296, static fn(int $biome) : ?string => in_array($biome, $biomes, true) ? "pillager_outpost/base_plates" : null,
			7, 80, true, null, 0, self::SURFACE, null,
			static fn(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : bool => $random->nextBoundedInt(5) === 0 && !$nearVillage($chunkX, $chunkZ));
	}

	public static function abandonedCamp() : self{
		return new self("abandoned_camp", 37, 8, 91231127, static fn(int $biome) : ?string => isset(self::CAMPS[$biome]) ? "abandoned_camp/tent/" . self::CAMPS[$biome] : null,
			2, 80, true, null, 0, self::SURFACE);
	}

	public static function trailRuins() : self{
		$biomes = [B::TAIGA, B::COLD_TAIGA, B::MEGA_TAIGA, B::REDWOOD_TAIGA_MUTATED, B::BIRCH_FOREST_MUTATED, B::JUNGLE];
		return new self("trail_ruins", 34, 8, 83469867, static fn(int $biome) : ?string => in_array($biome, $biomes, true) ? "trail_ruins/tower" : null,
			7, 80, false, null, -15, "");
	}

	/** @phpstan-param \Closure(int, int) : bool $isDeepDark */
	public static function ancientCity(\Closure $isDeepDark) : self{
		return new self("ancient_city", 24, 8, 20083232, static fn(int $biome) : string => "ancient_city/city_center",
			7, 116, false, [-27, -27], 0, "cavern", "city_anchor",
			static fn(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : bool => $isDeepDark(($chunkX << 4) + 8, ($chunkZ << 4) + 8) && $ctx->heightAt(($chunkX << 4) + 8, ($chunkZ << 4) + 8) >= 75);
	}

	public static function trialChambers() : self{
		return new self("trial_chambers", 34, 12, 94251327, static fn(int $biome) : string => "trial_chambers/chamber/end",
			20, 116, false, [-40, -20], 0, "encase", null,
			static fn(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : bool => $ctx->heightAt(($chunkX << 4) + 8, ($chunkZ << 4) + 8) >= 45,
			static function(Random $random) : array{
				$ranged = ["skeleton", "stray", "poison_skeleton"][$random->nextBoundedInt(3)];
				$melee = ["zombie", "husk", "spider"][$random->nextBoundedInt(3)];
				$small = ["slime", "cave_spider", "silverfish", "baby_zombie"][$random->nextBoundedInt(4)];
				$contents = "trial_chambers/spawner/contents/";
				return [
					$contents . "ranged" => "trial_chambers/spawner/ranged/$ranged",
					$contents . "slow_ranged" => "trial_chambers/spawner/slow_ranged/$ranged",
					$contents . "melee" => "trial_chambers/spawner/melee/$melee",
					$contents . "small_melee" => "trial_chambers/spawner/small_melee/$small",
				];
			});
	}

	/** @phpstan-param (\Closure(StructureContext, int, int, Random) : bool)|null $condition */
	public static function bastion(?\Closure $condition = null) : self{
		return new self("bastion", 27, 4, 30084232, static fn(int $biome) : ?string => $biome === B::BASALT_DELTAS ? null : "bastion/starts",
			6, 80, false, [33, 33], 0, "", null, $condition);
	}

	public function getName() : string{ return $this->name; }
	protected function getSpacing() : int{ return $this->spacing; }
	protected function getSeparation() : int{ return $this->separation; }
	protected function getSalt() : int{ return $this->salt; }
	public function getMaxRadiusChunks() : int{ return intdiv($this->distance, 16) + 2 + ($this->isSurface() ? self::SEARCH : 0); }
	public function isSurface() : bool{ return $this->height === null && $this->offset === 0; }

	/** Whether a village (or whatever this is) may stand within some chunks, without laying it out. */
	public function hasNear(StructureContext $ctx, int $chunkX, int $chunkZ, int $radiusChunks) : bool{
		foreach($this->regionsNear($chunkX, $chunkZ) as [$rx, $rz]){
			[$cx, $cz] = $this->candidateChunk($ctx->seed, $rx, $rz);
			if(abs($cx - $chunkX) <= $radiusChunks && abs($cz - $chunkZ) <= $radiusChunks && $this->site($ctx, $cx, $cz) !== null){
				return true;
			}
		}
		return false;
	}

	protected function createStart(StructureContext $ctx, int $chunkX, int $chunkZ, Random $random) : ?StructureStart{
		if(!$this->forced && $this->condition !== null && !($this->condition)($ctx, $chunkX, $chunkZ, $random)){
			return null;
		}
		$site = $this->site($ctx, $chunkX, $chunkZ);
		if($site === null){
			return null;
		}
		[$x, $z, $pool] = $site;
		$y = $this->height === null ? null : $random->nextRange($this->height[0], $this->height[1]);
		$pieces = Jigsaw::layout($ctx, $random, $pool, $x, $y, $this->offset, $z, $this->depth, $this->distance, $this->expansionHack,
			$this->aliases !== null ? ($this->aliases)($random) : [], $this->anchor);
		return $pieces === [] ? null : $this->assemble($pieces, $chunkX, $chunkZ, $random, str_contains($pool, "desert"));
	}

	/**
	 * A structure from any template pool, for /place jigsaw.
	 *
	 * @param string $anchor name of the jigsaw block of the first piece that comes to the position
	 */
	public static function fromPool(StructureContext $ctx, string $pool, string $anchor, int $depth, int $x, int $y, int $z, Random $random) : ?StructureStart{
		$pieces = Jigsaw::layout($ctx, $random, $pool, $x, $y, 0, $z, $depth, self::POOL_DISTANCE, false, [], $anchor);
		if($pieces === []){
			return null;
		}
		$self = new self("jigsaw", 1, 0, 0, static fn(int $biome) : string => $pool, $depth, self::POOL_DISTANCE, false, [$y, $y], 0, "", $anchor);
		return $self->assemble($pieces, $x >> 4, $z >> 4, $random, false);
	}

	/** @param non-empty-list<JigsawPiece> $pieces */
	private function assemble(array $pieces, int $chunkX, int $chunkZ, Random $random, bool $sand) : StructureStart{
		$start = new StructureStart($this->name, $chunkX, $chunkZ, $this->isSurface());
		$start->templates = true;
		$start->evidence = static fn() : array => self::evidence($pieces);
		if($this->terrain !== ""){
			$this->addTerrain($start, $pieces, $sand);
		}
		foreach($pieces as $piece){
			$box = $piece->box;
			$start->add(new StructurePiece($box[0], $box[1], $box[2], $box[3], $box[4], $box[5], function(StructureCanvas $c, Random $r) use ($piece) : void{
				$this->draw($c, $r, $piece);
			}, $random->nextInt()));
			foreach(Jigsaw::parts($piece->element) as $part){
				$start->templateNames[VanillaTemplates::name($part["location"])] = true;
				self::markMobs($start, $part["location"], $piece->x, $piece->y, $piece->z, $piece->rotation);
				if(str_starts_with($part["location"], "minecraft:trial_chambers/spawner/")){
					$this->markSpawner($start, $piece, $part["location"]);
				}
			}
		}
		return $start;
	}

	/**
	 * Where it stands. The game takes the drawn chunk or nothing; land here is steeper, so that would leave hardly any
	 * villages. Buildings on the surface look for the nearest level place around the drawn chunk instead, or else the least steep one.
	 *
	 * @return array{int, int, string}|null x, z, start pool
	 */
	private function site(StructureContext $ctx, int $chunkX, int $chunkZ) : ?array{
		$x = ($chunkX << 4) + 8;
		$z = ($chunkZ << 4) + 8;
		if($this->forced){
			//right here; in a biome without this structure it looks like the one of the plains, taiga ...
			$pool = ($this->pool)($ctx->biomeAt($x, $this->height[0] ?? 64, $z));
			foreach([B::PLAINS, B::TAIGA, B::FOREST] as $biome){
				$pool ??= ($this->pool)($biome);
			}
			return $pool === null ? null : [$x, $z, $pool];
		}
		if(!$this->isSurface()){
			$pool = ($this->pool)($ctx->biomeAt($x, $this->height[0] ?? 64, $z));
			return $pool === null ? null : [$x, $z, $pool];
		}
		[$good, $limit] = $this->name === "village" ? [12, 26] : [8, 18];
		$best = null;
		$bestSlope = $limit + 1;
		for($ring = 0; $ring <= self::SEARCH; $ring += 2){
			for($dx = -$ring; $dx <= $ring; $dx += 2){
				for($dz = -$ring; $dz <= $ring; $dz += 2){
					if(max(abs($dx), abs($dz)) !== $ring){
						continue;
					}
					$pool = ($this->pool)($ctx->biomeAt($x + ($dx << 4), 64, $z + ($dz << 4)));
					if($pool === null){
						continue;
					}
					$slope = $this->slope($ctx, $x + ($dx << 4), $z + ($dz << 4));
					if($slope < $bestSlope){
						$bestSlope = $slope;
						$best = [$x + ($dx << 4), $z + ($dz << 4), $pool];
						if($slope <= $good){
							return $best;
						}
					}
				}
			}
		}
		return $best;
	}

	/** Difference in height across the place of a building; very large in the middle of a lake. */
	private function slope(StructureContext $ctx, int $x, int $z) : int{
		$radius = $this->name === "village" ? 40 : 18;
		$low = $high = $ctx->heightAt($x, $z);
		if($low <= OverworldClimate::SEA_LEVEL){
			return 1000;
		}
		$wet = 0;
		foreach([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dz]){
			$height = $ctx->heightAt($x + $dx * $radius, $z + $dz * $radius);
			if($height <= OverworldClimate::SEA_LEVEL){
				$height = OverworldClimate::SEA_LEVEL;
				++$wet;
			}
			$low = min($low, $height);
			$high = max($high, $height);
		}
		return $wet > 3 ? 1000 : $high - $low;
	}

	/**
	 * Some blocks of the first building that do not occur in nature.
	 *
	 * @param list<JigsawPiece> $pieces
	 * @return list<array{int, int, int, int}>
	 */
	public static function evidence(array $pieces) : array{
		static $natural = ["air" => true, "jigsaw" => true, "structure_block" => true, "structure_void" => true, "dirt" => true, "grass_block" => true, "coarse_dirt" => true, "podzol" => true,
			"sand" => true, "sandstone" => true, "gravel" => true, "stone" => true, "deepslate" => true, "sculk" => true, "snow" => true, "snow_block" => true, "water" => true, "lava" => true,
			"short_grass" => true, "tall_grass" => true, "netherrack" => true, "blackstone" => true, "basalt" => true, "magma_block" => true, "soul_sand" => true];
		foreach($pieces as $piece){
			if(!$piece->isRigid() || $piece->isFeature()){
				continue;
			}
			$found = [];
			foreach(Jigsaw::parts($piece->element) as $part){
				foreach(JavaTemplate::get(VanillaTemplates::name($part["location"]))?->blocks ?? [] as [$bx, $by, $bz, $name, $properties]){
					if(isset($natural[$name]) || ($block = JavaTemplate::block($name, $properties, $piece->rotation)) === null){
						continue;
					}
					[$rx, $rz] = Jigsaw::rotate($bx, $bz, $piece->rotation);
					$found[] = [$piece->x + $rx, $piece->y + $by, $piece->z + $rz, $block->getTypeId()];
				}
			}
			if(count($found) >= 8){
				$step = max(1, intdiv(count($found), 60));
				$result = [];
				for($i = 0; $i < count($found); $i += $step){
					$result[] = $found[$i];
				}
				return $result;
			}
		}
		return [];
	}

	/** Marks the mobs that stand in a template. */
	public static function markMobs(StructureStart $start, string $location, int $x, int $y, int $z, int $rotation) : void{
		foreach(VanillaTemplates::info($location)["mobs"] ?? [] as [$kind, $mx, $my, $mz, $baby]){
			[$mx, $mz] = match($rotation){
				1 => [1 - $mz, $mx],
				2 => [1 - $mx, 1 - $mz],
				3 => [$mz, 1 - $mx],
				default => [$mx, $mz],
			};
			$start->markers["mob:" . $kind . ":" . count($start->markers) . ($baby ? ":baby" : "")] = [(int) floor($x + $mx), (int) floor($y + $my), (int) floor($z + $mz)];
		}
	}

	/** What a trial spawner spawns is fixed by its template, but kept by the world and not by the block here. */
	private function markSpawner(StructureStart $start, JigsawPiece $piece, string $location) : void{
		$mob = match(basename($location)){
			"baby_zombie" => "zombie",
			"poison_skeleton" => "bogged",
			default => basename($location),
		};
		foreach(JavaTemplate::get(VanillaTemplates::name($location))?->blocks ?? [] as [$bx, $by, $bz, $name]){
			if($name === "trial_spawner"){
				[$rx, $rz] = Jigsaw::rotate($bx, $bz, $piece->rotation);
				$start->markers["spawner:" . $mob . ":" . count($start->markers)] = [$piece->x + $rx, $piece->y + $by, $piece->z + $rz];
			}
		}
	}

	/** @param list<JigsawPiece> $pieces */
	private function addTerrain(StructureStart $start, array $pieces, bool $sand) : void{
		//one part per chunk, drawn before the buildings
		$chunks = [];
		$margin = $this->terrain === "encase" ? 1 : 10;
		foreach($pieces as $piece){
			if(!$piece->isRigid() || $piece->isFeature()){
				continue;
			}
			$b = $piece->box;
			for($cx = ($b[0] - $margin) >> 4; $cx <= ($b[3] + $margin) >> 4; ++$cx){
				for($cz = ($b[2] - $margin) >> 4; $cz <= ($b[5] + $margin) >> 4; ++$cz){
					$chunks[$cx . ":" . $cz] ??= [$cx << 4, $cz << 4, $b[1], $b[4]];
				}
			}
		}
		foreach($chunks as [$minX, $minZ, $minY, $maxY]){
			$start->addGround(new StructurePiece($minX, $minY, $minZ, $minX + 15, $maxY, $minZ + 15, function(StructureCanvas $c, Random $r) use ($pieces, $minX, $minZ, $sand) : void{
				match($this->terrain){
					"cavern" => TerrainAdapter::cavern($c, $pieces, $minX, $minZ),
					"encase" => TerrainAdapter::encase($c, $pieces, $minX, $minZ),
					default => TerrainAdapter::level($c, $pieces, $minX, $minZ, $sand),
				};
			}));
		}
	}

	private function draw(StructureCanvas $c, Random $r, JigsawPiece $piece) : void{
		if($piece->isFeature()){
			JigsawFeatures::place($c, $r, VanillaTemplates::name((string) $piece->element["feature"]), $piece->x, $piece->y, $piece->z);
			return;
		}
		foreach(Jigsaw::parts($piece->element) as $part){
			$template = JavaTemplate::get(VanillaTemplates::name($part["location"]));
			if($template !== null){
				self::place($c, $r, $template, $piece->x, $piece->y, $piece->z, $piece->rotation, JigsawProcessors::resolve($part["processors"] ?? []),
					$part["element_type"] === "minecraft:legacy_single_pool_element", !$piece->isRigid());
			}
		}
	}

	/**
	 * Draws a template.
	 * @param list<array<string, mixed>> $processors
	 * @param bool $skipAir keep what is there where the template has air
	 * @param bool $follow follow the ground (streets)
	 * @param array<string, array{string, string|null}> $loot data marker => [loot table, direction of the chest that replaces it or null if a chest stands below it]
	 * @param bool $flood keep the water around blocks that do not fill their place
	 */
	public static function place(StructureCanvas $c, Random $r, JavaTemplate $template, int $x, int $y, int $z, int $rotation, array $processors, bool $skipAir, bool $follow = false, array $loot = [], bool $flood = false) : void{
		$surfaces = [];
		$capped = self::capped($template, $processors, $x, $y, $z);
		$filled = [];
		foreach($loot === [] ? [] : $template->blocks as [$bx, $by, $bz, $name, , $marker]){
			if($name === "structure_block" && isset($loot[$marker]) && $loot[$marker][1] === null){
				$filled[$bx . ":" . ($by - 1) . ":" . $bz] = $loot[$marker][0];
			}
		}
		foreach($template->blocks as $index => [$bx, $by, $bz, $name, $properties, $marker, $nbt]){
			[$rx, $rz] = Jigsaw::rotate($bx, $bz, $rotation);
			$wx = $x + $rx;
			$wz = $z + $rz;
			if($name === "structure_void" || !$c->inside($wx, $wz)){
				continue;
			}
			$table = null;
			if($name === "structure_block"){
				if(!isset($loot[$marker]) || $loot[$marker][1] === null){
					continue;
				}
				[$table, $facing] = $loot[$marker];
				$name = "chest";
				$properties = ["facing" => $facing, "type" => "single"];
			}elseif($name === "chest" && isset($filled[$bx . ":" . $by . ":" . $bz])){
				$table = $filled[$bx . ":" . $by . ":" . $bz];
			}
			if($name === "jigsaw"){
				[$name, $properties] = JigsawProcessors::state($nbt?->getString("final_state", "minecraft:air") ?? "air");
				$nbt = null;
				if($name === "structure_void"){
					continue;
				}
			}
			if($name === "air" && $skipAir){
				continue;
			}
			$wy = $y + $by;
			if($follow){
				$surface = $surfaces[$wx . ":" . $wz] ??= TerrainAdapter::surface($c, $wx, $wz) ?? $wy;
				$wy = $surface + $by;
			}
			$at = $follow ? $surfaces[$wx . ":" . $wz] : $wy;
			$result = JigsawProcessors::apply($processors, $name, $properties, $wx, $wy, $wz, static fn(string $block) : bool => self::worldHas($c, $wx, $at, $wz, $block));
			if($result === null){
				continue;
			}
			[$newName, $properties] = $result;
			if($newName !== $name){
				$nbt = null;
			}
			$name = $newName;
			if(isset($capped[$index])){
				$name = "suspicious_gravel";
				$properties = [];
			}
			if($name === "structure_void"){
				continue;
			}
			$block = JavaTemplate::block($name, $properties, $rotation);
			if($block !== null){
				$wet = ($properties["waterlogged"] ?? "") === "true" || ($flood && $name !== "air" && !$block->isFullCube() && $c->getBlock($wx, $wy, $wz) instanceof Water);
				$c->set($wx, $wy, $wz, $block, $table !== null ? LootTables::chestNbt(self::lootTable($table), $r) : self::tile($name, $properties, $nbt, $rotation, $wx, $wz, $r));
				if($wet){
					$c->setLiquid($wx, $wy, $wz, VanillaBlocks::WATER()->getStateId());
				}
			}
		}
	}

	/**
	 * Archaeology: a limited number of gravel blocks of a piece hides something.
	 * @param list<array<string, mixed>> $processors
	 * @return array<int, true>
	 */
	private static function capped(JavaTemplate $template, array $processors, int $x, int $y, int $z) : array{
		$limit = 0;
		foreach($processors as $processor){
			if(VanillaTemplates::name($processor["processor_type"]) === "capped"){
				$limit += is_array($processor["limit"]) ? (int) ($processor["limit"]["value"] ?? 2) : (int) $processor["limit"];
			}
		}
		if($limit === 0){
			return [];
		}
		$candidates = [];
		foreach($template->blocks as $index => [$bx, $by, $bz, $name]){
			if($name === "gravel"){
				$candidates[] = [JigsawProcessors::chance($x + $bx, $y + $by, $z + $bz, 991), $index];
			}
		}
		usort($candidates, static fn(array $a, array $b) : int => $a[0] <=> $b[0]);
		$result = [];
		foreach(array_slice($candidates, 0, $limit) as [, $index]){
			$result[$index] = true;
		}
		return $result;
	}

	private static function worldHas(StructureCanvas $c, int $x, int $y, int $z, string $block) : bool{
		$there = $c->getBlock($x, $y, $z);
		return match($block){
			"water" => $there instanceof \pocketmine\block\Water,
			"lava" => $there instanceof \pocketmine\block\Lava,
			default => ($wanted = JavaTemplate::block($block, [], 0)) !== null && $wanted->getTypeId() === $there->getTypeId(),
		};
	}

	/** @param array<string, string> $properties */
	private static function tile(string $name, array $properties, ?CompoundTag $nbt, int $rotation, int $x, int $z, Random $r) : ?CompoundTag{
		if(str_starts_with($name, "potted_")){
			$plant = JavaTemplate::pottedPlant($name);
			if($plant === null){
				return null;
			}
			try{
				return CompoundTag::create()->setTag("PlantBlock", GlobalBlockStateHandlers::getSerializer()->serialize($plant->getStateId())->toNbt());
			}catch(\Throwable){
				return null;
			}
		}
		if($nbt === null){
			return null;
		}
		$tile = null;
		$loot = $nbt->getTag("LootTable");
		if($loot instanceof StringTag){
			$slots = match($name){ "dispenser", "dropper" => 9, "hopper" => 5, default => 27 };
			$tile = LootTables::chestNbt(self::lootTable($loot->getValue()), $r, $slots);
		}
		if($name === "chest" || $name === "trapped_chest"){
			$type = $properties["type"] ?? "single";
			$facing = JavaTemplate::facing($properties["facing"] ?? "north", $rotation);
			if($type !== "single" && $facing !== null){
				$other = Facing::rotateY($facing, $type === "left");
				[$dx, , $dz] = Facing::OFFSET[$other];
				$tile = ($tile ?? CompoundTag::create())->setInt("pairx", $x + $dx)->setInt("pairz", $z + $dz);
			}
		}elseif($name === "spawner"){
			$entity = $nbt->getCompoundTag("SpawnData")?->getCompoundTag("entity")?->getString("id", "") ?? "";
			if($entity !== ""){
				$tile = LootTables::spawnerNbt($entity);
			}
		}
		return $tile;
	}

	/** Loot table of BetterPMMP for a loot table of the game. */
	public static function lootTable(string $id) : string{
		$name = basename(VanillaTemplates::name($id));
		if(str_contains($id, "trial_chambers/")){
			$name = "trial_chambers_" . $name;
		}
		if(LootTables::has($name)){
			return $name;
		}
		if(VanillaTemplates::loot($id) !== null){
			return "minecraft:" . basename($id);
		}
		return str_ends_with($name, "_house") ? "village_house" : $name;
	}
}
