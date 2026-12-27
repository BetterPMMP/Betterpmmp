<?php

/*
 * BetterPMMP - the checked settings of one custom entity.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\block\custom\CustomBlockDefinition;
use pocketmine\entity\effect\StringToEffectParser;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\network\mcpe\protocol\types\BossBarColor;
use pocketmine\network\mcpe\protocol\types\BossBarOverlay;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_string;
use function json_decode;
use function max;
use function min;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

final class CustomEntityType{
	private const KNOWN = [
		"name", "texture", "textures", "model", "material", "animation-file", "animations", "sounds", "behaviour", "behavior", "movement", "targets",
		"health", "speed", "damage", "attack-interval", "follow-range", "width", "height", "scale", "experience", "drops", "fireproof", "immune",
		"knockback-resistance", "burns-in-daylight", "hit-effects", "ignite", "ranged", "explode", "boss-bar", "holds", "breeding", "taming", "ride",
		"spawn-egg", "spawn"
	];
	public const PASSIVE = "passive";
	public const NEUTRAL = "neutral";
	public const HOSTILE = "hostile";
	public const WALK = "walk";
	public const FLY = "fly";
	public const SWIM = "swim";
	public const PROJECTILES = ["arrow", "snowball", "fireball", "small_fireball", "wither_skull", "llama_spit"];
	private const SOUNDS = ["ambient", "hurt", "death", "attack", "shoot"];
	private const MATERIALS = ["solid" => "entity_alphatest", "transparent" => "entity_alphablend", "glowing" => "entity_emissive_alpha"];
	private const FIRE = [EntityDamageEvent::CAUSE_FIRE, EntityDamageEvent::CAUSE_FIRE_TICK, EntityDamageEvent::CAUSE_LAVA];
	private const CAUSES = [
		"fire" => self::FIRE,
		"fall" => [EntityDamageEvent::CAUSE_FALL],
		"drowning" => [EntityDamageEvent::CAUSE_DROWNING],
		"suffocation" => [EntityDamageEvent::CAUSE_SUFFOCATION],
		"projectile" => [EntityDamageEvent::CAUSE_PROJECTILE],
		"explosion" => [EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION],
		"magic" => [EntityDamageEvent::CAUSE_MAGIC],
		"contact" => [EntityDamageEvent::CAUSE_CONTACT],
	];

	/** @var array<string, list<Item>> parsed item lists, items may be registered after the entity */
	private array $itemCache = [];

	/**
	 * @param list<string>                                      $textures    absolute paths
	 * @param array<string, string>                             $animations  own name => name in the animation file
	 * @param array<string, list<string>>                       $sounds      event => sound names
	 * @param array<string, string>                             $soundFiles  sound name => absolute path
	 * @param list<string>                                      $targets     what hostile entities hunt: "player" or entity ids
	 * @param list<array{string, int, int, float}>              $drops       item name, min count, max count, chance
	 * @param list<int>                                         $immuneTo    damage causes
	 * @param array<string, array{int, int, float}>             $hitEffects  effect name => ticks, level, chance
	 * @param array{projectile: string, damage: ?float, range: float, interval: int, speed: float}|null $ranged
	 * @param array{power: float, fuse: int, fire: bool, blocks: bool}|null $explode
	 * @param array{title: string, color: BossBarColor, overlay: BossBarOverlay, range: float}|null $bossBar
	 * @param list<string>                                      $breedingItems
	 * @param array{items: list<string>, chance: int, health: int, damage: float}|null $taming
	 * @param list<array{float, float, float}>                  $seats
	 * @param array{base: string, spots: string, texture: ?string}|null $spawnEgg
	 * @param array{biomes: list<string>, dimension: string, group: array{int, int}, max: int, chance: float, time: string, place: string}|null $spawn
	 */
	private function __construct(
		public readonly string $identifier,
		public readonly string $name,
		public readonly string $behaviour,
		public readonly string $movement,
		public readonly array $textures,
		public readonly ?string $geometry,
		public readonly string $material,
		public readonly ?string $animationFile,
		public readonly array $animations,
		public readonly array $sounds,
		public readonly array $soundFiles,
		public readonly array $targets,
		public readonly int $health,
		public readonly float $speed,
		public readonly float $damage,
		public readonly int $attackInterval,
		public readonly float $followRange,
		public readonly float $width,
		public readonly float $height,
		public readonly float $scale,
		public readonly int $experience,
		public readonly array $drops,
		public readonly bool $fireproof,
		public readonly array $immuneTo,
		public readonly float $knockbackResistance,
		public readonly bool $burnsInDaylight,
		public readonly array $hitEffects,
		public readonly int $igniteSeconds,
		public readonly ?array $ranged,
		public readonly ?array $explode,
		public readonly ?array $bossBar,
		public readonly ?string $holds,
		public readonly array $breedingItems,
		public readonly ?array $taming,
		public readonly array $seats,
		public readonly bool $steerable,
		public readonly ?array $spawnEgg,
		public readonly ?array $spawn
	){}

	public function isHostile() : bool{
		return $this->behaviour === self::HOSTILE;
	}

	/** Whether it fights back or hunts. */
	public function fights() : bool{
		return $this->behaviour !== self::PASSIVE;
	}

	public function huntsPlayers() : bool{
		return $this->isHostile() && in_array("player", $this->targets, true);
	}

	/**
	 * @param list<string> $names
	 * @return list<Item>
	 */
	public function parseItems(array $names) : array{
		$key = implode("|", $names);
		if(!isset($this->itemCache[$key])){
			$items = [];
			foreach($names as $name){
				$item = StringToItemParser::getInstance()->parse($name);
				if($item !== null){
					$items[] = $item;
				}
			}
			$this->itemCache[$key] = $items;
		}
		return $this->itemCache[$key];
	}

	/**
	 * @param array<mixed>          $data      settings as in custom_entities.yml
	 * @param string                $directory folder of the files, for paths that are not absolute
	 * @param \Closure(string):void $warn      called for settings that are ignored
	 *
	 * @throws \InvalidArgumentException if the entity cannot be used at all
	 */
	public static function fromSettings(string $id, array $data, string $directory, \Closure $warn) : self{
		if(!CustomBlockDefinition::isValidId($id)){
			throw new \InvalidArgumentException("\"$id\" is not a valid id (use namespace:name with a-z, 0-9 and _, not minecraft:)");
		}
		foreach(array_keys($data) as $key){
			if(!in_array($key, self::KNOWN, true)){
				$warn("unknown setting \"$key\"");
			}
		}
		$short = substr($id, (int) strpos($id, ":") + 1);
		$name = (string) ($data["name"] ?? $id);
		$scale = max(0.05, min(20.0, (float) ($data["scale"] ?? 1)));
		$height = max(0.1, (float) ($data["height"] ?? 1.8));
		$behaviour = self::choice($data["behaviour"] ?? $data["behavior"] ?? null, "behaviour", [self::PASSIVE, self::NEUTRAL, self::HOSTILE], self::PASSIVE, $warn);
		$movement = self::choice($data["movement"] ?? null, "movement", [self::WALK, self::FLY, self::SWIM], self::WALK, $warn);
		$damage = max(0.0, (float) ($data["damage"] ?? 3));

		$textures = [];
		foreach(self::strings($data["textures"] ?? $data["texture"] ?? $short . ".png") as $texture){
			$textures[] = CustomBlockDefinition::texture($texture, $directory);
		}
		if($textures === []){
			throw new \InvalidArgumentException("textures is empty");
		}
		$geometry = null;
		if(isset($data["model"])){
			$geometry = CustomBlockDefinition::resolve((string) $data["model"], $directory);
			if(!is_file($geometry) || self::geometryIdentifier((string) file_get_contents($geometry)) === null){
				throw new \InvalidArgumentException("model $geometry is missing or not a Bedrock geometry (.geo.json from Blockbench)");
			}
		}
		[$animationFile, $animations] = self::readAnimations($data, $directory, $warn);
		[$sounds, $soundFiles] = self::readSounds($data, str_replace(":", "_", $id), $directory, $warn);

		$targets = [];
		foreach(self::strings($data["targets"] ?? "player") as $target){
			$target = strtolower($target);
			$targets[] = $target === "player" || str_contains($target, ":") ? $target : "minecraft:" . $target;
		}
		$immuneTo = [];
		foreach(self::strings($data["immune"] ?? []) as $cause){
			if(!isset(self::CAUSES[strtolower($cause)])){
				$warn("immune: \"$cause\" is unknown, use " . implode(", ", array_keys(self::CAUSES)));
				continue;
			}
			$immuneTo = [...$immuneTo, ...self::CAUSES[strtolower($cause)]];
		}
		$fireproof = (bool) ($data["fireproof"] ?? in_array(EntityDamageEvent::CAUSE_LAVA, $immuneTo, true));
		if($fireproof){
			$immuneTo = [...$immuneTo, ...self::FIRE];
		}

		$breeding = $data["breeding"] ?? [];
		$breedingItems = self::strings(is_array($breeding) && !array_is_list($breeding) ? ($breeding["items"] ?? []) : $breeding);
		$taming = null;
		if(($section = self::section($data, "taming", $warn)) !== null){
			$items = self::strings($section["items"] ?? []);
			if($items === []){
				$warn("taming needs items");
			}else{
				$taming = [
					"items" => $items,
					"chance" => max(1, (int) ($section["chance"] ?? 3)),
					"health" => max(1, (int) ($section["health"] ?? $data["health"] ?? 20)),
					"damage" => max(0.0, (float) ($section["damage"] ?? 0)),
				];
			}
		}
		if(($breedingItems !== [] || $taming !== null) && ($behaviour !== self::PASSIVE || $movement !== self::WALK)){
			$warn("breeding and taming only work for passive entities that walk");
			$breedingItems = [];
			$taming = null;
		}

		$seats = [];
		$steerable = true;
		if(($section = self::section($data, "ride", $warn)) !== null){
			$given = $section["seats"] ?? [$section["seat"] ?? [0, $height * 0.75, 0]];
			foreach(is_array($given) ? $given : [] as $seat){
				if(is_array($seat) && count($seat) === 3){
					[$x, $y, $z] = array_values($seat);
					$seats[] = [(float) $x, (float) $y, (float) $z];
				}else{
					$warn("a seat needs three numbers [x, y, z]");
				}
			}
			$steerable = (bool) ($section["steer"] ?? true);
		}

		return new self(
			identifier: $id,
			name: $name,
			behaviour: $behaviour,
			movement: $movement,
			textures: $textures,
			geometry: $geometry,
			material: self::MATERIALS[self::choice($data["material"] ?? null, "material", array_keys(self::MATERIALS), "solid", $warn)],
			animationFile: $animationFile,
			animations: $animations,
			sounds: $sounds,
			soundFiles: $soundFiles,
			targets: $targets,
			health: max(1, (int) ($data["health"] ?? 20)),
			speed: max(0.0, (float) ($data["speed"] ?? 0.25)),
			damage: $damage,
			attackInterval: self::ticks($data["attack-interval"] ?? 1),
			followRange: max(1.0, min(128.0, (float) ($data["follow-range"] ?? 16))),
			width: max(0.1, (float) ($data["width"] ?? 0.6)),
			height: $height,
			scale: $scale,
			experience: max(0, (int) ($data["experience"] ?? 3)),
			drops: self::readDrops($data, $warn),
			fireproof: $fireproof,
			immuneTo: $immuneTo,
			knockbackResistance: max(0.0, min(1.0, (float) ($data["knockback-resistance"] ?? 0))),
			burnsInDaylight: (bool) ($data["burns-in-daylight"] ?? false),
			hitEffects: self::readEffects($data, $warn),
			igniteSeconds: max(0, (int) ($data["ignite"] ?? 0)),
			ranged: self::readRanged($data, $warn),
			explode: self::readExplosion($data, $warn),
			bossBar: self::readBossBar($data, $name, $warn),
			holds: isset($data["holds"]) ? (string) $data["holds"] : null,
			breedingItems: $breedingItems,
			taming: $taming,
			seats: $seats,
			steerable: $steerable,
			spawnEgg: self::readSpawnEgg($data, $id, $directory),
			spawn: self::readSpawning($data, $movement, $behaviour, $warn)
		);
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{?string, array<string, string>}
	 */
	private static function readAnimations(array $data, string $directory, \Closure $warn) : array{
		if(!isset($data["animation-file"])){
			return [null, []];
		}
		$file = CustomBlockDefinition::resolve((string) $data["animation-file"], $directory);
		$known = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
		if(!is_array($known) || !is_array($known["animations"] ?? null)){
			$warn("animation file $file is missing or not a Bedrock animation file (.animation.json)");
			return [null, []];
		}
		$animations = [];
		foreach(is_array($data["animations"] ?? null) ? $data["animations"] : [] as $state => $name){
			if(preg_match('/^[a-z0-9_]+$/', (string) $state) !== 1){
				$warn("animations: \"$state\" may only contain a-z, 0-9 and _");
			}elseif(is_string($name) && isset($known["animations"][$name])){
				$animations[(string) $state] = $name;
			}else{
				$warn("animation \"" . (is_string($name) ? $name : $state) . "\" is not in $file");
			}
		}
		return [$file, $animations];
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{array<string, list<string>>, array<string, string>}
	 */
	private static function readSounds(array $data, string $key, string $directory, \Closure $warn) : array{
		$sounds = [];
		$files = [];
		foreach(self::section($data, "sounds", $warn) ?? [] as $event => $list){
			if(!in_array($event, self::SOUNDS, true)){
				$warn("sounds: \"$event\" is unknown, use " . implode(", ", self::SOUNDS));
				continue;
			}
			foreach(self::strings($list) as $index => $sound){
				if(str_ends_with(strtolower($sound), ".ogg")){
					$path = CustomBlockDefinition::resolve($sound, $directory);
					if(!is_file($path)){
						$warn("sound $path is missing");
						continue;
					}
					$sound = "betterpmmp.$key.$event" . ($index > 0 ? ".$index" : "");
					$files[$sound] = $path;
				}
				$sounds[$event][] = $sound;
			}
		}
		return [$sounds, $files];
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return list<array{string, int, int, float}>
	 */
	private static function readDrops(array $data, \Closure $warn) : array{
		$drops = [];
		foreach(self::section($data, "drops", $warn) ?? [] as $item => $amount){
			//5, [1, 3], [1, 3, 0.5] or {min: 1, max: 3, chance: 0.5}
			if(!is_array($amount)){
				$amount = [(int) $amount, (int) $amount];
			}
			$min = max(0, (int) ($amount["min"] ?? $amount[0] ?? 1));
			$max = max($min, (int) ($amount["max"] ?? $amount[1] ?? $min));
			$drops[] = [(string) $item, $min, $max, max(0.0, min(1.0, (float) ($amount["chance"] ?? $amount[2] ?? 1)))];
		}
		return $drops;
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array<string, array{int, int, float}>
	 */
	private static function readEffects(array $data, \Closure $warn) : array{
		$effects = [];
		foreach(self::section($data, "hit-effects", $warn) ?? [] as $name => $effect){
			if(StringToEffectParser::getInstance()->parse((string) $name) === null){
				$warn("hit-effects: unknown effect \"$name\"");
				continue;
			}
			$effect = is_array($effect) ? $effect : ["seconds" => $effect];
			$effects[(string) $name] = [self::ticks($effect["seconds"] ?? 5), max(1, min(255, (int) ($effect["level"] ?? 1))), max(0.0, min(1.0, (float) ($effect["chance"] ?? 1)))];
		}
		return $effects;
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{projectile: string, damage: ?float, range: float, interval: int, speed: float}|null
	 */
	private static function readRanged(array $data, \Closure $warn) : ?array{
		if(is_string($data["ranged"] ?? null)){
			$data["ranged"] = ["projectile" => $data["ranged"]];
		}
		$section = self::section($data, "ranged", $warn);
		if($section === null){
			return null;
		}
		$projectile = self::choice($section["projectile"] ?? null, "ranged projectile", self::PROJECTILES, "arrow", $warn);
		return [
			"projectile" => $projectile,
			"damage" => isset($section["damage"]) ? max(0.0, (float) $section["damage"]) : null,
			"range" => max(2.0, min(64.0, (float) ($section["range"] ?? 15))),
			"interval" => self::ticks($section["interval"] ?? 2),
			"speed" => max(0.1, min(5.0, (float) ($section["speed"] ?? match($projectile){
				"arrow" => 1.6,
				"snowball", "llama_spit" => 1.5,
				default => 1.0
			}))),
		];
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{power: float, fuse: int, fire: bool, blocks: bool}|null
	 */
	private static function readExplosion(array $data, \Closure $warn) : ?array{
		$section = self::section($data, "explode", $warn);
		return $section === null ? null : [
			"power" => max(0.1, min(20.0, (float) ($section["power"] ?? 3))),
			"fuse" => self::ticks($section["fuse"] ?? 1.5),
			"fire" => (bool) ($section["fire"] ?? false),
			"blocks" => (bool) ($section["break-blocks"] ?? true),
		];
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{title: string, color: BossBarColor, overlay: BossBarOverlay, range: float}|null
	 */
	private static function readBossBar(array $data, string $name, \Closure $warn) : ?array{
		$section = self::section($data, "boss-bar", $warn);
		if($section === null){
			return null;
		}
		$colors = [];
		foreach(BossBarColor::cases() as $case){
			$colors[strtolower($case->name)] = $case;
		}
		$overlays = ["1" => BossBarOverlay::PROGRESS];
		foreach([6, 10, 12, 20] as $parts){
			foreach(BossBarOverlay::cases() as $case){
				if($case->name === "NOTCHED_$parts"){
					$overlays["$parts"] = $case;
				}
			}
		}
		return [
			"title" => (string) ($section["title"] ?? $name),
			"color" => $colors[self::choice($section["color"] ?? null, "boss-bar color", array_keys($colors), "purple", $warn)],
			"overlay" => $overlays[(int) self::choice($section["parts"] ?? null, "boss-bar parts", ["1", "6", "10", "12", "20"], "1", $warn)] ?? BossBarOverlay::PROGRESS,
			"range" => max(4.0, min(256.0, (float) ($section["range"] ?? 64))),
		];
	}

	/**
	 * @param array<mixed> $data
	 * @return array{base: string, spots: string, texture: ?string}|null
	 */
	private static function readSpawnEgg(array $data, string $id, string $directory) : ?array{
		$egg = $data["spawn-egg"] ?? true;
		if($egg === false){
			return null;
		}
		$texture = null;
		if(is_string($egg)){
			$texture = CustomBlockDefinition::texture($egg, $directory);
		}
		$egg = is_array($egg) ? $egg : [];
		$colors = SpawnEggTexture::defaultColors($id);
		foreach(["base" => 0, "spots" => 1] as $key => $index){
			$color = (string) ($egg[$key] ?? $colors[$index]);
			if(preg_match('/^#[0-9a-fA-F]{6}$/', $color) !== 1){
				throw new \InvalidArgumentException("spawn-egg $key must be a colour like \"#a0c040\"");
			}
			$colors[$index] = $color;
		}
		return ["base" => $colors[0], "spots" => $colors[1], "texture" => $texture];
	}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array{biomes: list<string>, dimension: string, group: array{int, int}, max: int, chance: float, time: string, place: string}|null
	 */
	private static function readSpawning(array $data, string $movement, string $behaviour, \Closure $warn) : ?array{
		$section = self::section($data, "spawn", $warn);
		if($section === null){
			return null;
		}
		$group = $section["group"] ?? 1;
		$group = is_array($group) ? array_values($group) : [$group, $group];
		$min = max(1, (int) ($group[0] ?? 1));
		return [
			"biomes" => array_map(fn(string $biome) => str_replace("minecraft:", "", strtolower($biome)), self::strings($section["biomes"] ?? [])),
			"dimension" => self::choice($section["dimension"] ?? null, "spawn dimension", ["overworld", "nether", "the_end"], "overworld", $warn),
			"group" => [$min, max($min, (int) ($group[1] ?? $min))],
			"max" => max(1, (int) ($section["max-nearby"] ?? 4)),
			"chance" => max(0.0, min(1.0, (float) ($section["chance"] ?? 0.1))),
			"time" => self::choice($section["time"] ?? null, "spawn time", ["any", "day", "night"], "any", $warn),
			"place" => match($movement){
				self::SWIM => "water",
				self::FLY => self::choice($section["place"] ?? null, "spawn place", ["air", "surface", "cave", "any"], "air", $warn),
				default => self::choice($section["place"] ?? null, "spawn place", ["surface", "cave", "any"], $behaviour === self::HOSTILE ? "any" : "surface", $warn),
			},
		];
	}

	/** The identifier of the first model in a .geo.json, or null. */
	public static function geometryIdentifier(string $json) : ?string{
		$data = json_decode($json, true);
		$id = is_array($data) ? ($data["minecraft:geometry"][0]["description"]["identifier"] ?? null) : null;
		return is_string($id) && str_starts_with($id, "geometry.") ? $id : null;
	}

	/**
	 * A setting that is itself a list of settings. "true" stands for all defaults.
	 *
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn
	 * @return array<mixed>|null
	 */
	private static function section(array $data, string $key, \Closure $warn) : ?array{
		$value = $data[$key] ?? null;
		if($value === null || $value === false){
			return null;
		}
		if($value === true){
			return [];
		}
		if(!is_array($value)){
			$warn("$key must be a list of settings");
			return null;
		}
		return $value;
	}

	/** @return list<string> */
	private static function strings(mixed $value) : array{
		return array_values(array_map(fn(mixed $entry) => (string) $entry, is_array($value) ? $value : [$value]));
	}

	private static function ticks(mixed $seconds) : int{
		return max(1, (int) ((float) $seconds * 20));
	}

	/**
	 * @param list<string>          $choices
	 * @param \Closure(string):void $warn
	 */
	private static function choice(mixed $value, string $key, array $choices, string $default, \Closure $warn) : string{
		if($value === null){
			return $default;
		}
		$text = is_bool($value) || is_array($value) ? "" : strtolower((string) $value);
		if(!in_array($text, $choices, true)){
			$warn("$key must be one of " . implode(", ", $choices));
			return $default;
		}
		return $text;
	}
}
