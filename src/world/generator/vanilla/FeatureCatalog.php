<?php

/*
 * BetterPMMP - features by the names /place knows
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\block\DoublePlant;
use pocketmine\block\Liquid;
use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;
use pocketmine\world\generator\object\TreeFactory;
use pocketmine\world\generator\object\TreeType;
use function array_keys;
use function str_replace;
use function str_starts_with;
use function substr;

/**
 * Trees, plants, geodes ... of the world generators under the names of the game. Each stands on the block below the
 * position. Only what the generators really build is listed; decorated variants (bee nests, leaf litter) are not.
 */
final class FeatureCatalog{

	/** @var array<string, string> name without "minecraft:" and "_feature" => kind of {@link VanillaFeatures::tree()} */
	private const TREES = [
		"oak_tree" => "oak", "fancy_oak_tree" => "fancy_oak", "birch_tree" => "birch", "super_birch_tree" => "tall_birch",
		"spruce_tree" => "spruce", "pine_tree" => "pine", "mega_spruce_tree" => "mega_spruce", "mega_pine_tree" => "mega_pine",
		"jungle_tree" => "jungle", "undecorated_jungle_tree" => "jungle_plain",
		"fallen_oak_tree" => "fallen_oak", "fallen_birch_tree" => "fallen_birch", "fallen_spruce_tree" => "fallen_spruce", "fallen_jungle_tree" => "fallen_jungle",
		"red_poplar_tree" => "red_poplar", "orange_poplar_tree" => "orange_poplar", "yellow_poplar_tree" => "yellow_poplar", "fallen_poplar_tree" => "fallen_poplar",
	];

	/**
	 * Rules put a feature in several places of a chunk: feature => tries. Rules about grass and flowers put more than one kind.
	 * @var array<string, list<array{string, int}>>
	 */
	private const RULES = [
		"cherry_grove_cherry_tree_feature_rules" => [["cherry_tree", 2]],
		"cherry_grove_after_surface_cherry_tree_feature_rules" => [["cherry_tree", 2]],
		"pale_garden_pale_oak_tree_feature_rules" => [["pale_oak_tree", 6]],
		"mangrove_swamp_mangrove_tree_feature" => [["mangrove_tree", 6]],
		"roofed_forest_surface_roofed_tree_feature_rules" => [["roofed_tree", 8]],
		"grove_spruce_tree_feature" => [["spruce_tree", 5]],
		"grove_pine_tree_feature" => [["pine_tree", 5]],
		"overworld_amethyst_geode_feature" => [["amethyst_geode", 1]],
		"desert_or_swamp_after_surface_fossil_feature" => [["fossil", 1]],
		"plains_surface_tall_grass_feature" => [["tall_grass", 40]],
		"forest_surface_tall_grass_feature" => [["tall_grass", 16]],
		"savanna_surface_tall_grass_feature" => [["tall_grass", 64]],
		"overworld_surface_tall_grass_feature" => [["tall_grass", 16]],
		"plains_first_double_plant_grass_feature" => [["grass_double_plant", 12]],
		"savanna_first_double_plant_grass_feature" => [["grass_double_plant", 12]],
		"plains_first_double_plant_sunflower_feature" => [["sunflower_double_plant", 10]],
		"crimson_fungus_warped_feature" => [["crimson_fungus", 2]],
		"warped_fungus_crimson_feature" => [["warped_fungus", 2]],
	];

	/** @return list<string> */
	public static function names() : array{
		return self::full([
			...array_keys(self::TREES), "savanna_tree", "azalea_tree", "roofed_tree", "pale_oak_tree", "cherry_tree", "mangrove_tree", "swamp_tree", "mega_jungle_tree", "jungle_bush",
			"amethyst_geode", "fossil", "crimson_fungus", "warped_fungus", "tall_grass", "grass_double_plant", "sunflower_double_plant",
		], "_feature");
	}

	/** @return list<string> */
	public static function ruleNames() : array{
		return self::full(array_keys(self::RULES), "");
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function full(array $names, string $suffix) : array{
		$result = [];
		foreach($names as $name){
			$result[] = "minecraft:" . $name . $suffix;
		}
		return $result;
	}

	private static function plain(string $name) : string{
		return str_starts_with($name, "minecraft:") ? substr($name, 10) : $name;
	}

	/**
	 * What builds a feature above the block at (x, y, z); null if there is no such feature.
	 * @phpstan-return (\Closure(BlockWriter, int, int, int, Random) : bool)|null
	 */
	public static function get(string $name) : ?\Closure{
		$name = str_replace("_feature", "", self::plain($name));
		if(isset(self::TREES[$name])){
			$kind = self::TREES[$name];
			return self::onGround(static fn(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool => VanillaFeatures::tree($w, $x, $y, $z, $kind, $r));
		}
		return match($name){
			"savanna_tree" => self::onGround(self::object(TreeType::ACACIA)),
			"azalea_tree" => self::onGround(self::object(TreeType::AZALEA)),
			"crimson_fungus" => self::onGround(self::object(TreeType::CRIMSON)),
			"warped_fungus" => self::onGround(self::object(TreeType::WARPED)),
			"roofed_tree" => self::onGround(VanillaFeatures::darkOak(...)),
			"pale_oak_tree" => self::onGround(VanillaFeatures::paleOak(...)),
			"cherry_tree" => self::onGround(VanillaFeatures::cherry(...)),
			"mangrove_tree" => self::onGround(VanillaFeatures::mangrove(...)),
			"swamp_tree" => self::onGround(VanillaFeatures::swampOak(...)),
			"mega_jungle_tree" => self::onGround(VanillaFeatures::megaJungle(...)),
			"jungle_bush" => self::onGround(static function(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
				VanillaFeatures::jungleBush($w, $x, $y, $z, $r);
				return true;
			}),
			"amethyst_geode" => static function(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
				(new UndergroundFeatures())->geode($w, $x, $y, $z, $r);
				return true;
			},
			"fossil" => static function(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
				(new UndergroundFeatures())->fossil($w, $x, $y, $z, $r);
				return true;
			},
			"tall_grass" => self::onGround(static function(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool{
				$w->setBlock($x, $y + 1, $z, VanillaBlocks::TALL_GRASS());
				return true;
			}),
			"grass_double_plant" => self::onGround(self::doublePlant(VanillaBlocks::DOUBLE_TALLGRASS())),
			"sunflower_double_plant" => self::onGround(self::doublePlant(VanillaBlocks::SUNFLOWER())),
			default => null,
		};
	}

	/**
	 * What does the work of a feature rule in the chunk of (x, y, z); null if there is no such rule.
	 * @phpstan-return (\Closure(BlockWriter, int, int, int, Random) : bool)|null
	 */
	public static function rule(string $name) : ?\Closure{
		$rule = self::RULES[self::plain($name)] ?? null;
		if($rule === null){
			return null;
		}
		return static function(BlockWriter $w, int $x, int $y, int $z, Random $r) use ($rule) : bool{
			$any = false;
			foreach($rule as [$name, $tries]){
				$feature = self::get($name);
				$buried = $name === "amethyst_geode" || $name === "fossil";
				for($i = 0; $i < $tries && $feature !== null; ++$i){
					$fx = (($x >> 4) << 4) + $r->nextBoundedInt(16);
					$fz = (($z >> 4) << 4) + $r->nextBoundedInt(16);
					$fy = $buried ? $y : self::ground($w, $fx, $y, $fz);
					$any = ($fy !== null && $feature($w, $fx, $fy, $fz, $r)) || $any;
				}
			}
			return $any;
		};
	}

	/** The ground of a column near a height: a solid block with room above it. */
	private static function ground(BlockWriter $w, int $x, int $y, int $z) : ?int{
		for($distance = 0; $distance <= 16; ++$distance){
			foreach([$y + $distance, $y - $distance] as $at){
				$block = $w->getBlock($x, $at, $z);
				if($block->isSolid() && !VanillaTrees::isLeaves($block) && self::free($w, $x, $at + 1, $z)){
					return $at;
				}
			}
		}
		return null;
	}

	private static function free(BlockWriter $w, int $x, int $y, int $z) : bool{
		$block = $w->getBlock($x, $y, $z);
		return !$block->isSolid() && !$block instanceof Liquid;
	}

	/**
	 * @phpstan-param \Closure(BlockWriter, int, int, int, Random) : bool $feature
	 * @phpstan-return \Closure(BlockWriter, int, int, int, Random) : bool
	 */
	private static function onGround(\Closure $feature) : \Closure{
		return static fn(BlockWriter $w, int $x, int $y, int $z, Random $r) : bool =>
			$w->getBlock($x, $y, $z)->isSolid() && self::free($w, $x, $y + 1, $z) && $feature($w, $x, $y, $z, $r);
	}

	/** @phpstan-return \Closure(BlockWriter, int, int, int, Random) : bool */
	private static function object(TreeType $type) : \Closure{
		return static function(BlockWriter $w, int $x, int $y, int $z, Random $r) use ($type) : bool{
			$transaction = TreeFactory::get($r, $type)?->getBlockTransaction($w->getWorld(), $x, $y + 1, $z, $r);
			foreach($transaction?->getBlocks() ?? [] as [$bx, , $bz]){
				if(!$w->isAvailable($bx, $bz)){
					return false;
				}
			}
			return $transaction !== null && $transaction->apply();
		};
	}

	/** @phpstan-return \Closure(BlockWriter, int, int, int, Random) : bool */
	private static function doublePlant(DoublePlant $plant) : \Closure{
		return static function(BlockWriter $w, int $x, int $y, int $z, Random $r) use ($plant) : bool{
			if(!self::free($w, $x, $y + 2, $z)){
				return false;
			}
			$w->setBlock($x, $y + 1, $z, (clone $plant)->setTop(false));
			$w->setBlock($x, $y + 2, $z, (clone $plant)->setTop(true));
			return true;
		};
	}
}
