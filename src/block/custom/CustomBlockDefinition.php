<?php

/*
 * BetterPMMP - the settings of one custom block, checked and with all defaults filled in.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\custom;

use pocketmine\block\BlockBreakInfo;
use pocketmine\block\BlockToolType;
use pocketmine\item\ToolTier;
use Symfony\Component\Filesystem\Path;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function count;
use function file_get_contents;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_numeric;
use function is_string;
use function json_decode;
use function max;
use function min;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function unpack;

/**
 * Made of plain values only: worker threads get a JSON copy, because chunks are sent, lit and generated there.
 *
 * A look is {textures: material instance => file, geometry: client geometry id, model: ?file, render: render method}.
 *
 * @phpstan-type Look array{textures: array<string, string>, geometry: string, model: ?string, render: string, light: int}
 * @phpstan-type Box array{float, float, float, float, float, float}
 */
final class CustomBlockDefinition{
	public const ROTATION_NONE = "none";
	/** four directions, the front looks at the player like a furnace */
	public const ROTATION_HORIZONTAL = "horizontal";
	/** six directions, the front looks at the player like a piston */
	public const ROTATION_ALL = "all";
	/** three axes like a log */
	public const ROTATION_AXIS = "axis";

	public const MAX_VARIANTS = 16;

	private const TOOLS = [
		"none" => BlockToolType::NONE,
		"pickaxe" => BlockToolType::PICKAXE,
		"axe" => BlockToolType::AXE,
		"shovel" => BlockToolType::SHOVEL,
		"hoe" => BlockToolType::HOE,
		"shears" => BlockToolType::SHEARS,
		"sword" => BlockToolType::SWORD,
	];
	private const RENDER_METHODS = [
		"opaque" => "opaque",
		"cutout" => "alpha_test",
		"cutout_single_sided" => "alpha_test_single_sided",
		"translucent" => "blend",
		"double_sided" => "double_sided",
	];
	private const CATEGORIES = ["construction", "nature", "equipment", "items", "none"];

	/**
	 * @param list<array<string, mixed>> $looks one per variant
	 * @param list<array<mixed>>         $collision boxes in pixels (0 to 16) while the block looks north
	 * @param array<mixed>|null          $selection the outline, null = none
	 * @param array<string, mixed>|null  $drops null = the block itself
	 * @param array{int, int}            $experience
	 *
	 * @phpstan-param list<Look> $looks
	 * @phpstan-param list<Box> $collision
	 * @phpstan-param Box|null $selection
	 * @phpstan-param array<string, array{int, int, float}>|null $drops
	 */
	public function __construct(
		public readonly string $id,
		public readonly int $typeId,
		public readonly int $numericId,
		public readonly string $name,
		public readonly array $looks,
		public readonly string $rotation,
		public readonly array $collision,
		public readonly ?array $selection,
		public readonly bool $interact,
		public readonly float $hardness,
		public readonly string $tool,
		public readonly int $toolLevel,
		public readonly float $blast,
		public readonly int $lightFilter,
		public readonly float $friction,
		public readonly int $flameEncouragement,
		public readonly int $flammability,
		public readonly int $fuelTicks,
		public readonly bool $replaceable,
		public readonly string $sound,
		public readonly int $animation,
		public readonly string $category,
		public readonly ?array $drops,
		public readonly bool $silkTouch,
		public readonly array $experience
	){}

	/** @return array<string, mixed> */
	public function toArray() : array{
		return get_object_vars($this);
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data) : self{
		return new self(...$data);
	}

	public function getToolType() : int{
		return self::TOOLS[$this->tool];
	}

	public function createBreakInfo() : BlockBreakInfo{
		return $this->hardness < 0 ?
			BlockBreakInfo::indestructible() :
			new BlockBreakInfo($this->hardness, $this->getToolType(), $this->toolLevel, $this->blast);
	}

	/** One full cube that hides what is behind it. */
	public function isOpaqueCube() : bool{
		return $this->collision === [[0.0, 0.0, 0.0, 16.0, 16.0, 16.0]] && $this->looks[0]["render"] === "opaque" && $this->looks[0]["model"] === null;
	}

	public function getVariantCount() : int{
		return count($this->looks);
	}

	/**
	 * Reads the settings of custom_blocks.yml or of a plugin.
	 *
	 * @param array<mixed>           $data
	 * @param \Closure(string):void  $warn called for settings that are ignored
	 *
	 * @throws \InvalidArgumentException if the block cannot be used at all
	 */
	public static function fromSettings(string $id, int $typeId, int $numericId, array $data, string $textureDir, \Closure $warn) : self{
		$known = [
			"name", "texture", "texture-top", "texture-bottom", "texture-side", "texture-north", "texture-south", "texture-west", "texture-east",
			"textures", "model", "shape", "render", "collision", "selection", "rotation", "variants", "interact", "hardness", "tool", "tool-tier",
			"blast-resistance", "light", "light-filter", "friction", "flammable", "fuel", "replaceable", "sound", "animation", "category", "drops",
			"silk-touch", "experience", "recipe", "recipes"
		];
		foreach(array_keys($data) as $key){
			if(!in_array($key, $known, true)){
				$warn("unknown setting \"$key\"");
			}
		}

		$first = self::look($id, $data, null, $textureDir, $warn);
		$looks = [$first];
		$variants = $data["variants"] ?? [];
		if(!is_array($variants)){
			throw new \InvalidArgumentException("variants must be a list");
		}
		foreach($variants as $variant){
			if(!is_array($variant)){
				throw new \InvalidArgumentException("every variant must be a list of settings");
			}
			$looks[] = self::look($id, $variant, $first, $textureDir, $warn);
		}
		if(count($looks) > self::MAX_VARIANTS){
			throw new \InvalidArgumentException("a block can have at most " . (self::MAX_VARIANTS - 1) . " extra variants");
		}

		$rotation = self::choice($data, "rotation", [self::ROTATION_NONE, self::ROTATION_HORIZONTAL, self::ROTATION_ALL, self::ROTATION_AXIS], self::ROTATION_NONE, $warn);
		$cross = $first["geometry"] === "minecraft:geometry.cross";
		$collision = self::boxes($data["collision"] ?? !$cross);
		$selection = self::boxes($data["selection"] ?? ($collision === [] ? true : $data["collision"] ?? true));

		$tool = self::choice($data, "tool", array_keys(self::TOOLS), "none", $warn);
		$toolLevel = 0;
		if(isset($data["tool-tier"])){
			$toolLevel = self::tier((string) $data["tool-tier"])?->getHarvestLevel() ?? throw new \InvalidArgumentException("unknown tool-tier \"" . $data["tool-tier"] . "\"");
			if($tool === "none"){
				$warn("tool-tier needs a tool");
				$toolLevel = 0;
			}
		}
		$hardness = (float) ($data["hardness"] ?? 1.5);
		if($hardness < 0){
			$hardness = -1.0;
		}
		$opaque = $collision === [[0.0, 0.0, 0.0, 16.0, 16.0, 16.0]] && $first["render"] === "opaque" && $first["model"] === null;
		$flammable = $data["flammable"] ?? false;
		$drops = null;
		if(array_key_exists("drops", $data)){
			$drops = self::drops($data["drops"]);
		}
		$experience = $data["experience"] ?? 0;
		$experience = is_array($experience) ? [(int) ($experience[0] ?? 0), (int) ($experience[1] ?? $experience[0] ?? 0)] : [(int) $experience, (int) $experience];

		return new self(
			id: $id,
			typeId: $typeId,
			numericId: $numericId,
			name: (string) ($data["name"] ?? $id),
			looks: $looks,
			rotation: $rotation,
			collision: $collision,
			selection: self::hull($selection),
			interact: ($data["interact"] ?? "") === "next-variant" && count($looks) > 1,
			hardness: $hardness,
			tool: $tool,
			toolLevel: $toolLevel,
			blast: max(0.0, (float) ($data["blast-resistance"] ?? max(0.0, $hardness) * 5)),
			lightFilter: max(0, min(15, (int) ($data["light-filter"] ?? ($opaque ? 15 : 0)))),
			friction: max(0.0, min(1.0, (float) ($data["friction"] ?? 0.6))),
			flameEncouragement: is_array($flammable) ? max(0, (int) ($flammable["spread"] ?? 5)) : ($flammable === true ? 5 : 0),
			flammability: is_array($flammable) ? max(0, (int) ($flammable["burn"] ?? 20)) : ($flammable === true ? 20 : 0),
			fuelTicks: max(0, (int) ((float) ($data["fuel"] ?? 0) * 20)),
			replaceable: (bool) ($data["replaceable"] ?? false),
			sound: strtolower((string) ($data["sound"] ?? "stone")),
			animation: max(0, (int) ($data["animation"] ?? 0)),
			category: self::choice($data, "category", self::CATEGORIES, "construction", $warn),
			drops: $drops,
			silkTouch: (bool) ($data["silk-touch"] ?? $drops !== null),
			experience: [max(0, min($experience)), max(0, max($experience))]
		);
	}

	/**
	 * @param array<mixed>            $data
	 * @param array<string, mixed>|null $base look of the first variant, whose settings are the defaults
	 * @param \Closure(string):void   $warn
	 *
	 * @phpstan-param Look|null $base
	 * @phpstan-return Look
	 */
	private static function look(string $id, array $data, ?array $base, string $textureDir, \Closure $warn) : array{
		$textures = [];
		if(isset($data["texture"]) || $base === null){
			$hasOther = isset($data["textures"]) || isset($data["texture-side"]);
			$default = $data["texture"] ?? ($hasOther ? null : substr($id, (int) strpos($id, ":") + 1) . ".png");
			if($default !== null){
				$textures["*"] = $default;
			}
		}
		foreach(["top" => "up", "bottom" => "down", "north" => "north", "south" => "south", "west" => "west", "east" => "east"] as $setting => $face){
			if(isset($data["texture-" . $setting])){
				$textures[$face] = $data["texture-" . $setting];
			}
		}
		if(isset($data["texture-side"])){
			//the material instance "*" is every face without an own one
			if(isset($textures["*"])){
				$textures["up"] ??= $textures["*"];
				$textures["down"] ??= $textures["*"];
			}
			$textures["*"] = $data["texture-side"];
		}
		foreach(is_array($data["textures"] ?? null) ? $data["textures"] : [] as $instance => $file){
			$textures[(string) $instance] = $file;
		}
		foreach($textures as $instance => $file){
			$textures[$instance] = self::texture((string) $file, $textureDir);
		}
		if($base !== null){
			//a new general texture replaces all of the first variant, single faces only themselves
			$textures += isset($textures["*"]) ? [] : $base["textures"];
		}elseif(!isset($textures["*"])){
			$textures["*"] = $textures[array_keys($textures)[0]];
		}

		$model = null;
		$geometry = "minecraft:geometry.full_block";
		if(isset($data["model"])){
			$model = self::resolve((string) $data["model"], $textureDir);
			$json = is_file($model) ? json_decode((string) file_get_contents($model), true) : null;
			if(!is_array($json) || !isset($json["minecraft:geometry"][0]["description"])){
				throw new \InvalidArgumentException("model $model is missing or not a Blockbench model for Bedrock (.geo.json)");
			}
			$geometry = "";
		}elseif(isset($data["shape"]) || $base === null){
			$geometry = "minecraft:geometry." . self::choice($data, "shape", ["full_block", "cross"], "full_block", $warn);
		}else{
			$model = $base["model"];
			$geometry = $base["geometry"];
		}

		if(isset($data["render"]) || $base === null){
			$render = self::RENDER_METHODS[self::choice($data, "render", array_keys(self::RENDER_METHODS), $geometry === "minecraft:geometry.full_block" ? "opaque" : "cutout", $warn)];
		}else{
			$render = $base["render"];
		}
		return [
			"textures" => $textures,
			"geometry" => $geometry,
			"model" => $model,
			"render" => $render,
			"light" => max(0, min(15, (int) ($data["light"] ?? $base["light"] ?? 0)))
		];
	}

	/** Plugins can give full paths (e.g. PluginBase::getResourcePath()), everything else is in the texture folder. */
	public static function resolve(string $file, string $directory) : string{
		return str_starts_with($file, "phar://") || Path::isAbsolute($file) ? $file : Path::join($directory, $file);
	}

	/** @throws \InvalidArgumentException */
	public static function texture(string $file, string $directory) : string{
		$path = self::resolve($file, $directory);
		if(!is_file($path) || self::pngSize($path) === null){
			throw new \InvalidArgumentException("texture $path is missing or not a PNG file");
		}
		return $path;
	}

	/** @return array{int, int}|null width and height */
	public static function pngSize(string $path) : ?array{
		$head = (string) file_get_contents($path, length: 24);
		if(strlen($head) !== 24 || !str_starts_with($head, "\x89PNG\r\n\x1a\n")){
			return null;
		}
		$size = unpack("Nw/Nh", $head, 16);
		return is_array($size) ? [$size["w"], $size["h"]] : null;
	}

	public static function isValidId(string $id) : bool{
		return preg_match('/^[a-z0-9_]+:[a-z0-9_]+$/', $id) === 1 && !str_starts_with($id, "minecraft:");
	}

	public static function tier(string $name) : ?ToolTier{
		foreach(ToolTier::cases() as $tier){
			if($tier->name === strtoupper($name)){
				return $tier;
			}
		}
		return null;
	}

	/**
	 * @param array<mixed>          $data
	 * @param list<string>          $choices
	 * @param \Closure(string):void $warn
	 */
	private static function choice(array $data, string $key, array $choices, string $default, \Closure $warn) : string{
		if(!isset($data[$key])){
			return $default;
		}
		$value = is_bool($data[$key]) ? "none" : strtolower((string) $data[$key]); //YAML reads "no" and "off" as false
		if(!in_array($value, $choices, true)){
			$warn("$key \"$value\" is not one of " . implode(", ", $choices) . ", using $default");
			return $default;
		}
		return $value;
	}

	/**
	 * true = full block, false = none, [x1, y1, z1, x2, y2, z2] in pixels or a list of those.
	 * @return list<array<mixed>>
	 * @phpstan-return list<Box>
	 */
	private static function boxes(mixed $value) : array{
		if(is_bool($value)){
			return $value ? [[0.0, 0.0, 0.0, 16.0, 16.0, 16.0]] : [];
		}
		if(!is_array($value) || !array_is_list($value)){
			throw new \InvalidArgumentException("collision and selection must be true, false or boxes [x1, y1, z1, x2, y2, z2]");
		}
		if(!is_array($value[0] ?? null)){
			$value = $value === [] ? [] : [$value];
		}
		$boxes = [];
		foreach($value as $box){
			if(!is_array($box) || !array_is_list($box) || count($box) !== 6){
				throw new \InvalidArgumentException("a box needs six numbers [x1, y1, z1, x2, y2, z2]");
			}
			$n = [];
			foreach($box as $number){
				if(!is_numeric($number)){
					throw new \InvalidArgumentException("a box needs six numbers [x1, y1, z1, x2, y2, z2]");
				}
				$n[] = max(0.0, min(16.0, (float) $number));
			}
			$box = [min($n[0], $n[3]), min($n[1], $n[4]), min($n[2], $n[5]), max($n[0], $n[3]), max($n[1], $n[4]), max($n[2], $n[5])];
			if($box[0] === $box[3] || $box[1] === $box[4] || $box[2] === $box[5]){
				throw new \InvalidArgumentException("a box is empty (numbers are pixels from 0 to 16)");
			}
			$boxes[] = $box;
		}
		return $boxes;
	}

	/**
	 * @param list<array<mixed>> $boxes
	 * @phpstan-param list<Box> $boxes
	 * @phpstan-return Box|null
	 */
	private static function hull(array $boxes) : ?array{
		$hull = null;
		foreach($boxes as $box){
			$hull = $hull === null ? $box : [
				min($hull[0], $box[0]), min($hull[1], $box[1]), min($hull[2], $box[2]),
				max($hull[3], $box[3]), max($hull[4], $box[4]), max($hull[5], $box[5])
			];
		}
		return $hull;
	}

	/**
	 * item: amount, item: [min, max] or item: {amount: ..., chance: 0 to 1}
	 * @return array<string, array{int, int, float}>
	 */
	private static function drops(mixed $value) : array{
		if($value === false || $value === null || $value === []){
			return [];
		}
		if(is_string($value)){
			$value = [$value => 1];
		}
		if(!is_array($value) || array_is_list($value)){
			throw new \InvalidArgumentException("drops must be a list like \"diamond: 1\" or \"diamond: [1, 3]\"");
		}
		$drops = [];
		foreach($value as $item => $amount){
			$chance = 1.0;
			if(is_array($amount) && !array_is_list($amount)){
				$chance = max(0.0, min(1.0, (float) ($amount["chance"] ?? 1)));
				$amount = $amount["amount"] ?? 1;
			}
			$range = is_array($amount) ? [(int) ($amount[0] ?? 1), (int) ($amount[1] ?? $amount[0] ?? 1)] : [(int) $amount, (int) $amount];
			$drops[(string) $item] = [max(0, min($range)), max(0, max($range)), $chance];
		}
		return $drops;
	}
}
