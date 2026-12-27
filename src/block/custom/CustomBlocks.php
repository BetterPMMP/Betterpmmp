<?php

/*
 * BetterPMMP - custom blocks from custom_blocks.yml and from plugins.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\custom;

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\data\bedrock\block\convert\BlockSerializerDeserializerRegistrar;
use pocketmine\data\bedrock\block\convert\BlockStateReader;
use pocketmine\data\bedrock\block\convert\BlockStateWriter;
use pocketmine\data\bedrock\item\BlockItemIdMap;
use pocketmine\inventory\CreativeCategory;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\custom\CustomItems;
use pocketmine\item\StringToItemParser;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\convert\BlockStateDictionaryEntry;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\types\BlockPaletteEntry;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\ItemTypeEntry;
use pocketmine\scheduler\AsyncPool;
use pocketmine\utils\Config;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use Symfony\Component\Filesystem\Path;
use function array_map;
use function array_values;
use function count;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function is_a;
use function is_array;
use function is_dir;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function ksort;
use function md5;
use function mkdir;
use function str_replace;
use function substr;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Server owners add blocks without a plugin:
 *
 *   custom_blocks.yml            the block list (created with an example on first start)
 *   custom_blocks/               textures (.png) and models (.geo.json)
 *
 * Plugins call {@link CustomBlocks::register()} in onLoad().
 *
 * Blocks are part of every thread's block registry (chunks are sent, lit and generated in worker threads), so the
 * first task of every worker is a {@link CustomBlocksTask} with all definitions. The client learns about the blocks
 * from the StartGame block palette and knows their states by hash.
 */
final class CustomBlocks{
	private const BASE_TYPE_ID = 38000;
	/** numeric ids for the block palette and the block items (the official server uses 10000 and up) */
	private const BASE_NUMERIC_ID = 10000;

	/** @var array<string, CustomBlock> identifier => block */
	private static array $blocks = [];
	private static ?AsyncPool $workers = null;
	/** worlds are loaded: a block added now would be missing in chunks that were read already */
	private static bool $closed = false;
	private static bool $creativeReady = false;

	/** Main thread, before anything touches the block registry: reads custom_blocks.yml. */
	public static function prepare(string $dataPath, \Logger $logger) : void{
		$file = Path::join($dataPath, "custom_blocks.yml");
		if(!file_exists($file)){
			@file_put_contents($file, self::EXAMPLE);
		}
		$textureDir = Path::join($dataPath, "custom_blocks");
		if(!is_dir($textureDir)){
			@mkdir($textureDir);
		}
		$entries = (new Config($file, Config::YAML, ["blocks" => []]))->get("blocks", []);
		if(!is_array($entries)){
			$entries = [];
		}
		ksort($entries); //fixed ids whatever the order in the file
		foreach($entries as $identifier => $data){
			$identifier = (string) $identifier;
			if(!is_array($data)){
				$logger->warning("[Custom blocks] $identifier: expected a list of settings");
				continue;
			}
			try{
				self::create($identifier, $data, CustomBlock::class, $textureDir, fn(string $message) => $logger->warning("[Custom blocks] $identifier: $message"));
			}catch(\InvalidArgumentException $e){
				$logger->warning("[Custom blocks] $identifier: " . $e->getMessage());
			}
		}
		if(self::$blocks !== []){
			$logger->info("[Custom blocks] " . count(self::$blocks) . " custom block(s) loaded");
		}
	}

	/**
	 * Adds a block from a plugin. Call it in onLoad(), before worlds are loaded:
	 *
	 *     CustomBlocks::register("myplugin:chair", [
	 *         "name" => "Chair",
	 *         "texture" => $this->getResourcePath("chair.png"),
	 *         "model" => $this->getResourcePath("chair.geo.json"),
	 *         "rotation" => "horizontal",
	 *         "collision" => [2, 0, 2, 14, 9, 14]
	 *     ], Chair::class);
	 *
	 * @param array<string, mixed>      $settings the same settings as in custom_blocks.yml; textures and models with full path
	 * @param class-string<CustomBlock> $class own behaviour
	 *
	 * @throws \InvalidArgumentException if the id or the settings are wrong or the id is taken
	 * @throws \LogicException if worlds are loaded already
	 */
	public static function register(string $identifier, array $settings, string $class = CustomBlock::class) : CustomBlock{
		if(self::$closed){
			throw new \LogicException("Custom blocks can only be registered before worlds are loaded, call this in your plugin's onLoad()");
		}
		if(!is_a($class, CustomBlock::class, true)){
			throw new \InvalidArgumentException("$class must extend " . CustomBlock::class);
		}
		$block = self::create($identifier, $settings, $class, "", fn(string $message) => throw new \InvalidArgumentException("$identifier: $message"));
		if(self::$creativeReady){
			self::showInCreative($block);
		}
		return $block;
	}

	/** @internal main thread, once the items exist: the blocks of custom_blocks.yml */
	public static function addToCreative() : void{
		self::$creativeReady = true;
		foreach(self::$blocks as $block){
			self::showInCreative($block);
		}
	}

	private static function showInCreative(CustomBlock $block) : void{
		$category = $block->getDefinition()->category;
		if($category !== "none"){
			CreativeInventory::getInstance()->add($block->asItem(), self::creativeCategory($category));
		}
	}

	/** The block with this id, e.g. to place it: $world->setBlock($pos, CustomBlocks::get("myserver:ruby_block")). */
	public static function get(string $identifier) : ?CustomBlock{
		return isset(self::$blocks[$identifier]) ? clone self::$blocks[$identifier] : null;
	}

	/** @return array<string, CustomBlock> identifier => block */
	public static function getAll() : array{
		return self::$blocks;
	}

	/**
	 * @param array<mixed>              $settings
	 * @param class-string<CustomBlock> $class
	 * @param \Closure(string):void     $warn
	 */
	private static function create(string $identifier, array $settings, string $class, string $textureDir, \Closure $warn) : CustomBlock{
		if(!CustomBlockDefinition::isValidId($identifier)){
			throw new \InvalidArgumentException("\"$identifier\" is not a valid id (use namespace:name with a-z, 0-9 and _, not minecraft:)");
		}
		if(isset(self::$blocks[$identifier]) || isset(CustomItems::getAll()[$identifier])){
			throw new \InvalidArgumentException("$identifier is already registered");
		}
		$index = count(self::$blocks);
		$block = new $class(CustomBlockDefinition::fromSettings($identifier, self::BASE_TYPE_ID + $index, self::BASE_NUMERIC_ID + $index, $settings, $textureDir, $warn));
		self::add($block);
		CustomItems::addRecipes($identifier, $settings, $warn);
		if(self::$workers !== null){
			foreach(self::$workers->getRunningWorkers() as $worker){
				self::$workers->submitTaskToWorker(new CustomBlocksTask(self::encode([$block])), $worker);
			}
		}
		return $block;
	}

	/**
	 * @internal
	 * Every thread: puts the block into whatever is built already. Parts that are built later (see registerBlocks() and
	 * so on) take it from the list.
	 */
	public static function add(CustomBlock $block) : void{
		$identifier = $block->getIdentifier();
		if(isset(self::$blocks[$identifier])){
			return;
		}
		self::$blocks[$identifier] = $block;
		if(self::isBuilt(RuntimeBlockStateRegistry::class)){
			RuntimeBlockStateRegistry::getInstance()->register($block);
		}
		if(GlobalBlockStateHandlers::isBuilt()){
			self::registerState(GlobalBlockStateHandlers::getRegistrar(), $block);
		}
		if(self::isBuilt(StringToItemParser::class)){
			StringToItemParser::getInstance()->registerBlock($identifier, fn() => clone $block);
		}
		if(self::isBuilt(TypeConverter::class)){
			TypeConverter::getInstance()->getBlockTranslator()->getBlockStateDictionary()->addHashed(self::dictionaryEntries($block));
			TypeConverter::getInstance()->addItemTypes([self::itemEntry($block)]);
		}
		if(self::isBuilt(BlockItemIdMap::class)){
			BlockItemIdMap::getInstance()->register($identifier, $identifier);
		}
	}

	/** @param class-string $class one that uses SingletonTrait */
	private static function isBuilt(string $class) : bool{
		return (new \ReflectionProperty($class, "instance"))->getValue() !== null;
	}

	/** @internal main thread: every worker, running or started later, gets the blocks before its first other task. */
	public static function setWorkers(AsyncPool $pool) : void{
		self::$workers = $pool;
		$pool->addWorkerStartHook(function(int $worker) use ($pool) : void{
			if(self::$blocks !== []){
				$pool->submitTaskToWorker(new CustomBlocksTask(self::encode(self::$blocks)), $worker);
			}
		});
	}

	/** @internal from now on worlds are loaded */
	public static function close() : void{
		self::$closed = true;
	}

	/** @internal */
	public static function isClosed() : bool{
		return self::$closed;
	}

	/** @param array<CustomBlock> $blocks */
	private static function encode(array $blocks) : string{
		return json_encode(array_values(array_map(fn(CustomBlock $block) => $block->getDefinition()->toArray(), $blocks)), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
	}

	/** RuntimeBlockStateRegistry constructor (every thread). */
	public static function registerBlocks(RuntimeBlockStateRegistry $registry) : void{
		foreach(self::$blocks as $block){
			$registry->register($block);
		}
	}

	/** GlobalBlockStateHandlers (every thread): saving, loading and network names. */
	public static function registerStates(BlockSerializerDeserializerRegistrar $registrar) : void{
		foreach(self::$blocks as $block){
			self::registerState($registrar, $block);
		}
	}

	private static function registerState(BlockSerializerDeserializerRegistrar $registrar, CustomBlock $block) : void{
		$identifier = $block->getIdentifier();
		$registrar->serializer->map($block, function(CustomBlock $block) use ($identifier) : BlockStateWriter{
			$writer = BlockStateWriter::create($identifier);
			foreach($block->writeStates() as $name => $tag){
				$writer->writeInt($name, $tag->getValue());
			}
			return $writer;
		});
		$registrar->deserializer->map($identifier, function(BlockStateReader $in) use ($block) : CustomBlock{
			$result = clone $block;
			$result->readStates($in->readAllStates()->getStates());
			return $result;
		});
	}

	/** StringToItemParser (every thread): /give, /setblock, /fill. */
	public static function registerAliases(StringToItemParser $parser) : void{
		foreach(self::$blocks as $identifier => $block){
			$parser->registerBlock($identifier, fn() => clone $block);
		}
	}

	/**
	 * Adds the custom blocks to a palette. Clients know the states by their hash, so the order does not matter.
	 */
	public static function extendDictionary(BlockStateDictionary $dictionary) : BlockStateDictionary{
		if(self::$blocks === []){
			return $dictionary;
		}
		$states = array_values($dictionary->getStates());
		foreach(self::$blocks as $block){
			foreach(self::dictionaryEntries($block) as $entry){
				$states[] = $entry;
			}
		}
		return new BlockStateDictionary($states);
	}

	/** @return list<BlockStateDictionaryEntry> */
	private static function dictionaryEntries(CustomBlock $block) : array{
		$entries = [];
		$default = $block->writeStates();
		$entries[] = new BlockStateDictionaryEntry($block->getIdentifier(), $default, 0); //the item's state has meta 0
		foreach(iterator_to_array($block->generateStatePermutations(), false) as $state){
			/** @var CustomBlock $state */
			$states = $state->writeStates();
			if($states != $default){
				$entries[] = new BlockStateDictionaryEntry($block->getIdentifier(), $states, count($entries));
			}
		}
		return $entries;
	}

	/** @return list<BlockPaletteEntry> definitions for the StartGame packet */
	public static function paletteEntries() : array{
		$entries = [];
		foreach(self::$blocks as $identifier => $block){
			$entries[] = new BlockPaletteEntry($identifier, new CacheableNbt(self::clientDefinition($block->getDefinition())));
		}
		return $entries;
	}

	private static function clientDefinition(CustomBlockDefinition $definition) : CompoundTag{
		$look = $definition->looks[0];
		$components = CompoundTag::create()
			->setTag("minecraft:display_name", CompoundTag::create()->setString("value", $definition->name))
			->setTag("minecraft:geometry", self::geometry($definition, 0))
			->setTag("minecraft:material_instances", self::materials($definition, 0))
			->setTag("minecraft:light_emission", CompoundTag::create()->setByte("emission", $look["light"]))
			->setTag("minecraft:light_dampening", CompoundTag::create()->setByte("lightLevel", $definition->lightFilter))
			->setTag("minecraft:destructible_by_mining", CompoundTag::create()->setFloat("value", $definition->hardness))
			->setTag("minecraft:destructible_by_explosion", CompoundTag::create()->setFloat("explosion_resistance", $definition->blast))
			->setTag("minecraft:friction", CompoundTag::create()->setFloat("value", 1 - $definition->friction))
			->setTag("minecraft:redstone_conductivity", CompoundTag::create()
				->setByte("allowsWireToStepDown", 1)
				->setByte("redstoneConductor", $definition->isOpaqueCube() ? 1 : 0))
			->setTag("minecraft:collision_box", self::collisionBox($definition))
			->setTag("minecraft:selection_box", self::selectionBox($definition));
		if($definition->collision === []){
			$components->setTag("minecraft:liquid_detection", CompoundTag::create()->setTag("detectionRules", new ListTag([
				CompoundTag::create()->setByte("canContainLiquid", 0)->setString("liquidType", "water")->setString("onLiquidTouches", "popped")
					->setByte("stopsLiquidFromDirection", 0)->setByte("use_liquid_clipping", 0)
			], NBT::TAG_Compound)));
		}
		if($definition->replaceable){
			$components->setTag("minecraft:replaceable", CompoundTag::create());
		}

		$properties = [];
		$permutations = [];
		$rotations = CustomBlock::rotationCount($definition->rotation);
		if($rotations > 1){
			$properties[] = self::property(CustomBlock::STATE_ROTATION, $rotations);
			for($i = 1; $i < $rotations; ++$i){
				$permutations[] = self::permutation(CustomBlock::STATE_ROTATION, $i, CompoundTag::create()->setTag("minecraft:transformation", self::transformation(CustomBlock::turns($definition->rotation, $i))));
			}
		}
		if($definition->getVariantCount() > 1){
			$properties[] = self::property(CustomBlock::STATE_VARIANT, $definition->getVariantCount());
			for($i = 1; $i < $definition->getVariantCount(); ++$i){
				$permutations[] = self::permutation(CustomBlock::STATE_VARIANT, $i, CompoundTag::create()
					->setTag("minecraft:geometry", self::geometry($definition, $i))
					->setTag("minecraft:material_instances", self::materials($definition, $i))
					->setTag("minecraft:light_emission", CompoundTag::create()->setByte("emission", $definition->looks[$i]["light"])));
			}
		}

		$blockData = CompoundTag::create()->setInt("block_id", $definition->numericId)->setString("material", "solid");
		if($definition->toolLevel > 0){
			$blockData->setByte("requires_correct_tool_for_drops", 1);
		}
		$tag = CompoundTag::create()
			->setTag("components", $components)
			->setTag("menu_category", CompoundTag::create()->setString("category", $definition->category)->setString("group", "")->setByte("is_hidden_in_commands", 0))
			->setInt("molangVersion", 13)
			->setTag("properties", new ListTag($properties, NBT::TAG_Compound))
			->setTag("vanilla_block_data", $blockData);
		if($permutations !== []){
			$tag->setTag("permutations", new ListTag($permutations, NBT::TAG_Compound));
		}
		if($definition->tool !== "none"){
			//which tools are fast, the client predicts the breaking time with it
			$tags = [new StringTag("minecraft:is_" . $definition->tool . "_item_destructible")];
			$tier = match(true){
				$definition->toolLevel >= 5 => "diamond",
				$definition->toolLevel === 4 => "iron",
				$definition->toolLevel === 3 => "stone",
				default => null
			};
			if($tier !== null){
				$tags[] = new StringTag("minecraft:" . $tier . "_tier_destructible");
			}
			$tag->setTag("blockTags", new ListTag($tags, NBT::TAG_String));
		}
		return $tag;
	}

	private static function property(string $name, int $count) : CompoundTag{
		$values = [];
		for($i = 0; $i < $count; ++$i){
			$values[] = new IntTag($i);
		}
		return CompoundTag::create()->setString("name", $name)->setTag("enum", new ListTag($values, NBT::TAG_Int));
	}

	private static function permutation(string $state, int $value, CompoundTag $components) : CompoundTag{
		return CompoundTag::create()->setTag("components", $components)->setString("condition", "query.block_state('$state') == $value");
	}

	/** @param array{int, int, int} $turns */
	private static function transformation(array $turns) : CompoundTag{
		$tag = CompoundTag::create()->setInt("RX", $turns[0])->setInt("RY", $turns[1])->setInt("RZ", $turns[2]);
		foreach(["X", "Y", "Z"] as $axis){
			$tag->setFloat("R{$axis}P", 0)->setFloat("S$axis", 1)->setFloat("S{$axis}P", 0)->setFloat("T$axis", 0);
		}
		return $tag->setByte("hasJsonVersionBeforeValidation", 0);
	}

	private static function geometry(CustomBlockDefinition $definition, int $variant) : CompoundTag{
		return CompoundTag::create()
			->setTag("bone_visibility", CompoundTag::create())
			->setString("culling", "")
			->setString("culling_layer", "minecraft:culling_layer.undefined")
			->setString("culling_shape", "")
			->setString("identifier", self::geometryId($definition, $variant))
			->setByte("ignoreGeometryForIsSolid", 0)
			->setByte("isV1Fullblock", 0)
			->setByte("needsLegacyTopRotation", 0)
			->setByte("useBlockTypeLightAbsorption", 0)
			->setByte("uv_lock", 0);
	}

	private static function geometryId(CustomBlockDefinition $definition, int $variant) : string{
		$look = $definition->looks[$variant];
		//own id per file: the names inside Blockbench files are often the same ("geometry.unknown")
		return $look["model"] === null ? $look["geometry"] : "geometry." . str_replace(":", ".", $definition->id) . "_" . substr(md5($look["model"]), 0, 6);
	}

	private static function materials(CustomBlockDefinition $definition, int $variant) : CompoundTag{
		$look = $definition->looks[$variant];
		$shaded = $look["render"] === "opaque" || $look["model"] !== null;
		$materials = CompoundTag::create();
		foreach($look["textures"] as $instance => $file){
			$materials->setTag($instance, CompoundTag::create()
				->setFloat("ambient_occlusion", $look["render"] === "opaque" ? 1 : 0)
				->setByte("packed_bools", $shaded ? 0x5 : 0x4) //1 = sides darker than the top, 2 = random texture rotation, 4 = texture variations
				->setString("render_method", $look["render"])
				->setString("texture", self::textureKey($definition->id, $file))
				->setString("tint_method", "none"));
		}
		return CompoundTag::create()->setTag("mappings", CompoundTag::create())->setTag("materials", $materials);
	}

	private static function collisionBox(CustomBlockDefinition $definition) : CompoundTag{
		$boxes = [];
		foreach($definition->collision as $box){
			$boxes[] = CompoundTag::create()
				->setFloat("minX", $box[0])->setFloat("minY", $box[1])->setFloat("minZ", $box[2])
				->setFloat("maxX", $box[3])->setFloat("maxY", $box[4])->setFloat("maxZ", $box[5]);
		}
		return CompoundTag::create()->setByte("enabled", $boxes !== [] ? 1 : 0)->setTag("boxes", new ListTag($boxes, NBT::TAG_Compound));
	}

	private static function selectionBox(CustomBlockDefinition $definition) : CompoundTag{
		$box = $definition->selection ?? [0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
		return CompoundTag::create()
			->setByte("enabled", $definition->selection !== null ? 1 : 0)
			//x and z are measured from the middle of the block
			->setTag("origin", new ListTag([new FloatTag($box[0] - 8), new FloatTag($box[1]), new FloatTag($box[2] - 8)], NBT::TAG_Float))
			->setTag("size", new ListTag([new FloatTag($box[3] - $box[0]), new FloatTag($box[4] - $box[1]), new FloatTag($box[5] - $box[2])], NBT::TAG_Float));
	}

	/** @return list<ItemTypeEntry> the block items */
	public static function itemEntries() : array{
		return array_values(array_map(self::itemEntry(...), self::$blocks));
	}

	private static function itemEntry(CustomBlock $block) : ItemTypeEntry{
		//negative ids like all block items above 255
		return new ItemTypeEntry($block->getIdentifier(), 255 - $block->getDefinition()->numericId, false, 2, new CacheableNbt(CompoundTag::create()));
	}

	public static function creativeCategory(string $name) : CreativeCategory{
		return match($name){
			"construction" => CreativeCategory::CONSTRUCTION,
			"nature" => CreativeCategory::NATURE,
			"equipment" => CreativeCategory::EQUIPMENT,
			default => CreativeCategory::ITEMS
		};
	}

	/** Faces with the same picture share one texture. */
	private static function textureKey(string $identifier, string $file) : string{
		return str_replace(":", "_", $identifier) . "_" . substr(hash("crc32b", $file), 0, 6);
	}

	/**
	 * Files for the resource pack built by {@link CustomItems}.
	 * @return array<string, string> path in the pack => contents
	 */
	public static function packFiles() : array{
		$files = [];
		$textures = [];
		$flipbooks = [];
		$sounds = [];
		$lang = "";
		foreach(self::$blocks as $identifier => $block){
			$definition = $block->getDefinition();
			foreach($definition->looks as $variant => $look){
				foreach($look["textures"] as $file){
					$key = self::textureKey($identifier, $file);
					if(isset($textures[$key])){
						continue;
					}
					$files["textures/blocks/" . $key . ".png"] = (string) file_get_contents($file);
					$textures[$key] = ["textures" => "textures/blocks/" . $key];
					[$width, $height] = CustomBlockDefinition::pngSize($file) ?? [1, 1];
					if($definition->animation > 0 && $height > $width){
						//frames below each other, like vanilla's animated textures
						$flipbooks[] = ["flipbook_texture" => "textures/blocks/" . $key, "atlas_tile" => $key, "ticks_per_frame" => $definition->animation];
					}
				}
				if($look["model"] !== null){
					$model = json_decode((string) file_get_contents($look["model"]), true);
					if(is_array($model)){
						$id = self::geometryId($definition, $variant);
						$model["minecraft:geometry"] = [$model["minecraft:geometry"][0]];
						$model["minecraft:geometry"][0]["description"]["identifier"] = $id;
						$files["models/blocks/" . substr($id, 9) . ".geo.json"] = json_encode($model, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
					}
				}
			}
			$sounds[$identifier] = ["sound" => $definition->sound];
			$lang .= "tile." . $identifier . ".name=" . $definition->name . "\n";
		}
		if($files !== []){
			$flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
			$files["textures/terrain_texture.json"] = json_encode(["resource_pack_name" => "betterpmmp_custom", "texture_name" => "atlas.terrain", "padding" => 8, "num_mip_levels" => 4, "texture_data" => $textures], $flags);
			$files["blocks.json"] = json_encode(["format_version" => [1, 1, 0]] + $sounds, $flags);
			if($flipbooks !== []){
				$files["textures/flipbook_textures.json"] = json_encode($flipbooks, $flags);
			}
			$files["texts/blocks.lang"] = $lang;
		}
		return $files;
	}

	private const EXAMPLE = <<<'YAML'
# BetterPMMP custom blocks
#
# Every entry adds a block. Put its texture (PNG, square, e.g. 16x16) into the folder "custom_blocks".
# Textures, models and sounds are sent to Bedrock players as a resource pack automatically. Restart after a change.
# Place a block with: /give @s myserver:ruby_block  or  /setblock ~ ~ ~ myserver:ruby_block
# Plugins can add blocks with the same settings: pocketmine\block\custom\CustomBlocks::register() in onLoad()
#
# Look:
#   name               shown name
#   texture            file in custom_blocks/ for all sides (default: <name after the colon>.png)
#   texture-top / -bottom / -side / -north / -south / -west / -east   different pictures for these sides
#   animation          ticks per picture: the texture has several pictures below each other
#   shape              full_block or cross (like flowers)
#   model              Blockbench model for Bedrock (.geo.json) in custom_blocks/, front to the north
#   textures           for models with several materials: name of the material: file
#   render             opaque, cutout (with holes), translucent (like stained glass), double_sided
#   rotation           none, horizontal (front to the player like a furnace), all (six sides like a piston),
#                      axis (like a log)
#   variants           further looks of the block, each with its own texture, model, render and light
#   interact           next-variant: right click switches to the next variant
#
# Behaviour:
#   collision          true, false or a box [x1, y1, z1, x2, y2, z2] in pixels from 0 to 16, or a list of boxes
#   selection          the outline, same values as collision
#   hardness           like vanilla (stone 1.5, dirt 0.5, obsidian 50; default 1.5; -1 = unbreakable)
#   tool               none, pickaxe, axe, shovel, hoe, shears or sword (breaks faster with it)
#   tool-tier          wood, stone, iron, diamond, ...: drops nothing with a worse tool
#   drops              item: amount, item: [min, max] or item: {amount: [min, max], chance: 0.5}; false = nothing
#                      (default: the block itself). silk-touch: false = no block with Silk Touch
#   experience         amount or [min, max]
#   light              0 to 15             light-filter   how much light it blocks, 0 to 15
#   friction           default 0.6, ice 0.98
#   blast-resistance   default hardness x 5
#   flammable          true, or {spread: 5, burn: 20}
#   fuel               seconds it burns in a furnace
#   replaceable        true = other blocks can be placed into it like tall grass
#   sound              stone, wood, grass, gravel, sand, metal, glass, cloth, snow, ...
#   category           creative tab: construction, nature, equipment, items or none
#   recipe             see custom_items.yml
#
# Never remove or rename a block that is already placed in a world: it would become an unknown block.
# Settings, rotation and variants can be changed later.
#
# Example (remove the # in front of the lines to use it):
#
# blocks:
#   myserver:ruby_block:
#     name: "Ruby Block"
#     texture: ruby_block.png
#     hardness: 5
#     tool: pickaxe
#     tool-tier: iron
#     sound: metal
#     recipe:
#       pattern: ["RRR", "RRR", "RRR"]
#       key: {R: "myserver:ruby"}
#   myserver:ruby_ore:
#     name: "Ruby Ore"
#     hardness: 3
#     tool: pickaxe
#     tool-tier: iron
#     drops:
#       myserver:ruby: [1, 2]
#     experience: [3, 7]
#   myserver:crystal_lamp:
#     name: "Crystal Lamp"
#     texture: crystal_lamp_off.png
#     sound: glass
#     interact: next-variant
#     variants:
#       - {texture: crystal_lamp_on.png, light: 15}
#   myserver:chair:
#     name: "Chair"
#     texture: chair.png
#     model: chair.geo.json
#     rotation: horizontal
#     collision: [2, 0, 2, 14, 9, 14]
#     sound: wood

blocks: {}
YAML;
}
