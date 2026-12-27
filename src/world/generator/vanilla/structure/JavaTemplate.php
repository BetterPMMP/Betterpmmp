<?php

/*
 * BetterPMMP - vanilla structure templates (structure NBT) and their blocks.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\block\Block;
use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\utils\BellAttachmentType;
use pocketmine\block\utils\CopperOxidation;
use pocketmine\block\utils\DirtType;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\utils\LeverFacing;
use pocketmine\block\utils\MobHeadType;
use pocketmine\block\utils\SlabType;
use pocketmine\block\utils\StairShape;
use pocketmine\block\utils\WallConnectionType;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use function array_key_exists;
use function array_key_first;
use function constant;
use function count;
use function dirname;
use function file_get_contents;
use function gzdecode;
use function implode;
use function is_file;
use function ksort;
use function max;
use function method_exists;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function strtr;
use function strtoupper;
use function substr;

/**
 * A vanilla structure template: the blocks of one building part, read from the structure NBT file the
 * game itself uses (resources/structures). Blocks are kept by their Java name and properties and turned
 * into blocks of this server when they are placed, already rotated.
 */
final class JavaTemplate{

	/** @var array<string, ?JavaTemplate> */
	private static array $cache = [];
	/** @var array<string, ?Block> */
	private static array $blockCache = [];

	/**
	 * @param list<array{int, int, int, string, array<string, string>, string, ?CompoundTag}> $blocks [x, y, z, name, properties, data marker, tile]
	 */
	private function __construct(
		public readonly int $sizeX,
		public readonly int $sizeY,
		public readonly int $sizeZ,
		public readonly array $blocks
	){}

	/** Parsed templates kept in memory (per thread). */
	private const CACHE_LIMIT = 96;

	/** Loads a template by its name in the game, for example "end_city/ship" (from Mojang's files or resources/structures). */
	public static function get(string $name) : ?self{
		if(array_key_exists($name, self::$cache)){
			return self::$cache[$name];
		}
		if(count(self::$cache) >= self::CACHE_LIMIT){
			unset(self::$cache[array_key_first(self::$cache)]);
		}
		$dir = VanillaTemplates::dir();
		$template = $dir !== null ? self::read($dir . "/structure/" . $name . ".nbt") : null;
		return self::$cache[$name] = $template ?? self::read(dirname(__DIR__, 5) . "/resources/structures/" . $name . ".nbt");
	}

	private ?self $mirrored = null;

	/** The same template seen in a mirror: east and west are swapped. */
	public function mirrored() : self{
		if($this->mirrored === null){
			$blocks = [];
			$known = [];
			foreach($this->blocks as [$x, $y, $z, $name, $properties, $marker, $tile]){
				$key = $name . "|" . implode("|", $properties);
				$blocks[] = [$this->sizeX - 1 - $x, $y, $z, $name, $known[$key] ??= self::mirrorProperties($properties), $marker, $tile];
			}
			$this->mirrored = new self($this->sizeX, $this->sizeY, $this->sizeZ, $blocks);
		}
		return $this->mirrored;
	}

	/** @param array<string, string> $p @return array<string, string> */
	private static function mirrorProperties(array $p) : array{
		$result = $p;
		foreach($p as $key => $value){
			$result[$key] = match($key){
				"facing" => strtr($value, ["east" => "west", "west" => "east"]),
				"shape" => strtr($value, ["left" => "right", "right" => "left", "east" => "west", "west" => "east"]),
				"hinge", "type" => strtr($value, ["left" => "right", "right" => "left"]),
				"rotation" => (string) ((16 - (int) $value) % 16),
				default => $value,
			};
		}
		foreach(["east" => "west", "west" => "east"] as $from => $to){
			if(isset($p[$from])){
				$result[$to] = $p[$from];
			}
		}
		return $result;
	}

	private static function read(string $path) : ?self{
		if(!is_file($path)){
			return null;
		}
		$compressed = @file_get_contents($path);
		$decoded = $compressed === false ? false : @gzdecode($compressed);
		if($decoded === false){
			return null;
		}
		try{
			$root = (new BigEndianNbtSerializer())->read($decoded)->mustGetCompoundTag();
			$size = [];
			foreach($root->getListTag("size") ?? [] as $dimension){
				$size[] = (int) $dimension->getValue();
			}
			if(count($size) !== 3){
				return null;
			}
			$palette = [];
			foreach($root->getListTag("palette") ?? $root->getListTag("palettes")?->get(0) ?? [] as $entry){
				$name = "minecraft:air";
				$properties = [];
				if($entry instanceof CompoundTag){
					//old files: Name/Properties, files since 26.1: id/properties
					$nameTag = $entry->getTag("Name") ?? $entry->getTag("id");
					if($nameTag instanceof StringTag){
						$name = $nameTag->getValue();
					}
					foreach($entry->getCompoundTag("Properties") ?? $entry->getCompoundTag("properties") ?? [] as $key => $value){
						if($value instanceof StringTag){
							$properties[(string) $key] = $value->getValue();
						}
					}
				}
				ksort($properties);
				$palette[] = [str_starts_with($name, "minecraft:") ? substr($name, 10) : $name, $properties];
			}
			$blocks = [];
			foreach($root->getListTag("blocks") ?? [] as $entry){
				if(!$entry instanceof CompoundTag){
					continue;
				}
				$pos = [];
				foreach($entry->getListTag("pos") ?? [] as $coordinate){
					$pos[] = (int) $coordinate->getValue();
				}
				$state = $entry->getInt("state", -1);
				if(count($pos) !== 3 || !isset($palette[$state])){
					continue;
				}
				$marker = "";
				$nbt = $entry->getCompoundTag("nbt");
				if($nbt !== null && $palette[$state][0] === "structure_block" && ($metadata = $nbt->getTag("metadata")) instanceof StringTag){
					$marker = $metadata->getValue();
				}
				$blocks[] = [$pos[0], $pos[1], $pos[2], $palette[$state][0], $palette[$state][1], $marker, $nbt];
			}
			return new self($size[0], $size[1], $size[2], $blocks);
		}catch(\Throwable){
			return null;
		}
	}

	/** A horizontal Java direction turned clockwise by quarter turns, as a Facing; other names are returned as they are. */
	public static function facing(string $name, int $rotation) : ?int{
		$facing = match($name){
			"north" => Facing::NORTH,
			"east" => Facing::EAST,
			"south" => Facing::SOUTH,
			"west" => Facing::WEST,
			"up" => Facing::UP,
			"down" => Facing::DOWN,
			default => null,
		};
		if($facing === null || Facing::axis($facing) === Axis::Y){
			return $facing;
		}
		for($i = $rotation & 3; $i > 0; --$i){
			$facing = Facing::rotateY($facing, true);
		}
		return $facing;
	}

	/**
	 * The block of this server for a Java block, turned clockwise by quarter turns; null if it has none.
	 * @param array<string, string> $properties
	 */
	public static function block(string $name, array $properties, int $rotation) : ?Block{
		$rotation &= 3;
		$key = $name . "|" . $rotation;
		foreach($properties as $property => $value){
			$key .= "|" . $property . "=" . $value;
		}
		if(array_key_exists($key, self::$blockCache)){
			return self::$blockCache[$key];
		}
		try{
			$block = self::create($name, $properties, $rotation);
		}catch(\Throwable){
			$block = null;
		}
		return self::$blockCache[$key] = $block;
	}

	/** Java block names whose blocks have another name here. */
	private const NAMES = [
		"air" => "AIR", "cave_air" => "AIR", "void_air" => "AIR", "purpur_block" => "PURPUR", "grass_block" => "GRASS", "dirt_path" => "GRASS_PATH", "short_grass" => "TALL_GRASS",
		"tall_grass" => "DOUBLE_TALLGRASS", "snow" => "SNOW_LAYER", "snow_block" => "SNOW", "terracotta" => "HARDENED_CLAY", "hay_block" => "HAY_BALE",
		"coal_block" => "COAL", "diamond_block" => "DIAMOND", "gold_block" => "GOLD", "iron_block" => "IRON", "emerald_block" => "EMERALD", "lapis_block" => "LAPIS_LAZULI",
		"redstone_block" => "REDSTONE", "netherite_block" => "NETHERITE", "copper_block" => "COPPER", "magma_block" => "MAGMA", "quartz_block" => "QUARTZ", "resin_block" => "RESIN",
		"raw_gold_block" => "RAW_GOLD", "raw_iron_block" => "RAW_IRON", "raw_copper_block" => "RAW_COPPER", "amethyst_block" => "AMETHYST", "bone_block" => "BONE_BLOCK",
		"wall_torch" => "TORCH", "soul_wall_torch" => "SOUL_TORCH", "redstone_wall_torch" => "REDSTONE_TORCH", "repeater" => "REDSTONE_REPEATER", "comparator" => "REDSTONE_COMPARATOR",
		"vine" => "VINES", "sugar_cane" => "SUGARCANE", "cocoa" => "COCOA_POD", "iron_chain" => "CHAIN", "spawner" => "MONSTER_SPAWNER", "attached_melon_stem" => "MELON_STEM",
		"attached_pumpkin_stem" => "PUMPKIN_STEM", "infested_stone_bricks" => "INFESTED_STONE_BRICK", "infested_mossy_stone_bricks" => "INFESTED_MOSSY_STONE_BRICK",
		"infested_cracked_stone_bricks" => "INFESTED_CRACKED_STONE_BRICK", "infested_chiseled_stone_bricks" => "INFESTED_CHISELED_STONE_BRICK", "jack_o_lantern" => "LIT_PUMPKIN",
		"damaged_anvil" => "ANVIL", "chipped_anvil" => "ANVIL", "coarse_dirt" => "DIRT", "powered_rail" => "POWERED_RAIL", "nether_bricks" => "NETHER_BRICKS",
		"light_weighted_pressure_plate" => "WEIGHTED_PRESSURE_PLATE_LIGHT", "heavy_weighted_pressure_plate" => "WEIGHTED_PRESSURE_PLATE_HEAVY", "small_dripleaf" => "SMALL_DRIPLEAF",
		"rooted_dirt" => "DIRT", "lava_cauldron" => "LAVA_CAULDRON", "note_block" => "NOTE_BLOCK", "nether_quartz_ore" => "NETHER_QUARTZ_ORE", "prismarine_brick_stairs" => "PRISMARINE_BRICKS_STAIRS",
		"prismarine_brick_slab" => "PRISMARINE_BRICKS_SLAB", "bricks" => "BRICKS", "cobweb" => "COBWEB", "melon" => "MELON",
	];
	/** Names with a colour in front: suffix => block. */
	private const DYED = [
		"_stained_glass_pane" => "STAINED_GLASS_PANE", "_stained_glass" => "STAINED_GLASS", "_glazed_terracotta" => "GLAZED_TERRACOTTA", "_terracotta" => "STAINED_CLAY",
		"_concrete_powder" => "CONCRETE_POWDER", "_concrete" => "CONCRETE", "_wool" => "WOOL", "_carpet" => "CARPET", "_bed" => "BED", "_candle" => "DYED_CANDLE",
		"_wall_banner" => "WALL_BANNER", "_banner" => "BANNER", "_shulker_box" => "DYED_SHULKER_BOX",
	];

	private static function color(string $name) : ?DyeColor{
		foreach(DyeColor::cases() as $color){
			if(strtolower($color->name) === $name){
				return $color;
			}
		}
		return null;
	}

	/** Bedrock's names of the horizontal directions. */
	private static function cardinal(?int $facing) : string{
		return match($facing){
			Facing::EAST => "east",
			Facing::SOUTH => "south",
			Facing::WEST => "west",
			default => "north",
		};
	}

	/** The plant of a flower pot ("potted_poppy"), which is stored in the tile of the pot. */
	public static function pottedPlant(string $name) : ?Block{
		if(!str_starts_with($name, "potted_")){
			return null;
		}
		return self::block(substr($name, 7), [], 0);
	}

	/**
	 * Blocks kept with their Bedrock state.
	 * @param array<string, string> $p
	 */
	private static function createExtra(string $name, array $p, ?int $facing, ?int $axis) : ?Block{
		$name = match($name){
			"target" => "target",
			"piston_head" => ($p["type"] ?? "normal") === "sticky" ? "sticky_piston_arm_collision" : "piston_arm_collision",
			"tall_seagrass" => "seagrass",
			default => $name,
		};
		$block = ExtraVanillaBlocks::get("minecraft:" . $name);
		if($block === null){
			return null;
		}
		$known = $block->getStateData()->getStates();
		$want = [];
		foreach($known as $key => $tag){
			$value = match($key){
				"minecraft:cardinal_direction" => self::cardinal($facing),
				"direction" => match($facing){ Facing::WEST => 1, Facing::NORTH => 2, Facing::EAST => 3, default => 0 },
				//Bedrock pistons count the sides the other way round
				"facing_direction" => str_contains($name, "piston") && $facing !== null && Facing::axis($facing) !== Axis::Y ? Facing::opposite($facing) : $facing,
				"weirdo_direction" => match($facing){ Facing::WEST => 1, Facing::SOUTH => 2, Facing::NORTH => 3, default => 0 },
				"pillar_axis" => match($axis){ Axis::X => "x", Axis::Z => "z", default => "y" },
				"attachment" => match($p["face"] ?? "floor"){ "wall" => "side", "ceiling" => "hanging", default => "standing" },
				"composter_fill_level" => (int) ($p["level"] ?? 0),
				"triggered_bit" => ($p["triggered"] ?? "") === "true",
				"creaking_heart_state" => $p["creaking_heart_state"] ?? null,
				"natural" => ($p["natural"] ?? "") === "true",
				"dripstone_thickness" => match($p["thickness"] ?? "tip"){ "tip_merge" => "merge", default => $p["thickness"] ?? "tip" },
				"hanging" => isset($p["vertical_direction"]) ? $p["vertical_direction"] === "down" : null,
				"trial_spawner_state" => 0,
				"vault_state" => "inactive",
				"ominous" => ($p["ominous"] ?? "") === "true",
				"tip" => ($p["tip"] ?? "") === "true",
				"growth" => max(0, (int) ($p["segment_amount"] ?? $p["flower_amount"] ?? 1) - 1),
				"upside_down_bit" => ($p["half"] ?? "") === "top",
				"minecraft:corner" => ($p["shape"] ?? "straight") === "straight" ? "none" : $p["shape"],
				"minecraft:connection_north" => ($p["north"] ?? "") === "true",
				"minecraft:connection_east" => ($p["east"] ?? "") === "true",
				"minecraft:connection_south" => ($p["south"] ?? "") === "true",
				"minecraft:connection_west" => ($p["west"] ?? "") === "true",
				"persistent_bit" => ($p["persistent"] ?? "") === "true",
				"head_piece_bit" => ($p["part"] ?? "") === "head",
				"upper_block_bit" => ($p["bottom"] ?? "true") === "false",
				"pale_moss_carpet_side_north" => match($p["north"] ?? "none"){ "low" => "short", default => $p["north"] ?? "none" },
				"pale_moss_carpet_side_east" => match($p["east"] ?? "none"){ "low" => "short", default => $p["east"] ?? "none" },
				"pale_moss_carpet_side_south" => match($p["south"] ?? "none"){ "low" => "short", default => $p["south"] ?? "none" },
				"pale_moss_carpet_side_west" => match($p["west"] ?? "none"){ "low" => "short", default => $p["west"] ?? "none" },
				"multi_face_direction_bits" => (($p["down"] ?? "") === "true" ? 1 : 0) | (($p["up"] ?? "") === "true" ? 2 : 0) | (($p["south"] ?? "") === "true" ? 4 : 0)
					| (($p["west"] ?? "") === "true" ? 8 : 0) | (($p["north"] ?? "") === "true" ? 16 : 0) | (($p["east"] ?? "") === "true" ? 32 : 0),
				"can_summon" => ($p["can_summon"] ?? "") === "true",
				default => null,
			};
			if($value !== null){
				$want[$key] = $value;
			}
		}
		foreach($want as $key => $value){
			try{
				$block = $block->withProperties([$key => $value]);
			}catch(\InvalidArgumentException){
				//a value Bedrock does not have: keep the default
			}
		}
		return $block;
	}

	/** Turns the per-side properties (north, east, ...) with the building. @param array<string, string> $p @return array<string, string> */
	private static function rotateSides(array $p, int $rotation) : array{
		$sides = ["north", "east", "south", "west"];
		$result = $p;
		foreach($sides as $index => $side){
			if(isset($p[$side])){
				$result[$sides[($index + $rotation) & 3]] = $p[$side];
			}
		}
		return $result;
	}

	/**
	 * @param array<string, string> $p
	 */
	private static function create(string $name, array $p, int $rotation) : ?Block{
		$facing = isset($p["facing"]) ? self::facing($p["facing"], $rotation) : null;
		$axis = match($p["axis"] ?? ""){
			"x" => ($rotation & 1) === 1 ? Axis::Z : Axis::X,
			"z" => ($rotation & 1) === 1 ? Axis::X : Axis::Z,
			"y" => Axis::Y,
			default => null,
		};
		$p = self::rotateSides($p, $rotation);
		$all = VanillaBlocks::getAll();

		if(str_starts_with($name, "potted_")){
			return clone $all["FLOWER_POT"];
		}
		if(preg_match('/^(skeleton|wither_skeleton|zombie|player|creeper|dragon|piglin)_(wall_)?(skull|head)$/', $name, $m) === 1){
			$head = VanillaBlocks::MOB_HEAD()->setMobHeadType(constant(MobHeadType::class . "::" . strtoupper($m[1])));
			return $m[2] !== "" ? $head->setFacing($facing ?? Facing::NORTH) : $head->setFacing(Facing::UP)->setRotation(((int) ($p["rotation"] ?? 0) + $rotation * 4) & 15);
		}
		if($name === "water" || $name === "lava"){
			$level = (int) ($p["level"] ?? 0);
			$liquid = $name === "water" ? VanillaBlocks::WATER() : VanillaBlocks::LAVA();
			return $liquid->setFalling($level >= 8)->setDecay($level & 7);
		}
		$dye = null;
		$lookup = self::NAMES[$name] ?? null;
		$waxed = false;
		$oxidation = null;
		$stripped = false;
		if($lookup === null){
			$base = $name;
			foreach(self::DYED as $suffix => $constant){
				if(str_ends_with($name, $suffix) && ($dye = self::color(substr($name, 0, -strlen($suffix)))) !== null){
					$lookup = $constant;
					break;
				}
			}
			if($lookup === null){
				if(str_starts_with($base, "waxed_")){
					$waxed = true;
					$base = substr($base, 6);
				}
				foreach(["exposed_" => CopperOxidation::EXPOSED, "weathered_" => CopperOxidation::WEATHERED, "oxidized_" => CopperOxidation::OXIDIZED] as $prefix => $level){
					if(str_starts_with($base, $prefix)){
						$oxidation = $level;
						$base = substr($base, strlen($prefix));
					}
				}
				if(str_starts_with($base, "stripped_")){
					$stripped = true;
					$base = substr($base, 9);
				}
				$lookup = self::NAMES[$base] ?? strtoupper($base);
			}
		}
		$block = $all[$lookup] ?? null;
		if($block === null){
			return self::createExtra($name, $p, $facing, $axis);
		}
		$block = clone $block;
		if($dye !== null){
			$block->setColor($dye);
		}
		if($waxed || $oxidation !== null){
			if(!$block instanceof \pocketmine\block\utils\CopperMaterial){
				return self::createExtra($name, $p, $facing, $axis);
			}
			$block->setWaxed($waxed);
			if($oxidation !== null){
				$block->setOxidation($oxidation);
			}
		}
		if($name === "coarse_dirt"){
			$block->setDirtType(DirtType::COARSE);
		}elseif($name === "rooted_dirt"){
			$block->setDirtType(DirtType::ROOTED);
		}elseif($name === "chipped_anvil"){
			$block->setDamage(1);
		}elseif($name === "damaged_anvil"){
			$block->setDamage(2);
		}
		if($block instanceof \pocketmine\block\Stair){
			$block->setFacing($facing ?? Facing::NORTH);
			$block->setUpsideDown(($p["half"] ?? "bottom") === "top");
			$block->setShape(match($p["shape"] ?? "straight"){
				"inner_left" => StairShape::INNER_LEFT,
				"inner_right" => StairShape::INNER_RIGHT,
				"outer_left" => StairShape::OUTER_LEFT,
				"outer_right" => StairShape::OUTER_RIGHT,
				default => StairShape::STRAIGHT,
			});
			return $block;
		}
		if($block instanceof \pocketmine\block\Slab){
			return $block->setSlabType(match($p["type"] ?? "bottom"){
				"top" => SlabType::TOP,
				"double" => SlabType::DOUBLE,
				default => SlabType::BOTTOM,
			});
		}
		if($block instanceof \pocketmine\block\Wood){
			$block->setStripped($stripped);
		}
		if($axis !== null && $block instanceof \pocketmine\block\utils\PillarRotation){
			$block->setAxis($axis);
		}
		self::applyFacing($block, $p, $facing);
		self::applySides($block, $p);
		$has = static fn(string $method) : bool => method_exists($block, $method);
		if(isset($p["open"]) && $has("setOpen")){
			$block->setOpen($p["open"] === "true");
		}
		if(isset($p["half"]) && $has("setTop")){
			$block->setTop($p["half"] === "upper" || $p["half"] === "top");
		}
		if(isset($p["hinge"]) && $has("setHingeRight")){
			$block->setHingeRight($p["hinge"] === "right");
		}
		if(isset($p["part"]) && $has("setHead")){
			$block->setHead($p["part"] === "head");
		}
		if(isset($p["in_wall"]) && $has("setInWall")){
			$block->setInWall($p["in_wall"] === "true");
		}
		if(isset($p["lit"]) && $has("setLit")){
			$block->setLit($p["lit"] === "true");
		}
		if(isset($p["powered"]) && $has("setPowered") && !$block instanceof \pocketmine\block\Hopper){
			$block->setPowered($p["powered"] === "true");
		}
		if(isset($p["hanging"]) && $has("setHanging")){
			$block->setHanging($p["hanging"] === "true");
		}
		if(isset($p["persistent"]) && $has("setNoDecay")){
			$block->setNoDecay($p["persistent"] === "true");
		}
		if(isset($p["age"]) && $has("setAge") && $has("getAge")){
			$block->setAge((int) $p["age"]);
		}
		if(($name === "attached_melon_stem" || $name === "attached_pumpkin_stem") && $has("setAge")){
			$block->setAge(7);
		}
		if(isset($p["moisture"]) && $has("setWetness")){
			$block->setWetness((int) $p["moisture"]);
		}
		if(isset($p["layers"]) && $has("setLayers")){
			$block->setLayers((int) $p["layers"]);
		}
		if(isset($p["level"]) && $has("setFillLevel")){
			$block->setFillLevel(2 * (int) $p["level"]);
		}
		if(isset($p["delay"]) && $has("setDelay")){
			$block->setDelay((int) $p["delay"]);
		}
		if(isset($p["mode"]) && $has("setSubtractMode")){
			$block->setSubtractMode($p["mode"] === "subtract");
		}
		if(isset($p["power"]) && $has("setOutputSignalStrength")){
			$block->setOutputSignalStrength((int) $p["power"]);
		}
		if($has("setCount")){
			$count = $p["candles"] ?? $p["pickles"] ?? $p["flower_amount"] ?? null;
			if($count !== null){
				$block->setCount((int) $count);
			}
		}
		if($block instanceof \pocketmine\block\SeaPickle){
			$block->setUnderwater(($p["waterlogged"] ?? "") === "true");
		}
		if(isset($p["attached"]) && $has("setConnected")){
			$block->setConnected($p["attached"] === "true");
		}
		if(isset($p["rotation"]) && $has("setRotation")){
			$block->setRotation(((int) $p["rotation"] + $rotation * 4) & 15);
		}
		return $block;
	}

	/** @param array<string, string> $p */
	private static function applyFacing(Block $block, array $p, ?int $facing) : void{
		$face = $p["face"] ?? null;
		if($block instanceof \pocketmine\block\Lever){
			$northSouth = $facing === null || Facing::axis($facing) === Axis::Z;
			$block->setFacing(match($face){
				"ceiling" => $northSouth ? LeverFacing::DOWN_AXIS_Z : LeverFacing::DOWN_AXIS_X,
				"wall" => match($facing){ Facing::EAST => LeverFacing::EAST, Facing::SOUTH => LeverFacing::SOUTH, Facing::WEST => LeverFacing::WEST, default => LeverFacing::NORTH },
				default => $northSouth ? LeverFacing::UP_AXIS_Z : LeverFacing::UP_AXIS_X,
			});
			$block->setActivated(($p["powered"] ?? "") === "true");
			return;
		}
		if($block instanceof \pocketmine\block\Button){
			$block->setFacing(match($face){ "floor" => Facing::UP, "ceiling" => Facing::DOWN, default => $facing ?? Facing::NORTH });
			return;
		}
		if($block instanceof \pocketmine\block\Bell){
			$attachment = $p["attachment"] ?? "floor";
			$block->setAttachmentType(match($attachment){
				"ceiling" => BellAttachmentType::CEILING,
				"single_wall" => BellAttachmentType::ONE_WALL,
				"double_wall" => BellAttachmentType::TWO_WALLS,
				default => BellAttachmentType::FLOOR,
			});
			$facing ??= Facing::NORTH;
			//on walls Java names the side of the wall, this server the side away from it
			$block->setFacing(str_ends_with($attachment, "_wall") ? Facing::opposite($facing) : $facing);
			return;
		}
		if($block instanceof \pocketmine\block\CocoaBlock){
			$block->setFacing(Facing::opposite($facing ?? Facing::NORTH));
			return;
		}
		if($facing === null || !method_exists($block, "setFacing")){
			return;
		}
		try{
			$block->setFacing($facing);
		}catch(\InvalidArgumentException){
			//a direction this block does not have
		}
	}

	/** Connections of fences, walls and panes, and the sides plants cling to. @param array<string, string> $p */
	private static function applySides(Block $block, array $p) : void{
		$sides = ["north" => Facing::NORTH, "east" => Facing::EAST, "south" => Facing::SOUTH, "west" => Facing::WEST, "up" => Facing::UP, "down" => Facing::DOWN];
		if($block instanceof \pocketmine\block\Wall){
			foreach(["north", "east", "south", "west"] as $side){
				$block->setConnection($sides[$side], match($p[$side] ?? "none"){
					"low" => WallConnectionType::SHORT,
					"tall" => WallConnectionType::TALL,
					default => null,
				});
			}
			$block->setPost(($p["up"] ?? "") === "true");
			return;
		}
		if($block instanceof \pocketmine\block\RedstoneWire){
			return; //worked out by the redstone engine
		}
		if(method_exists($block, "setConnectedAt")){
			foreach(["north", "east", "south", "west"] as $side){
				if(isset($p[$side])){
					$block->setConnectedAt($sides[$side], $p[$side] === "true");
				}
			}
		}elseif(method_exists($block, "setFace")){
			foreach($sides as $side => $facing){
				if(($p[$side] ?? "") === "true"){
					try{
						$block->setFace($facing, true);
					}catch(\InvalidArgumentException){
						//vines have no "up" on Bedrock
					}
				}
			}
		}
	}
}
