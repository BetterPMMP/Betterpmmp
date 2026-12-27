<?php

/*
 * BetterPMMP - igloos, shipwrecks, ocean ruins and ruined portals built from the game's own templates.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Liquid;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds as B;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\BlockWriter;
use function count;
use function in_array;
use function intdiv;
use function max;

/**
 * Structures that consist of one or a few templates (see {@link VanillaTemplates}). Placement numbers are those of
 * the game; without the templates {@link Igloo}, {@link Shipwreck}, {@link OceanRuin} and {@link RuinedPortal} are used.
 */
final class TemplateStructure extends SimpleStructure{
	private const OCEANS = [B::OCEAN, B::DEEP_OCEAN, B::COLD_OCEAN, B::DEEP_COLD_OCEAN, B::LUKEWARM_OCEAN, B::DEEP_LUKEWARM_OCEAN, B::WARM_OCEAN, B::FROZEN_OCEAN, B::DEEP_FROZEN_OCEAN];
	private const WARM = [B::WARM_OCEAN, B::LUKEWARM_OCEAN, B::DEEP_LUKEWARM_OCEAN];

	/**
	 * @param int[] $biomes
	 * @phpstan-param \Closure(StructureContext, int, int, Random, StructureStart) : void $build
	 */
	private function __construct(string $name, int $spacing, int $separation, int $salt, int $radius, array $biomes, private \Closure $build){
		parent::__construct($name, $spacing, $separation, $salt, $radius, $biomes);
	}

	protected function layout(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : bool{
		($this->build)($ctx, $x, $z, $random, $start);
		return !$start->isEmpty();
	}

	public static function igloo() : self{
		$biomes = [B::ICE_PLAINS, B::COLD_TAIGA, B::SNOWY_SLOPES];
		return new self("igloo", 32, 8, 14357618, 2 + self::SEARCH, $biomes, static function(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) use ($biomes) : void{
			[$x, $z] = self::levelPlace($ctx, $x, $z, 6, $biomes);
			self::buildIgloo($ctx, $x, $z, $random, $start);
		});
	}

	private static function buildIgloo(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : void{
		$rotation = $random->nextBoundedInt(4);
		$y = self::averageLevel($ctx, $x - 4, $z - 4, $x + 4, $z + 4);
		$at = static function(string $name, int $dx, int $dy, int $dz, array $loot = []) use ($start, $random, $x, $y, $z, $rotation) : void{
			[$rx, $rz] = Jigsaw::rotate($dx, $dz, $rotation);
			self::part($start, $random, "igloo/$name", $x + $rx, $y + $dy, $z + $rz, $rotation, loot: $loot, skipAir: false, mobs: []);
		};
		$depth = $random->nextBoolean() ? 4 + $random->nextBoundedInt(8) : 0;
		$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => "igloo/top"], $x, $y, $z, $rotation);
		self::levelGround($start, $box, false);
		$at("top", 0, 0, 0);
		if($depth === 0){
			//no cellar, so no trapdoor
			[$rx, $rz] = Jigsaw::rotate(3, 5, $rotation);
			$start->add(new StructurePiece($x + $rx, $y, $z + $rz, $x + $rx, $y, $z + $rz, static fn(StructureCanvas $c, Random $r) => $c->set($x + $rx, $y, $z + $rz, VanillaBlocks::SNOW()), 0));
			return;
		}
		$at("bottom", 0, -3 - $depth * 3, -2, ["chest" => ["igloo_chest", null]]);
		for($i = 0; $i < $depth - 1; ++$i){
			$at("middle", 2, -3 - $i * 3, 4);
		}
	}

	public static function shipwreck() : self{
		return new self("shipwreck", 24, 4, 165745295, 3, [...self::OCEANS, B::BEACH, B::COLD_BEACH], static function(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : void{
			$beached = !in_array($ctx->biomeAt($x, 64, $z), self::OCEANS, true);
			$shapes = ["with_mast", "rightsideup_full", "rightsideup_fronthalf", "rightsideup_backhalf"];
			if(!$beached){
				foreach(["upsidedown", "sideways"] as $side){
					foreach(["full", "fronthalf", "backhalf"] as $half){
						$shapes[] = $side . "_" . $half;
					}
				}
			}
			$name = "shipwreck/" . $shapes[$random->nextBoundedInt(count($shapes))] . ($random->nextBoolean() ? "_degraded" : "");
			$rotation = $random->nextBoundedInt(4);
			$size = VanillaTemplates::info($name)["size"] ?? [9, 9, 28];
			[$ox, $oz] = Jigsaw::rotate(intdiv($size[0], 2), intdiv($size[2], 2), $rotation);
			$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => $name], $x - $ox, 0, $z - $oz, $rotation);
			$y = $beached
				? self::groundLevel($ctx, $box[0], $box[2], $box[3], $box[5]) - intdiv($size[1], 2) - $random->nextBoundedInt(3)
				: self::averageLevel($ctx, $box[0], $box[2], $box[3], $box[5]) + 1;
			self::part($start, $random, $name, $x - $ox, $y, $z - $oz, $rotation, loot: [
				"supply_chest" => ["shipwreck_supply", null],
				"map_chest" => ["shipwreck_map", null],
				"treasure_chest" => ["shipwreck_treasure", null],
			], mobs: []);
		});
	}

	public static function oceanRuin() : self{
		return new self("ocean_ruin", 20, 8, 14357621, 3, self::OCEANS, static function(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) : void{
			$warm = in_array($ctx->biomeAt($x, 64, $z), self::WARM, true);
			$ruin = static function(int $x, int $z, bool $big) use ($ctx, $warm, $random, $start) : void{
				$rotation = $random->nextBoundedInt(4);
				if($warm){
					$number = $big ? 4 + $random->nextBoundedInt(4) : 1 + $random->nextBoundedInt(8);
					$layers = [($big ? "big_warm_" : "warm_") . $number => $big ? 0.9 : 0.8];
				}else{
					$number = $big ? [1, 2, 3, 8][$random->nextBoundedInt(4)] : 1 + $random->nextBoundedInt(8);
					$prefix = $big ? "big_" : "";
					$layers = [$prefix . "brick_" . $number => $big ? 0.9 : 0.8, $prefix . "cracked_" . $number => 0.7, $prefix . "mossy_" . $number => 0.5];
				}
				$y = null;
				foreach($layers as $name => $integrity){
					$name = "underwater_ruin/" . $name;
					if($y === null){
						$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => $name], $x, 0, $z, $rotation);
						$y = self::groundLevel($ctx, $box[0], $box[2], $box[3], $box[5]);
						if($y > 54 && !$ctx->forced){
							return; //too shallow
						}
					}
					self::part($start, $random, $name, $x, $y, $z, $rotation, [self::rot($integrity)], ["chest" => [$big ? "underwater_ruin_big" : "underwater_ruin_small", "north"]]);
				}
			};
			$big = $random->nextBoundedInt(10) < 3;
			$ruin($x, $z, $big);
			if($big && $random->nextBoundedInt(10) < 9){
				//smaller ruins around it
				$spots = [[-24, -20], [-24, 2], [-20, 22], [2, -24], [4, 24], [24, -18], [22, 4], [24, 24]];
				for($i = 4 + $random->nextBoundedInt(5); $i > 0; --$i){
					$index = $random->nextBoundedInt(count($spots));
					[$dx, $dz] = $spots[$index];
					$spots[$index] = $spots[count($spots) - 1];
					unset($spots[count($spots) - 1]);
					$ruin($x + $dx + $random->nextRange(-3, 3), $z + $dz + $random->nextRange(-3, 3), false);
				}
			}
		});
	}

	public static function ruinedPortal(bool $nether = false) : self{
		return new self($nether ? "ruined_portal_nether" : "ruined_portal", 40, 15, 34222645 + ($nether ? 1 : 0), 2 + self::SEARCH, [], static function(StructureContext $ctx, int $x, int $z, Random $random, StructureStart $start) use ($nether) : void{
			$biome = $ctx->biomeAt($x, 64, $z);
			$ocean = !$nether && in_array($biome, self::OCEANS, true);
			$jungle = !$nether && in_array($biome, [B::JUNGLE, B::BAMBOO_JUNGLE, B::JUNGLE_EDGE], true);
			$swamp = !$nether && in_array($biome, [B::SWAMPLAND, B::MANGROVE_SWAMP], true);
			$dry = !$nether && !$ocean && !$swamp;
			if($dry){
				[$x, $z] = self::levelPlace($ctx, $x, $z, 7, []);
			}
			$cold = !$nether && in_array($biome, [B::ICE_PLAINS, B::COLD_TAIGA, B::SNOWY_SLOPES, B::FROZEN_PEAKS, B::GROVE, B::JAGGED_PEAKS, B::FROZEN_OCEAN, B::DEEP_FROZEN_OCEAN], true);
			$giant = $random->nextBoundedInt(20) === 0;
			$name = "ruined_portal/" . ($giant ? "giant_portal_" . (1 + $random->nextBoundedInt(3)) : "portal_" . (1 + $random->nextBoundedInt(10)));
			$rotation = $random->nextBoundedInt(4);
			$size = VanillaTemplates::info($name)["size"] ?? [10, 10, 10];
			[$ox, $oz] = Jigsaw::rotate(intdiv($size[0], 2), intdiv($size[2], 2), $rotation);
			$box = Jigsaw::box(["element_type" => "minecraft:single_pool_element", "location" => $name], $x - $ox, 0, $z - $oz, $rotation);
			$y = $nether ? 32 + $random->nextBoundedInt(50) : ($dry ? self::averageLevel($ctx, $box[0], $box[2], $box[3], $box[5]) : self::groundLevel($ctx, $box[0], $box[2], $box[3], $box[5]));
			if($biome === B::DESERT){
				$y -= intdiv($size[1], 3); //half buried
			}elseif($dry){
				self::levelGround($start, [$box[0], $y, $box[2], $box[3], $y + $size[1] - 1, $box[5]], false);
			}
			$rules = [
				self::rule("gold_block", 0.3, "air"),
				$ocean || $swamp ? self::rule("lava", 1.0, "magma_block") : self::rule("lava", $cold ? 1.0 : 0.2, $cold ? "netherrack" : "magma_block"),
			];
			if(!$cold){
				$rules[] = self::rule("netherrack", 0.07, "magma_block");
			}
			$age = $jungle ? 0.8 : ($swamp ? 0.5 : 0.2);
			$processors = [
				["processor_type" => "rule", "rules" => $rules],
				["processor_type" => "rule", "rules" => [
					self::rule("stone_bricks", 0.5 * $age, "mossy_stone_bricks"),
					self::rule("stone_bricks", 0.25, "cracked_stone_bricks"),
					self::rule("obsidian", 0.15, "crying_obsidian"),
				]],
			];
			$foot = [($box[0] + $box[3]) / 2, ($box[2] + $box[5]) / 2, max($box[3] - $box[0], $box[5] - $box[2]) / 2];
			$start->addGround(new StructurePiece($box[0] - 4, $y - 8, $box[2] - 4, $box[3] + 4, $y + 4, $box[5] + 4, static function(StructureCanvas $c, Random $r) use ($box, $foot, $y, $nether, $cold, $jungle) : void{
				self::spread($c, $box, $foot, $y, $nether, $cold, $jungle);
			}, 0));
			self::part($start, $random, $name, $x - $ox, $y, $z - $oz, $rotation, $processors, skipAir: !$nether, mobs: []);
		});
	}

	/**
	 * Netherrack that has grown into the ground around a portal.
	 *
	 * @param array{int, int, int, int, int, int} $box
	 * @param array{float, float, float} $foot middle and half width of the portal
	 */
	private static function spread(StructureCanvas $c, array $box, array $foot, int $y, bool $nether, bool $cold, bool $leaves) : void{
		$netherrack = VanillaBlocks::NETHERRACK();
		$magma = VanillaBlocks::MAGMA();
		$leaf = VanillaBlocks::JUNGLE_LEAVES()->setNoDecay(true);
		for($x = $box[0] - 4; $x <= $box[3] + 4; ++$x){
			for($z = $box[2] - 4; $z <= $box[5] + 4; ++$z){
				if(!$c->inside($x, $z)){
					continue;
				}
				$distance = (($x - $foot[0]) ** 2 + ($z - $foot[1]) ** 2) ** 0.5;
				$chance = 1 - max(0, $distance - $foot[2] * 0.6) / ($foot[2] * 0.4 + 4);
				if(JigsawProcessors::chance($x, 0, $z, 91) >= $chance){
					continue;
				}
				$top = $nether ? $y : TerrainAdapter::surface($c, $x, $z, false);
				if($top === null || $top > $y + 4 || $top < $y - 6){
					continue;
				}
				$c->set($x, $top, $z, !$cold && JigsawProcessors::chance($x, 1, $z, 92) < 0.07 ? $magma : $netherrack);
				if($nether || JigsawProcessors::chance($x, 2, $z, 93) < 0.5){
					$depth = $nether ? 8 : 3;
					for($i = 1; $i <= $depth; ++$i){
						$below = $c->getBlock($x, $top - $i, $z);
						if($nether && $below->isSolid()){
							break;
						}
						$c->set($x, $top - $i, $z, $netherrack);
					}
				}
				if($leaves && $c->isAir($x, $top + 1, $z) && JigsawProcessors::chance($x, 3, $z, 94) < 0.2){
					$c->set($x, $top + 1, $z, $leaf);
				}
			}
		}
	}

	/** @return array<string, mixed> */
	private static function rule(string $block, float $chance, string $to) : array{
		return ["input_predicate" => ["predicate_type" => "minecraft:random_block_match", "block" => "minecraft:" . $block, "probability" => $chance],
			"location_predicate" => ["predicate_type" => "minecraft:always_true"], "output_state" => "minecraft:" . $to];
	}

	/** @return array<string, mixed> */
	private static function rot(float $integrity) : array{
		return ["processor_type" => "minecraft:block_rot", "integrity" => $integrity];
	}

	/**
	 * Adds a template to a start.
	 *
	 * @param list<array<string, mixed>> $processors
	 * @param array<string, array{string, string|null}> $loot see {@link JigsawStructure::place()}
	 * @param array<string, string> $mobs data marker => mob
	 * @param bool $mirror east and west swapped before turning
	 */
	public static function part(StructureStart $start, Random $random, string $name, int $x, int $y, int $z, int $rotation, array $processors = [], array $loot = [], bool $skipAir = true, array $mobs = ["drowned" => "drowned"], bool $mirror = false) : void{
		//the blocks are only needed when the part is drawn; laying it out must stay cheap, it also happens on the main thread
		if(VanillaTemplates::info($name) === null && JavaTemplate::get($name) === null){
			return;
		}
		$element = ["element_type" => "minecraft:single_pool_element", "location" => $name, "projection" => "rigid"];
		$box = Jigsaw::box($element, $x, $y, $z, $rotation);
		$start->templateNames[$name] = true;
		if($start->evidence === null){
			$start->templates = true;
			$first = new JigsawPiece($element, $x, $y, $z, $rotation, $box, 0);
			$start->evidence = static fn() : array => JigsawStructure::evidence([$first]);
		}
		$start->add(new StructurePiece($box[0], $box[1], $box[2], $box[3], $box[4], $box[5], static function(StructureCanvas $c, Random $r) use ($name, $x, $y, $z, $rotation, $processors, $loot, $skipAir, $mirror) : void{
			$template = JavaTemplate::get($name);
			if($mirror){
				$template = $template?->mirrored();
			}
			if($template !== null){
				JigsawStructure::place($c, $r, $template, $x, $y, $z, $rotation, $processors, $skipAir, false, $loot, true);
			}
		}, $random->nextInt()));
		JigsawStructure::markMobs($start, $name, $x, $y, $z, $rotation);
		foreach($mobs === [] ? [] : self::dataMarkers($name) as [$bx, $by, $bz, $marker]){
			if(isset($mobs[$marker])){
				if($mirror){
					$bx = (VanillaTemplates::info($name)["size"][0] ?? 1) - 1 - $bx;
				}
				[$rx, $rz] = Jigsaw::rotate($bx, $bz, $rotation);
				$start->markers["mob:" . $mobs[$marker] . ":" . count($start->markers)] = [$x + $rx, $y + $by, $z + $rz];
			}
		}
	}

	/** @var array<string, list<array{int, int, int, string}>> template => its data markers; the template itself may leave the cache */
	private static array $dataMarkers = [];

	/** @return list<array{int, int, int, string}> */
	private static function dataMarkers(string $name) : array{
		if(!isset(self::$dataMarkers[$name])){
			$list = [];
			foreach(JavaTemplate::get($name)->blocks ?? [] as [$bx, $by, $bz, $block, , $marker]){
				if($block === "structure_block"){
					$list[] = [$bx, $by, $bz, $marker];
				}
			}
			self::$dataMarkers[$name] = $list;
		}
		return self::$dataMarkers[$name];
	}

	/**
	 * Draws a small template at once, for decorations (fossils, wells). The lowest layer is put at $y.
	 *
	 * @param float $integrity share of the blocks that are placed
	 * @param bool $inGround only replace natural solid ground (underground fossils)
	 */
	public static function stamp(BlockWriter $w, Random $r, string $name, int $x, int $y, int $z, int $rotation, float $integrity = 1.0, bool $inGround = false) : bool{
		$template = JavaTemplate::get($name);
		if($template === null){
			return false;
		}
		foreach($template->blocks as [$bx, $by, $bz, $block, $properties]){
			if($block === "air" || $block === "structure_block" || $block === "structure_void" || ($integrity < 1.0 && $r->nextFloat() >= $integrity)){
				continue;
			}
			[$rx, $rz] = Jigsaw::rotate($bx - intdiv($template->sizeX, 2), $bz - intdiv($template->sizeZ, 2), $rotation);
			if($inGround){
				$there = $w->getBlock($x + $rx, $y + $by, $z + $rz);
				if(!$there->isSolid() || $there instanceof Liquid || \pocketmine\world\generator\vanilla\VanillaTrees::isLeaves($there)){
					continue;
				}
			}
			$state = JavaTemplate::block($block, $properties, $rotation);
			if($state !== null){
				$w->setBlock($x + $rx, $y + $by, $z + $rz, $state);
			}
		}
		return true;
	}
}
