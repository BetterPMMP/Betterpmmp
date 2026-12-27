<?php

/*
 * BetterPMMP - custom items from custom_items.yml and plugins, and the resource pack of all custom content.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\block\BlockToolType;
use pocketmine\block\custom\CustomBlockDefinition;
use pocketmine\block\custom\CustomBlocks;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\FurnaceRecipe;
use pocketmine\crafting\FurnaceType;
use pocketmine\crafting\RecipeIngredient;
use pocketmine\crafting\ShapedRecipe;
use pocketmine\crafting\ShapelessRecipe;
use pocketmine\crafting\ShapelessRecipeType;
use pocketmine\crafting\TagWildcardRecipeIngredient;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\entity\custom\CustomEntities;
use pocketmine\entity\effect\StringToEffectParser;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Armor;
use pocketmine\item\ArmorTypeInfo;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\ItemEnchantmentTags;
use pocketmine\item\Food;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\StringToItemParser;
use pocketmine\item\TieredTool;
use pocketmine\item\ToolTier;
use pocketmine\item\VanillaArmorMaterials;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\ItemTypeEntry;
use pocketmine\resourcepacks\ResourcePackManager;
use pocketmine\resourcepacks\ZippedResourcePack;
use pocketmine\utils\Config;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use Symfony\Component\Filesystem\Path;
use function array_is_list;
use function array_map;
use function array_search;
use function array_values;
use function count;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function hexdec;
use function is_array;
use function is_dir;
use function json_encode;
use function ksort;
use function max;
use function md5;
use function mkdir;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Server owners add items without a plugin:
 *
 *   custom_items.yml               the item list (created with an example on first start)
 *   custom_items/<texture>.png     the textures (16x16 or bigger, square)
 *
 * Plugins call {@link CustomItems::register()} in onLoad().
 *
 * Every item gets an own item id, appears in the creative inventory and works with /give. The textures are put into
 * a resource pack (betterpmmp_custom_items.mcpack) that is sent to Bedrock players; its id and version change with
 * its contents, so clients download it again only after a change.
 */
final class CustomItems{
	private const BASE_TYPE_ID = 50000;

	/** @internal */
	public const TOOL_TYPES = [
		"pickaxe" => BlockToolType::PICKAXE,
		"axe" => BlockToolType::AXE,
		"shovel" => BlockToolType::SHOVEL,
		"hoe" => BlockToolType::HOE,
		"sword" => BlockToolType::SWORD,
	];
	/** @internal armor inventory slot, client slot, enchantable slot, geometry, client variable, enchantment tag */
	public const ARMOR_SLOTS = [
		"helmet" => [ArmorInventory::SLOT_HEAD, "slot.armor.head", "armor_head", "helmet", "helmet", ItemEnchantmentTags::HELMET],
		"chestplate" => [ArmorInventory::SLOT_CHEST, "slot.armor.chest", "armor_torso", "chestplate", "chest", ItemEnchantmentTags::CHESTPLATE],
		"leggings" => [ArmorInventory::SLOT_LEGS, "slot.armor.legs", "armor_legs", "leggings", "leg", ItemEnchantmentTags::LEGGINGS],
		"boots" => [ArmorInventory::SLOT_FEET, "slot.armor.feet", "armor_feet", "boots", "boot", ItemEnchantmentTags::BOOTS],
	];
	private const CREATIVE_CATEGORIES = ["construction" => 1, "nature" => 2, "equipment" => 3, "items" => 4, "none" => 5];
	/** blocks each tool mines faster, as Molang for the client (it predicts the breaking time) */
	private const DIGGER_TAGS = [
		"pickaxe" => "q.any_tag('minecraft:is_pickaxe_item_destructible', 'stone', 'metal', 'rail', 'iron_pick_diggable', 'diamond_pick_diggable', 'gold_pick_diggable', 'stone_pick_diggable')",
		"axe" => "q.any_tag('minecraft:is_axe_item_destructible', 'wood', 'pumpkin', 'plant', 'log')",
		"shovel" => "q.any_tag('minecraft:is_shovel_item_destructible', 'dirt', 'sand', 'gravel', 'grass', 'snow')",
		"hoe" => "q.any_tag('minecraft:is_hoe_item_destructible', 'crop')",
		"sword" => "q.any_tag('minecraft:is_sword_item_destructible')",
	];


	/** @var array<string, Item> identifier => item */
	private static array $items = [];
	/** @var array<string, CustomItemSettings> identifier => settings */
	private static array $settings = [];
	/** @var list<array{string, array<mixed>, \Closure(string):void}> result, recipe, warning callback */
	private static array $recipes = [];

	/** @return array<string, Item> */
	public static function getAll() : array{
		return self::$items;
	}

	/** A new item with this id, null if there is none. */
	public static function get(string $identifier, int $count = 1) : ?Item{
		return isset(self::$items[$identifier]) ? (clone self::$items[$identifier])->setCount($count) : null;
	}

	/** @internal reads custom_items.yml */
	public static function load(string $dataPath, \Logger $logger) : void{
		$file = Path::join($dataPath, "custom_items.yml");
		if(!file_exists($file)){
			@file_put_contents($file, self::EXAMPLE);
		}
		$textureDir = Path::join($dataPath, "custom_items");
		if(!is_dir($textureDir)){
			@mkdir($textureDir);
		}
		$entries = (new Config($file, Config::YAML, ["items" => []]))->get("items", []);
		if(!is_array($entries)){
			$entries = [];
		}
		$before = count(self::$items); //spawn eggs of custom entities
		ksort($entries); //stable ids no matter in which order the file lists them
		foreach($entries as $identifier => $data){
			$identifier = (string) $identifier;
			if(!is_array($data)){
				$logger->warning("[Custom items] $identifier: expected a list of settings");
				continue;
			}
			try{
				self::create($identifier, $data, null, $textureDir, fn(string $message) => $logger->warning("[Custom items] $identifier: $message"));
			}catch(\InvalidArgumentException $e){
				$logger->warning("[Custom items] $identifier: " . $e->getMessage());
			}
		}
		$count = count(self::$items) - $before;
		if($count > 0){
			$logger->info("[Custom items] $count custom item(s) loaded");
		}
	}

	/**
	 * Adds an item from a plugin. Call it in onLoad(), before worlds are loaded:
	 *
	 *     CustomItems::register("myplugin:wand", ["name" => "Wand", "texture" => $this->getResourcePath("wand.png")]);
	 *
	 * For own behaviour pass an item of your own class. What clients have to know (stack size, durability, damage,
	 * mining speed, armour slot, food values) is taken from it; the settings then only need texture and the like:
	 *
	 *     CustomItems::register("myplugin:wand", ["texture" => ...], new Wand(new ItemIdentifier(ItemTypeIds::newId()), "Wand"));
	 *
	 * @param array<string, mixed> $settings the same settings as in custom_items.yml; textures with full path
	 *
	 * @throws \InvalidArgumentException if the id or the settings are wrong or the id is taken
	 * @throws \LogicException if worlds are loaded already
	 */
	public static function register(string $identifier, array $settings, ?Item $item = null) : Item{
		if(CustomBlocks::isClosed()){
			throw new \LogicException("Custom items can only be registered before worlds are loaded, call this in your plugin's onLoad()");
		}
		return clone self::create($identifier, $settings, $item, "", fn(string $message) => throw new \InvalidArgumentException("$identifier: $message"));
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 */
	private static function create(string $identifier, array $data, ?Item $item, string $textureDir, \Closure $warn) : Item{
		if(!CustomBlockDefinition::isValidId($identifier)){
			throw new \InvalidArgumentException("\"$identifier\" is not a valid id (use namespace:name with a-z, 0-9 and _, not minecraft:)");
		}
		if(isset(self::$items[$identifier]) || CustomBlocks::get($identifier) !== null){
			throw new \InvalidArgumentException("$identifier is already registered");
		}
		if($item !== null){
			$data["name"] ??= $item->getVanillaName();
		}
		$settings = CustomItemSettings::fromSettings($identifier, $data, $textureDir, $warn);
		$item ??= self::createItem(new ItemIdentifier(self::BASE_TYPE_ID + count(self::$items)), $settings);

		$runtimeId = 0;
		foreach(TypeConverter::getInstance()->getItemTypeDictionary()->getEntries() as $entry){
			$runtimeId = max($runtimeId, $entry->getNumericId() + 1);
		}
		$entry = new ItemTypeEntry($identifier, $runtimeId, true, 1, new CacheableNbt(self::components($item, $settings, $runtimeId)));

		GlobalItemDataHandlers::getSerializer()->map($item, fn() => new SavedItemData($identifier));
		GlobalItemDataHandlers::getDeserializer()->map($identifier, fn() => clone $item);
		StringToItemParser::getInstance()->register($identifier, fn() => clone $item);
		self::$items[$identifier] = $item;
		self::$settings[$identifier] = $settings;

		TypeConverter::getInstance()->addItemTypes([$entry]);
		if($settings->category !== "none"){
			CreativeInventory::getInstance()->add(clone $item, CustomBlocks::creativeCategory($settings->category));
		}
		self::addRecipes($identifier, $data, $warn);
		return $item;
	}

	private static function createItem(ItemIdentifier $id, CustomItemSettings $settings) : Item{
		if(($food = $settings->food) !== null){
			$effects = [];
			foreach(is_array($food["effects"] ?? null) ? $food["effects"] : [] as $name => $effect){
				if(StringToEffectParser::getInstance()->parse((string) $name) === null){
					throw new \InvalidArgumentException("unknown effect \"$name\"");
				}
				$effect = is_array($effect) ? $effect : ["seconds" => $effect];
				$effects[(string) $name] = [max(0.05, (float) ($effect["seconds"] ?? 10)), max(1, min(255, (int) ($effect["level"] ?? 1))), (float) ($effect["chance"] ?? 1)];
			}
			$item = new CustomFood(
				$id, $settings->name, $settings->maxStack, max(0, (int) ($food["nutrition"] ?? 4)), max(0.0, (float) ($food["saturation"] ?? 2.4)),
				(bool) ($food["can-always-eat"] ?? false), (bool) ($food["drink"] ?? false), isset($food["returns"]) ? (string) $food["returns"] : null, $effects
			);
		}elseif(($tool = $settings->tool) !== null){
			$tier = CustomBlockDefinition::tier((string) ($tool["tier"] ?? "iron")) ?? ToolTier::IRON;
			//vanilla attack: sword = tier + 4, axe = tier + 3 (iron 6, diamond 7), pickaxe = tier + 2, shovel = tier + 1, hoe 1
			$attack = (int) ($tool["attack"] ?? match($tool["type"]){
				"sword" => $tier->getBaseAttackPoints(),
				"axe" => $tier->getBaseAttackPoints() - 1,
				"pickaxe" => $tier->getBaseAttackPoints() - 2,
				"shovel" => $tier->getBaseAttackPoints() - 3,
				default => 1,
			});
			$item = new CustomTool(
				$id, $settings->name, $tier, self::TOOL_TYPES[$tool["type"]], max(1, (int) ($tool["durability"] ?? $tier->getMaxDurability())), max(1, $attack),
				isset($tool["speed"]) ? max(1.0, (float) $tool["speed"]) : null
			);
		}elseif(($armor = $settings->armor) !== null){
			$material = null;
			if(isset($armor["material"])){
				$material = VanillaArmorMaterials::getAll()[strtoupper((string) $armor["material"])] ?? throw new \InvalidArgumentException("unknown armor material \"" . $armor["material"] . "\"");
			}
			[$slot, , , , , $tag] = self::ARMOR_SLOTS[$armor["slot"]];
			$item = new CustomArmor($id, $settings->name, new ArmorTypeInfo(
				max(0, (int) ($armor["defense"] ?? 2)),
				max(1, (int) ($armor["durability"] ?? 200)),
				$slot,
				max(0, (int) ($armor["toughness"] ?? 0)),
				$settings->fireProof,
				$material
			), [$tag]);
		}else{
			$item = new CustomItem($id, $settings->name, $settings->maxStack);
		}
		return $item->applySettings($settings);
	}

	/** Item components as the client expects them for data-driven items (same layout as Mojang's own ones). */
	private static function components(Item $item, CustomItemSettings $settings, int $runtimeId) : CompoundTag{
		$toolType = array_search($item->getBlockToolType(), self::TOOL_TYPES, true);
		$icon = CompoundTag::create()->setTag("textures", CompoundTag::create()->setString("default", str_replace(":", "_", $settings->id)));
		$value = fn(bool $value) => CompoundTag::create()->setByte("value", $value ? 1 : 0);
		$handEquipped = $settings->handEquipped || $toolType !== false;
		$category = self::CREATIVE_CATEGORIES[$settings->category];

		$properties = CompoundTag::create()
			->setByte("allow_off_hand", $settings->offHand ? 1 : 0)
			->setByte("can_destroy_in_creative", $toolType === "sword" ? 0 : 1)
			->setInt("creative_category", $category)
			->setString("creative_group", "")
			->setInt("damage", $item->getAttackPoints() > 1 ? $item->getAttackPoints() : 0)
			->setString("enchantable_slot", "none")
			->setInt("enchantable_value", 0)
			->setByte("foil", $settings->glint ? 1 : 0)
			->setInt("frame_count", 1)
			->setByte("hand_equipped", $handEquipped ? 1 : 0)
			->setByte("liquid_clipped", 0)
			->setInt("max_stack_size", $item->getMaxStackSize())
			->setTag("minecraft:icon", $icon)
			->setFloat("mining_speed", 1)
			->setByte("should_despawn", 1)
			->setByte("stacked_by_data", 0)
			->setInt("use_animation", 0)
			->setInt("use_duration", 0);
		$components = CompoundTag::create()
			->setTag("item_properties", $properties)
			->setTag("minecraft:icon", clone $icon)
			->setTag("minecraft:display_name", CompoundTag::create()->setString("value", $settings->name))
			->setTag("minecraft:max_stack_size", CompoundTag::create()->setByte("value", $item->getMaxStackSize()))
			->setTag("minecraft:hand_equipped", $value($handEquipped));
		$tags = [];

		if($item instanceof Durable){
			$components->setTag("minecraft:durability", CompoundTag::create()
				->setTag("damage_chance", CompoundTag::create()->setInt("min", 0)->setInt("max", 100))
				->setInt("max_durability", $item->getMaxDurability()));
		}
		if($item->getAttackPoints() > 1){
			$components->setTag("minecraft:damage", CompoundTag::create()->setShort("value", $item->getAttackPoints()));
		}
		if($toolType !== false){
			$properties->setString("enchantable_slot", $toolType)->setInt("enchantable_value", $item->getEnchantability());
			$components->setTag("minecraft:enchantable", CompoundTag::create()->setString("slot", $toolType)->setByte("value", $item->getEnchantability()));
			$components->setTag("minecraft:digger", CompoundTag::create()
				->setByte("use_efficiency", 1)
				->setTag("destroy_speeds", new ListTag([CompoundTag::create()
					->setTag("block", CompoundTag::create()->setString("name", "")->setTag("states", CompoundTag::create())->setString("tags", self::DIGGER_TAGS[$toolType]))
					->setInt("speed", max(1, (int) $item->getMiningEfficiency(true)))], NBT::TAG_Compound)));
			$tags[] = "minecraft:is_" . $toolType;
			$tags[] = "minecraft:is_tool";
			if($item instanceof TieredTool){
				$tags[] = "minecraft:" . match($item->getTier()){
					ToolTier::WOOD => "wooden",
					ToolTier::GOLD => "golden",
					default => strtolower($item->getTier()->name)
				} . "_tier";
			}
		}
		if($item instanceof Armor){
			foreach(self::ARMOR_SLOTS as [$slot, $clientSlot, $enchantSlot]){
				if($slot === $item->getArmorSlot()){
					$properties->setString("enchantable_slot", $enchantSlot)->setInt("enchantable_value", $item->getEnchantability());
					$components->setTag("minecraft:enchantable", CompoundTag::create()->setString("slot", $enchantSlot)->setByte("value", $item->getEnchantability()));
					$components->setTag("minecraft:wearable", CompoundTag::create()
						->setByte("hides_player_location", 0)
						->setInt("protection", $item->getDefensePoints())
						->setString("slot", $clientSlot));
					$tags[] = "minecraft:is_armor";
				}
			}
		}
		if($item instanceof Food){
			$drink = $item instanceof CustomFood && $item->isDrink();
			$nutrition = $item->getFoodRestore();
			$properties->setInt("use_duration", 32)->setInt("use_animation", $drink ? 2 : 1);
			$components->setTag("minecraft:food", CompoundTag::create()
				->setByte("can_always_eat", $item->requiresHunger() ? 0 : 1)
				->setInt("nutrition", $nutrition)
				->setFloat("saturation_modifier", $item->getSaturationRestore() / max(1, $nutrition) / 2)
				->setTag("using_converts_to", CompoundTag::create()));
			$components->setTag("minecraft:use_animation", CompoundTag::create()->setString("value", $drink ? "drink" : "eat"));
			$components->setTag("minecraft:use_modifiers", CompoundTag::create()
				->setByte("emit_vibrations", 1)
				->setFloat("movement_modifier", 0.35)
				->setString("start_using", "always")
				->setFloat("use_duration", 1.6));
			$tags[] = "minecraft:is_food";
		}
		if($item->getCooldownTicks() > 0 && $item->getCooldownTag() !== null){
			$components->setTag("minecraft:cooldown", CompoundTag::create()
				->setString("category", $item->getCooldownTag())
				->setFloat("duration", $item->getCooldownTicks() / 20)
				->setString("type", "use"));
		}
		if($item->getFuelTime() > 0){
			$components->setTag("minecraft:fuel", CompoundTag::create()->setFloat("duration", $item->getFuelTime() / 20));
		}
		if($item->isFireProof()){
			$components->setTag("minecraft:fire_resistant", $value(true));
		}
		if($settings->repairMaterial !== null){
			//custom items may be registered later than this one
			$repair = CustomBlockDefinition::isValidId($settings->repairMaterial) ? $settings->repairMaterial :
				GlobalItemDataHandlers::getSerializer()->serializeType(self::parseItem($settings->repairMaterial))->getName();
			$components->setTag("minecraft:repairable", CompoundTag::create()->setTag("repair_items", new ListTag([CompoundTag::create()
				->setTag("items", new ListTag([CompoundTag::create()->setString("name", $repair)], NBT::TAG_Compound))
				->setString("repair_amount", "query.max_durability * 0.25")], NBT::TAG_Compound)));
		}
		if($tags !== []){
			$list = new ListTag(array_map(fn(string $tag) => new StringTag($tag), $tags), NBT::TAG_String);
			$components->setTag("item_tags", $list);
			$components->setTag("minecraft:tags", CompoundTag::create()->setTag("tags", clone $list));
		}
		return CompoundTag::create()
			->setTag("components", $components)
			->setInt("id", $runtimeId)
			->setString("name", $settings->id);
	}

	/**
	 * @internal remembers "recipe" and "recipes" of an item or block, they can use items that are registered later
	 *
	 * @param array<mixed>          $settings
	 * @param \Closure(string):void $warn
	 */
	public static function addRecipes(string $identifier, array $settings, \Closure $warn) : void{
		$recipes = is_array($settings["recipes"] ?? null) ? array_values($settings["recipes"]) : [];
		if(isset($settings["recipe"])){
			$recipes[] = $settings["recipe"];
		}
		foreach($recipes as $recipe){
			if(is_array($recipe)){
				self::$recipes[] = [$identifier, $recipe, $warn];
			}else{
				$warn("recipe must be a list of settings");
			}
		}
	}

	/**
	 * @internal
	 * Main thread, after plugins were loaded and before worlds are: recipes and the resource pack.
	 */
	public static function finish(string $dataPath, ResourcePackManager $packs, CraftingManager $crafting, \Logger $logger) : void{
		CustomBlocks::close();
		foreach(self::$recipes as [$identifier, $recipe, $_]){
			try{
				self::registerRecipe($crafting, $identifier, $recipe);
			}catch(\InvalidArgumentException $e){
				$logger->warning("[Custom items] Recipe of $identifier: " . $e->getMessage());
			}
		}
		self::$recipes = [];
		if(self::$items === [] && CustomBlocks::getAll() === [] && CustomEntities::getTypes() === []){
			return;
		}
		try{
			$packs->setResourceStack([...$packs->getResourceStack(), new ZippedResourcePack(self::buildPack($dataPath))]);
		}catch(\Throwable $e){
			$logger->error("[Custom items] The resource pack with the textures could not be built: " . $e->getMessage());
		}
	}

	/** @param array<mixed> $recipe */
	private static function registerRecipe(CraftingManager $crafting, string $identifier, array $recipe) : void{
		$result = self::parseItem($identifier)->setCount(max(1, min(64, (int) ($recipe["amount"] ?? 1))));
		if(isset($recipe["pattern"])){
			$key = $recipe["key"] ?? [];
			if(!is_array($recipe["pattern"]) || !is_array($key)){
				throw new \InvalidArgumentException("pattern must be a list of rows and key a list of letters");
			}
			$ingredients = [];
			foreach($key as $letter => $item){
				$ingredients[(string) $letter] = self::ingredient((string) $item);
			}
			$crafting->registerShapedRecipe(new ShapedRecipe(array_map(fn(mixed $row) => (string) $row, array_values($recipe["pattern"])), $ingredients, [$result]));
		}elseif(isset($recipe["ingredients"])){
			if(!is_array($recipe["ingredients"]) || $recipe["ingredients"] === []){
				throw new \InvalidArgumentException("ingredients must be a list of items");
			}
			$ingredients = [];
			foreach($recipe["ingredients"] as $item => $count){
				[$item, $count] = array_is_list($recipe["ingredients"]) ? [$count, 1] : [$item, $count];
				for($i = 0; $i < (int) $count; ++$i){
					$ingredients[] = self::ingredient((string) $item);
				}
			}
			$crafting->registerShapelessRecipe(new ShapelessRecipe($ingredients, [$result], ShapelessRecipeType::CRAFTING));
		}elseif(isset($recipe["smelt"])){
			foreach(is_array($recipe["furnaces"] ?? null) ? $recipe["furnaces"] : [$recipe["furnaces"] ?? "furnace"] as $name){
				$type = null;
				foreach(FurnaceType::cases() as $case){
					$type = strtolower($case->name) === strtolower((string) $name) ? $case : $type;
				}
				$crafting->getFurnaceRecipeManager($type ?? throw new \InvalidArgumentException("unknown furnace \"$name\""))
					->register(new FurnaceRecipe($result, self::ingredient((string) $recipe["smelt"])));
			}
		}else{
			throw new \InvalidArgumentException("expected pattern and key, ingredients or smelt");
		}
	}

	private static function parseItem(string $name) : Item{
		return StringToItemParser::getInstance()->parse($name) ?? throw new \InvalidArgumentException("unknown item \"$name\"");
	}

	private static function ingredient(string $name) : RecipeIngredient{
		//#minecraft:planks = any item with this tag
		return str_starts_with($name, "#") ? new TagWildcardRecipeIngredient(substr($name, 1)) : new ExactRecipeIngredient(self::parseItem($name));
	}

	/** Draws armour on the player, the same way the vanilla pack does it. */
	private static function attachable(string $identifier, string $texture, string $slot) : string{
		[, , , $geometry, $variable] = self::ARMOR_SLOTS[$slot];
		return json_encode([
			"format_version" => "1.8.0",
			"minecraft:attachable" => ["description" => [
				"identifier" => $identifier,
				"materials" => ["default" => "armor", "enchanted" => "armor_enchanted"],
				"textures" => ["default" => $texture, "enchanted" => "textures/misc/enchanted_item_glint"],
				"geometry" => ["default" => "geometry.humanoid.armor.$geometry"],
				"scripts" => ["parent_setup" => "variable.{$variable}_layer_visible = 0.0;"],
				"render_controllers" => ["controller.render.armor"]
			]]
		], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	}

	/** @return string path of the pack */
	private static function buildPack(string $dataPath) : string{
		$files = [];
		$textureData = [];
		$lang = "";
		foreach(self::$settings as $identifier => $settings){
			$key = str_replace(":", "_", $identifier);
			$files["textures/items/" . $key . ".png"] = (string) file_get_contents($settings->texture);
			$textureData[$key] = ["textures" => "textures/items/" . $key];
			$lang .= "item." . $identifier . ".name=" . $settings->name . "\n";
			$item = self::$items[$identifier];
			if($settings->wornTexture !== null && $item instanceof Armor){
				$files["textures/models/armor/" . $key . ".png"] = (string) file_get_contents($settings->wornTexture);
				foreach(self::ARMOR_SLOTS as $slot => [$inventorySlot]){
					if($inventorySlot === $item->getArmorSlot()){
						$files["attachables/" . $key . ".json"] = self::attachable($identifier, "textures/models/armor/" . $key, $slot);
					}
				}
			}
		}
		foreach([...CustomBlocks::packFiles(), ...CustomEntities::packFiles()] as $name => $data){
			$files[$name] = $data;
		}
		$lang .= ($files["texts/blocks.lang"] ?? "") . ($files["texts/entities.lang"] ?? "");
		unset($files["texts/blocks.lang"], $files["texts/entities.lang"]);
		$files["textures/item_texture.json"] = (string) json_encode(["resource_pack_name" => "betterpmmp_custom_items", "texture_name" => "atlas.items", "texture_data" => $textureData], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$files["texts/en_US.lang"] = $lang;
		$files["texts/de_DE.lang"] = $lang;
		$files["texts/languages.json"] = '["en_US","de_DE"]';

		//same contents => same id and version => the client keeps its cached copy
		$hash = md5((string) json_encode(array_map(fn(string $data) => md5($data), $files)));
		$uuid = sprintf("%s-%s-4%s-8%s-%s", substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), substr($hash, 17, 3), substr($hash, 20, 12));
		$moduleUuid = sprintf("%s-%s-4%s-8%s-%s", substr(md5($hash), 0, 8), substr(md5($hash), 8, 4), substr(md5($hash), 13, 3), substr(md5($hash), 17, 3), substr(md5($hash), 20, 12));
		$version = [1, (int) hexdec(substr($hash, 0, 4)), (int) hexdec(substr($hash, 4, 4))];
		$files["manifest.json"] = (string) json_encode([
			"format_version" => 2,
			"header" => ["name" => "BetterPMMP custom content", "description" => "Textures and models of the server's custom items, blocks and entities", "uuid" => $uuid, "version" => $version, "min_engine_version" => [1, 21, 0]],
			"modules" => [["type" => "resources", "uuid" => $moduleUuid, "version" => $version]],
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

		$path = Path::join($dataPath, "betterpmmp_custom_items.mcpack");
		$zip = new \ZipArchive();
		if($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true){
			throw new \RuntimeException("cannot write $path");
		}
		foreach($files as $name => $data){
			$zip->addFromString($name, $data);
		}
		$zip->close();
		return $path;
	}

	private const EXAMPLE = <<<'YAML'
# BetterPMMP custom items
#
# Every entry adds an item. Put its texture (PNG, square, e.g. 16x16) into the folder "custom_items".
# The textures are sent to Bedrock players as a resource pack automatically.
# After a change, restart the server. Give an item with: /give @s myserver:ruby
#
# Settings:
#   name           shown name
#   texture        file in custom_items/ (default: <name after the colon>.png)
#   max-stack      1 to 64 (default 64)
#   hand-equipped  true = held like a tool (default false)
#   glint          true = enchantment glint (default false)
#   food           makes it edible: nutrition (hunger points), saturation, can-always-eat
#                  drink: true, returns: bowl, effects: {speed: {seconds: 10, level: 2, chance: 0.5}}
#   tool           makes it a tool: type (pickaxe, axe, shovel, hoe, sword), tier (wood, stone, iron, gold,
#                  diamond, netherite, copper; default iron), durability, attack, speed (defaults from the tier)
#   armor          makes it armour: slot (helmet, chestplate, leggings, boots), defense, durability, toughness,
#                  material (leather, iron, gold, diamond, ...: enchantability, sound and repair) and
#                  texture: picture worn on the body, 64x32 laid out like vanilla armour textures
#   lore           text below the name, one line or a list
#   cooldown       seconds until it can be used again (plugins react to PlayerItemUseEvent)
#   fuel           seconds it burns in a furnace
#   fireproof      true = does not burn in fire or lava
#   repair-with    item that repairs it in the anvil
#   off-hand       false = not in the off hand
#   category       creative tab: items, equipment, nature, construction or none
#   recipe         one recipe, or recipes: a list of them. Three kinds:
#                    {pattern: [" R ", "RSR"], key: {R: "myserver:ruby", S: stick}, amount: 1}
#                    {ingredients: {"myserver:ruby": 2, stick: 1}, amount: 4}
#                    {smelt: "myserver:ruby_ore", furnaces: [furnace, blast_furnace]}
#                  "#minecraft:planks" stands for every item with this tag
#
# Plugins can add items with the same settings: pocketmine\item\custom\CustomItems::register() in onLoad()
#
# Example (remove the # in front of the lines to use it):
#
# items:
#   myserver:ruby:
#     name: "Ruby"
#     texture: ruby.png
#   myserver:ruby_sword:
#     name: "Ruby Sword"
#     tool:
#       type: sword
#       tier: diamond
#       attack: 8
#       durability: 2000
#     repair-with: "myserver:ruby"
#     recipe:
#       pattern: ["R", "R", "S"]
#       key: {R: "myserver:ruby", S: stick}
#   myserver:ruby_helmet:
#     name: "Ruby Helmet"
#     armor:
#       slot: helmet
#       defense: 3
#       durability: 400
#       texture: ruby_armor.png
#   myserver:golden_bread:
#     name: "Golden Bread"
#     food:
#       nutrition: 8
#       saturation: 12.8
#       can-always-eat: true

items: {}
YAML;
}
