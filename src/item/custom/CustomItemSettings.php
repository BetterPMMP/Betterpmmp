<?php

/*
 * BetterPMMP - the checked settings of one custom item.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\block\custom\CustomBlockDefinition;
use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function is_array;
use function max;
use function min;
use function str_replace;
use function strpos;
use function strtolower;
use function substr;

final class CustomItemSettings{
	private const KNOWN = [
		"name", "texture", "max-stack", "hand-equipped", "glint", "off-hand", "food", "tool", "armor", "lore", "fuel", "cooldown",
		"cooldown-group", "fireproof", "repair-with", "category", "recipe", "recipes"
	];

	/**
	 * @param array<mixed>|null $food
	 * @param array<mixed>|null $tool
	 * @param array<mixed>|null $armor
	 * @param string[]          $lore
	 * @phpstan-param list<string> $lore
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly string $texture,
		public readonly ?string $wornTexture,
		public readonly int $maxStack,
		public readonly bool $handEquipped,
		public readonly bool $glint,
		public readonly bool $offHand,
		public readonly ?array $food,
		public readonly ?array $tool,
		public readonly ?array $armor,
		public readonly array $lore,
		public readonly int $fuelTicks,
		public readonly int $cooldownTicks,
		public readonly string $cooldownCategory,
		public readonly bool $fireProof,
		public readonly ?string $repairMaterial,
		public readonly string $category
	){}

	/**
	 * @param array<mixed>          $data
	 * @param \Closure(string):void $warn called for settings that are ignored
	 *
	 * @throws \InvalidArgumentException if the item cannot be used at all
	 */
	public static function fromSettings(string $id, array $data, string $textureDir, \Closure $warn) : self{
		foreach(array_keys($data) as $key){
			if(!in_array($key, self::KNOWN, true)){
				$warn("unknown setting \"$key\"");
			}
		}
		foreach(["food", "tool", "armor"] as $kind){
			if(isset($data[$kind]) && !is_array($data[$kind])){
				throw new \InvalidArgumentException("$kind must be a list of settings");
			}
		}
		$food = $data["food"] ?? null;
		$tool = $data["tool"] ?? null;
		$armor = $data["armor"] ?? null;
		if($tool !== null){
			$tool["type"] = strtolower((string) ($tool["type"] ?? ""));
			if(!isset(CustomItems::TOOL_TYPES[$tool["type"]])){
				throw new \InvalidArgumentException("tool type must be pickaxe, axe, shovel, hoe or sword");
			}
			if(isset($tool["tier"]) && CustomBlockDefinition::tier((string) $tool["tier"]) === null){
				$warn("unknown tool tier \"" . $tool["tier"] . "\", using iron");
				$tool["tier"] = "iron";
			}
		}
		$worn = null;
		if($armor !== null){
			$armor["slot"] = strtolower((string) ($armor["slot"] ?? ""));
			if(!isset(CustomItems::ARMOR_SLOTS[$armor["slot"]])){
				throw new \InvalidArgumentException("armor slot must be helmet, chestplate, leggings or boots");
			}
			if(isset($armor["texture"])){
				$worn = CustomBlockDefinition::texture((string) $armor["texture"], $textureDir);
			}
		}
		$category = strtolower((string) ($data["category"] ?? ($tool !== null || $armor !== null ? "equipment" : "items")));
		if(!in_array($category, ["construction", "nature", "equipment", "items", "none"], true)){
			$warn("category must be construction, nature, equipment, items or none");
			$category = "items";
		}
		$lore = $data["lore"] ?? [];
		return new self(
			id: $id,
			name: (string) ($data["name"] ?? $id),
			texture: CustomBlockDefinition::texture((string) ($data["texture"] ?? substr($id, (int) strpos($id, ":") + 1) . ".png"), $textureDir),
			wornTexture: $worn,
			maxStack: max(1, min(64, (int) ($data["max-stack"] ?? 64))),
			handEquipped: (bool) ($data["hand-equipped"] ?? false),
			glint: (bool) ($data["glint"] ?? false),
			offHand: (bool) ($data["off-hand"] ?? true),
			food: $food,
			tool: $tool,
			armor: $armor,
			lore: array_values(array_map(fn(mixed $line) => (string) $line, is_array($lore) ? $lore : [$lore])),
			fuelTicks: max(0, (int) ((float) ($data["fuel"] ?? 0) * 20)),
			cooldownTicks: max(0, (int) ((float) ($data["cooldown"] ?? 0) * 20)),
			cooldownCategory: (string) ($data["cooldown-group"] ?? str_replace(":", "_", $id)),
			fireProof: (bool) ($data["fireproof"] ?? $armor["fireproof"] ?? false),
			repairMaterial: isset($data["repair-with"]) ? (string) $data["repair-with"] : null,
			category: $category
		);
	}
}
