<?php

/*
 * BetterPMMP - custom entities from custom_entities.yml.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\block\custom\CustomBlocks;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\Mob;
use pocketmine\item\custom\CustomItems;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\AvailableActorIdentifiersPacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\utils\Config;
use pocketmine\utils\Filesystem;
use pocketmine\world\GameRules;
use pocketmine\world\World;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function array_rand;
use function ceil;
use function cos;
use function count;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getimagesizefromstring;
use function in_array;
use function is_a;
use function is_array;
use function is_dir;
use function json_encode;
use function max;
use function min;
use function mkdir;
use function mt_getrandmax;
use function mt_rand;
use function round;
use function sin;
use function str_replace;
use function sys_get_temp_dir;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const M_PI;

/**
 * Lets server owners add creatures without a plugin:
 *
 *   custom_entities.yml                  the list (created with an example on first start)
 *   custom_entities/                     skins, Blockbench models, animations and sounds
 *
 * Plugins call {@link CustomEntities::register()} in onLoad().
 *
 * They are summoned with /summon or their spawn egg and saved with the world. The client gets model, skin,
 * animations and sounds through the custom resource pack.
 */
final class CustomEntities{
	private const BASE_RUNTIME_ID = 5000;

	/** @var array<string, CustomEntityType> */
	private static array $types = [];
	/**
	 * @var string[] identifier => class
	 * @phpstan-var array<string, class-string<Mob&CustomEntity>>
	 */
	private static array $classes = [];
	/** @var array<int, int> world id => calls of tickSpawning() */
	private static array $spawnCalls = [];
	private static ?string $eggDirectory = null;

	private function __construct(){
		//NOOP
	}

	/** @return array<string, CustomEntityType> */
	public static function getTypes() : array{
		return self::$types;
	}

	public static function get(string $identifier) : ?CustomEntityType{
		return self::$types[$identifier] ?? null;
	}

	/** @internal reads custom_entities.yml */
	public static function load(string $dataPath, \Logger $logger) : void{
		$file = Path::join($dataPath, "custom_entities.yml");
		if(!file_exists($file)){
			@file_put_contents($file, self::EXAMPLE);
		}
		$dir = Path::join($dataPath, "custom_entities");
		if(!is_dir($dir)){
			@mkdir($dir);
		}
		self::$eggDirectory = Path::join($dir, "spawn_eggs");
		$entries = (new Config($file, Config::YAML, ["entities" => []]))->get("entities", []);
		foreach(is_array($entries) ? $entries : [] as $identifier => $data){
			$identifier = (string) $identifier;
			if(!is_array($data)){
				$logger->warning("[Custom entities] $identifier: expected a list of settings");
				continue;
			}
			try{
				self::add($identifier, $data, null, $dir, fn(string $message) => $logger->warning("[Custom entities] $identifier: $message"));
			}catch(\InvalidArgumentException $e){
				$logger->warning("[Custom entities] $identifier: " . $e->getMessage());
			}
		}
		if(self::$types !== []){
			$logger->info("[Custom entities] " . count(self::$types) . " custom entit" . (count(self::$types) === 1 ? "y" : "ies") . " loaded");
		}
	}

	/**
	 * Adds an entity from a plugin. Call it in onLoad(), before worlds are loaded:
	 *
	 *     CustomEntities::register("myplugin:ghost", ["texture" => $this->getResourcePath("ghost.png"), "movement" => "fly"]);
	 *
	 * For own behaviour pass a class. It extends the one that fits the settings:
	 *
	 *     CustomPassiveEntity   walks, behaviour passive
	 *     CustomHostileEntity   walks, behaviour hostile or neutral
	 *     CustomFreeEntity      movement fly or swim
	 *
	 * @param array<string, mixed> $settings the same settings as in custom_entities.yml; files with full path
	 * @param string|null          $class    your own class
	 * @phpstan-param class-string<Mob&CustomEntity>|null $class
	 *
	 * @throws \InvalidArgumentException if the id, the settings or the class are wrong or the id is taken
	 * @throws \LogicException if worlds are loaded already
	 */
	public static function register(string $identifier, array $settings, ?string $class = null) : CustomEntityType{
		if(CustomBlocks::isClosed()){
			throw new \LogicException("Custom entities can only be registered before worlds are loaded, call this in your plugin's onLoad()");
		}
		return self::add($identifier, $settings, $class, "", fn(string $message) => throw new \InvalidArgumentException("$identifier: $message"));
	}

	/**
	 * A new entity of this kind. It appears after spawnToAll().
	 *
	 * @throws \InvalidArgumentException if there is no such entity
	 */
	public static function create(string $identifier, Location $location, ?CompoundTag $nbt = null) : Mob&CustomEntity{
		$type = self::$types[$identifier] ?? throw new \InvalidArgumentException("There is no custom entity $identifier");
		$class = self::$classes[$identifier];
		return new $class($location, $nbt, $type);
	}

	/** Item id of an entity's spawn egg. */
	public static function spawnEggId(string $identifier) : string{
		return $identifier . "_spawn_egg";
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @phpstan-param class-string<Mob&CustomEntity>|null $class
	 */
	private static function add(string $identifier, array $data, ?string $class, string $directory, \Closure $warn) : CustomEntityType{
		if(isset(self::$types[$identifier])){
			throw new \InvalidArgumentException("$identifier is already registered");
		}
		$type = CustomEntityType::fromSettings($identifier, $data, $directory, $warn);
		$base = match(true){
			$type->movement !== CustomEntityType::WALK => CustomFreeEntity::class,
			$type->fights() => CustomHostileEntity::class,
			default => CustomPassiveEntity::class
		};
		$class ??= $base;
		if(!is_a($class, $base, true) || (new \ReflectionClass($class))->isAbstract()){
			throw new \InvalidArgumentException("$class must extend $base for these settings");
		}
		if($type->spawnEgg !== null){
			$texture = $type->spawnEgg["texture"];
			if($texture === null){
				$eggs = self::$eggDirectory ?? Path::join(sys_get_temp_dir(), "betterpmmp_spawn_eggs");
				if(!is_dir($eggs)){
					@mkdir($eggs, 0777, true);
				}
				$texture = Path::join($eggs, str_replace(":", "_", $identifier) . ".png");
				Filesystem::safeFilePutContents($texture, SpawnEggTexture::draw($type->spawnEgg["base"], $type->spawnEgg["spots"]));
			}
			$name = $type->name . " Spawn Egg";
			CustomItems::register(self::spawnEggId($identifier), ["name" => $name, "texture" => $texture, "category" => "nature"], new CustomSpawnEgg(new ItemIdentifier(ItemTypeIds::newId()), $name, $identifier));
		}
		EntityFactory::getInstance()->register($class, fn(World $world, CompoundTag $nbt) : \pocketmine\entity\Entity => self::create($identifier, EntityDataHelper::parseLocation($nbt, $world), $nbt), [$identifier]);
		self::$types[$identifier] = $type;
		self::$classes[$identifier] = $class;
		return $type;
	}

	/**
	 * Natural spawning of custom entities that have a "spawn" section, every 10 seconds around a random player:
	 * in the given biomes and dimension, 24-48 blocks away, at most max-nearby of the kind within 64 blocks.
	 * Hostile ones only where it is dark (block light 0, night or under a roof).
	 */
	public static function tickSpawning(World $world) : void{
		//called every 10 ticks per world: try every 20th call (10 seconds)
		if(self::$types === [] || (self::$spawnCalls[$world->getId()] = (self::$spawnCalls[$world->getId()] ?? 0) + 1) % 20 !== 0){
			return;
		}
		if(!GameRules::bool($world, "domobspawning")){
			return;
		}
		$players = $world->getPlayers();
		if($players === []){
			return;
		}
		$player = $players[array_rand($players)];
		$dimension = match($world->getDimensionId()){
			DimensionIds::NETHER => "nether",
			DimensionIds::THE_END => "the_end",
			default => "overworld",
		};
		$time = $world->getTimeOfDay();
		$night = $time >= World::TIME_NIGHT && $time < World::TIME_SUNRISE;
		foreach(self::$types as $identifier => $type){
			$rule = $type->spawn;
			if($rule === null || $rule["dimension"] !== $dimension || mt_rand() / mt_getrandmax() > $rule["chance"] || ($type->huntsPlayers() && $world->getDifficulty() === World::DIFFICULTY_PEACEFUL)){
				continue;
			}
			if(($rule["time"] === "night" && !$night) || ($rule["time"] === "day" && $night)){
				continue;
			}
			$nearby = self::countNearby($world, $identifier, $player->getPosition());
			if($nearby >= $rule["max"]){
				continue;
			}
			$angle = mt_rand() / mt_getrandmax() * M_PI * 2;
			$distance = mt_rand(24, 48);
			$x = $player->getPosition()->getFloorX() + (int) (cos($angle) * $distance);
			$z = $player->getPosition()->getFloorZ() + (int) (sin($angle) * $distance);
			if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
				continue;
			}
			$y = self::findSpawnHeight($world, $x, $z, $player->getPosition()->getFloorY(), $rule["place"], $type);
			if($y === null){
				continue;
			}
			if($rule["biomes"] !== []){
				$biome = LegacyBiomeIdToStringIdMap::getInstance()->legacyToString($world->getBiomeId($x, $y, $z)) ?? "";
				if(!in_array(str_replace("minecraft:", "", $biome), $rule["biomes"], true)){
					continue;
				}
			}
			if($type->isHostile() && ($world->getBlockLightAt($x, $y, $z) > 0 || ($world->getRealBlockSkyLightAt($x, $y, $z) > 7 && !$night))){
				continue;
			}
			$count = min($rule["max"] - $nearby, mt_rand($rule["group"][0], $rule["group"][1]));
			for($i = 0; $i < $count; ++$i){
				//the group spreads where there is room, otherwise it starts on one spot
				$dx = mt_rand(-2, 2);
				$dz = mt_rand(-2, 2);
				if(!$world->isChunkLoaded(($x + $dx) >> 4, ($z + $dz) >> 4) || !self::fits($world, $x + $dx, $y, $z + $dz, $type)){
					$dx = $dz = 0;
				}
				$entity = self::create($identifier, Location::fromObject(new Vector3($x + $dx + 0.5, $y, $z + $dz + 0.5), $world, mt_rand(0, 359), 0));
				$entity->markNaturalSpawned();
				$entity->spawnToAll();
			}
		}
	}

	private static function countNearby(World $world, string $identifier, Vector3 $center) : int{
		$count = 0;
		foreach($world->getEntities() as $entity){
			if($entity instanceof CustomEntity && $entity instanceof Living && $entity->getIdentifier() === $identifier && $entity->getPosition()->distanceSquared($center) < 64 * 64){
				++$count;
			}
		}
		return $count;
	}

	/** Feet position for a new entity in this column, null if there is no suitable one. */
	private static function findSpawnHeight(World $world, int $x, int $z, int $near, string $place, CustomEntityType $type) : ?int{
		if($place === "any"){
			$place = mt_rand(0, 1) === 0 ? "surface" : "cave";
		}
		if($world->getDimensionId() === DimensionIds::NETHER && $place !== "water"){
			$place = "cave"; //the highest block there is the bedrock ceiling
		}
		$top = $world->getHighestBlockAt($x, $z);
		if($top === null){
			return null;
		}
		switch($place){
			case "surface":
				return self::fits($world, $x, $top + 1, $z, $type) ? $top + 1 : null;
			case "air":
				$y = $top + mt_rand(6, 20);
				return self::fits($world, $x, $y, $z, $type) ? $y : null;
			case "water":
				$bottom = $top;
				while($bottom > $world->getMinY() && $world->getBlockAt($x, $bottom, $z) instanceof \pocketmine\block\Water){
					--$bottom;
				}
				$y = $top > $bottom ? mt_rand($bottom + 1, $top) : null;
				return $y !== null && self::fits($world, $x, $y, $z, $type) ? $y : null;
			default:
				$spots = [];
				for($y = max($world->getMinY() + 1, $near - 24); $y <= min($top - 1, $near + 24); ++$y){
					if(self::fits($world, $x, $y, $z, $type)){
						$spots[] = $y;
					}
				}
				return $spots !== [] ? $spots[array_rand($spots)] : null;
		}
	}

	/** Whether there is room for the entity; walking ones need solid ground, swimmers water. */
	private static function fits(World $world, int $x, int $y, int $z, CustomEntityType $type) : bool{
		$height = max(1, (int) ceil($type->height * $type->scale));
		if(!$world->isInWorld($x, $y - 1, $z) || !$world->isInWorld($x, $y + $height, $z)){
			return false;
		}
		if($type->movement === CustomEntityType::WALK && !$world->getBlockAt($x, $y - 1, $z)->isSolid()){
			return false;
		}
		for($i = 0; $i < $height; ++$i){
			$block = $world->getBlockAt($x, $y + $i, $z);
			if($type->movement === CustomEntityType::SWIM){
				if($i === 0 && !$block instanceof \pocketmine\block\Water){
					return false;
				}
			}elseif($block instanceof \pocketmine\block\Liquid){
				return false;
			}
			if($block->isSolid()){
				return false;
			}
		}
		return true;
	}

	/** The identifier list for the client with the custom entities added (they can be summoned with commands). */
	public static function actorIdentifiers(AvailableActorIdentifiersPacket $vanilla) : AvailableActorIdentifiersPacket{
		if(self::$types === []){
			return $vanilla;
		}
		$root = clone $vanilla->identifiers->getRoot();
		if(!$root instanceof CompoundTag){
			return $vanilla;
		}
		$list = $root->getListTag("idlist") ?? new ListTag([], \pocketmine\nbt\NBT::TAG_Compound);
		$list = clone $list;
		$index = 0;
		foreach(self::$types as $identifier => $_){
			$list->push(CompoundTag::create()
				->setString("bid", "")
				->setByte("hasspawnegg", 0)
				->setString("id", $identifier)
				->setInt("rid", self::BASE_RUNTIME_ID + $index++)
				->setByte("summonable", 1)
				->setByte("experimental", 0));
		}
		$root->setTag("idlist", $list);
		return AvailableActorIdentifiersPacket::create(new CacheableNbt($root));
	}

	/**
	 * Client entity definitions, models, skins, animations and sounds for the resource pack.
	 * @return array<string, string> path in the pack => contents
	 */
	public static function packFiles() : array{
		$files = [];
		$sounds = [];
		foreach(self::$types as $identifier => $type){
			$key = str_replace(":", "_", $identifier);
			$textures = [];
			foreach($type->textures as $index => $texture){
				$path = "textures/entity/betterpmmp/" . $key . ($index > 0 ? "_$index" : "");
				$files[$path . ".png"] = (string) file_get_contents($texture);
				$textures[$index === 0 ? "default" : "variant_$index"] = $path;
			}
			if($type->geometry !== null){
				$geometryJson = (string) file_get_contents($type->geometry);
				$geometry = (string) CustomEntityType::geometryIdentifier($geometryJson);
				$files["models/entity/" . $key . ".geo.json"] = $geometryJson;
			}else{
				$geometry = "geometry.betterpmmp." . $key;
				$files["models/entity/" . $key . ".geo.json"] = self::boxGeometry($geometry, $type, (string) file_get_contents($type->textures[0]));
			}
			$controller = "controller.render.default";
			if(count($textures) > 1){
				$controller = "controller.render.betterpmmp_" . $key;
				$skins = [];
				foreach(array_keys($textures) as $name){
					$skins[] = "Texture.$name";
				}
				$files["render_controllers/" . $key . ".render_controllers.json"] = (string) json_encode([
					"format_version" => "1.8.0",
					"render_controllers" => [$controller => [
						"arrays" => ["textures" => ["Array.skins" => $skins]],
						"geometry" => "Geometry.default",
						"materials" => [["*" => "Material.default"]],
						"textures" => ["Array.skins[query.variant]"],
					]],
				], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			}
			$description = [
				"identifier" => $identifier,
				"materials" => ["default" => $type->material],
				"textures" => $textures,
				"geometry" => ["default" => $geometry],
				"render_controllers" => [$controller],
			];
			if($type->holds !== null){
				$description["enable_attachables"] = true;
			}
			if($type->animationFile !== null && $type->animations !== []){
				$files["animations/" . $key . ".animation.json"] = (string) file_get_contents($type->animationFile);
				$description["animations"] = $type->animations;
				//idle, walk and sit run on the client; the server plays attack, hurt, ... when they happen
				$animate = [];
				if(isset($type->animations["idle"])){
					$animate[] = isset($type->animations["sit"]) ? ["idle" => "!query.is_sitting"] : "idle";
				}
				if(isset($type->animations["walk"])){
					$animate[] = ["walk" => "query.modified_move_speed"];
				}
				if(isset($type->animations["sit"])){
					$animate[] = ["sit" => "query.is_sitting"];
				}
				if($animate !== []){
					$description["scripts"] = ["animate" => $animate];
				}
			}
			foreach($type->soundFiles as $sound => $file){
				$path = "sounds/betterpmmp/" . str_replace(["betterpmmp.", "."], ["", "_"], $sound);
				$files[$path . ".ogg"] = (string) file_get_contents($file);
				$sounds[$sound] = ["category" => $type->isHostile() ? "hostile" : "neutral", "sounds" => [$path]];
			}
			$files["entity/" . $key . ".entity.json"] = (string) json_encode([
				"format_version" => "1.10.0",
				"minecraft:client_entity" => ["description" => $description],
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			$files["texts/entities.lang"] = ($files["texts/entities.lang"] ?? "") . "entity." . $identifier . ".name=" . $type->name . "\n";
		}
		if($sounds !== []){
			$files["sounds/sound_definitions.json"] = (string) json_encode(["format_version" => "1.14.0", "sound_definitions" => $sounds], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		}
		return $files;
	}

	/** A plain box of the entity's size, the skin laid out like a Blockbench box UV. */
	private static function boxGeometry(string $identifier, CustomEntityType $type, string $skin) : string{
		$size = @getimagesizefromstring($skin);
		$textureWidth = is_array($size) ? $size[0] : 64;
		$textureHeight = is_array($size) ? $size[1] : 64;
		$w = round($type->width * 16, 2);
		$h = round($type->height * 16, 2);
		return (string) json_encode([
			"format_version" => "1.12.0",
			"minecraft:geometry" => [[
				"description" => ["identifier" => $identifier, "texture_width" => $textureWidth, "texture_height" => $textureHeight, "visible_bounds_width" => max(1, $type->width * 2), "visible_bounds_height" => max(1, $type->height + 1), "visible_bounds_offset" => [0, $type->height / 2, 0]],
				"bones" => [["name" => "body", "pivot" => [0, 0, 0], "cubes" => [["origin" => [-$w / 2, 0, -$w / 2], "size" => [$w, $h, $w], "uv" => [0, 0]]]]],
			]],
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	}

	private const EXAMPLE = <<<'YAML'
# BetterPMMP custom entities
#
# Every entry adds a creature. Put its skin (PNG) into the folder "custom_entities". A model made with
# Blockbench ("Bedrock Entity", exported as .geo.json) can go there too; without one the creature is a box
# of its size with the skin wrapped around it. Bedrock players get everything as a resource pack.
# Without a model the skin has to be at least (4 x width x 16) pixels wide and (width x 16 + height x 16)
# pixels high, e.g. 64 x 48 for 0.8 x 2 blocks.
# Restart the server after a change. Spawn one with its spawn egg (/give @s myserver:goblin_spawn_egg) or
# with /summon myserver:goblin
#
# Looks:
#   name           shown name
#   texture        skin in custom_entities/ (default: <name after the colon>.png)
#   textures       several skins, every creature gets one of them by chance
#   model          Blockbench model in custom_entities/ (optional)
#   material       solid, transparent (half-transparent skins) or glowing (transparent pixels glow)
#   scale          size factor for model and hit box (default 1)
#   width, height  hit box in blocks before scaling (default 0.6 x 1.8)
#   holds          item in the hand; the model needs a bone called "rightItem"
#   animation-file Blockbench animations in custom_entities/ (.animation.json), with
#   animations     idle, walk, sit, attack, shoot, hurt, death, explode: the animation names in that file
#   sounds         ambient, hurt, death, attack, shoot: a sound of the game (mob.zombie.say), an .ogg file in
#                  custom_entities/ or a list of them
#   boss-bar       {title: "Boss", color: red, parts: 10, range: 64}
#   spawn-egg      false = none, {base: "#5a8f3c", spots: "#2b4a1a"} or a PNG file (default: colours by id)
#
# Behaviour:
#   behaviour      passive (wanders, flees when hit), neutral (fights back) or hostile (hunts)
#   movement       walk, fly or swim
#   targets        what hostile ones hunt (default: player), e.g. [player, villager_v2, "myserver:snail"]
#   health         default 20
#   speed          movement attribute like vanilla (zombie 0.23, cow 0.25; default 0.25)
#   damage         hit damage on Normal (default 3); 0 = does not hit
#   attack-interval  seconds between two hits (default 1)
#   follow-range   how far it notices targets (default 16)
#   hit-effects    {poison: {seconds: 5, level: 1, chance: 0.5}}
#   ignite         seconds the target burns after a hit
#   ranged         shoots: {projectile: arrow, range: 15, interval: 2, speed: 1.6, damage: 4}. Projectiles: arrow,
#                  snowball, fireball, small_fireball, wither_skull, llama_spit (damage works for the first two)
#   explode        blows up next to its target: {power: 3, fuse: 1.5, fire: false, break-blocks: true}
#   immune         list of: fire, fall, drowning, suffocation, projectile, explosion, magic, contact
#   fireproof      true = no fire or lava damage and never burns
#   burns-in-daylight    true = burns in the sun like a zombie
#   knockback-resistance 0 to 1
#
# For passive ones that walk:
#   breeding       items it follows and breeds with, e.g. [wheat, carrot]
#   taming         {items: [bone], chance: 3, health: 40, damage: 4}: one of 3 tries works; the pet follows its
#                  owner, sits after a click and helps in fights if damage is above 0
#
# For all:
#   ride           {seat: [0, 1.1, -0.2], steer: true} or seats: [[...], [...]]; tamable ones only carry their owner
#   experience     dropped experience (default 3)
#   drops          item: 2, item: [min, max] or item: [min, max, chance]
#   spawn          natural spawning: biomes (list, e.g. [plains, forest]; empty = all), dimension
#                  (overworld, nether, the_end), place (surface, cave, any; air for flying ones), group [min, max],
#                  max-nearby (within 64 blocks), chance (0 to 1 per try, every 10 seconds), time (day, night or any).
#                  Hostile ones only spawn in the dark. Those that hunt players never spawn on Peaceful
#
# Never remove or rename an entity that already exists in a world: it would be deleted when its chunk loads.
#
# Plugins can add entities with the same settings and own classes:
# pocketmine\entity\custom\CustomEntities::register() in onLoad()
#
# Example (remove the # in front of the lines to use it):
#
# entities:
#   myserver:goblin:
#     name: "Goblin"
#     behaviour: hostile
#     texture: goblin.png
#     model: goblin.geo.json
#     health: 16
#     speed: 0.28
#     damage: 4
#     hit-effects:
#       poison: {seconds: 4, chance: 0.3}
#     drops:
#       gold_nugget: [1, 3]
#       diamond: [1, 1, 0.05]
#     sounds:
#       ambient: mob.zombie.say
#       hurt: goblin_hurt.ogg
#     animation-file: goblin.animation.json
#     animations:
#       walk: animation.goblin.walk
#       attack: animation.goblin.attack
#     spawn:
#       biomes: [plains, forest]
#       group: [1, 3]
#       time: night
#   myserver:snail:
#     name: "Snail"
#     textures: [snail.png, snail_red.png]
#     width: 0.5
#     height: 0.4
#     speed: 0.1
#     breeding: [wheat_seeds]
#   myserver:griffin:
#     name: "Griffin"
#     texture: griffin.png
#     movement: fly
#     width: 1.4
#     height: 1.6
#     speed: 0.4
#     ride: {seat: [0, 1.3, 0]}

entities: {}
YAML;
}
