<?php

/*
 * BetterPMMP - structure processors: random changes to the blocks of a template.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match;
use function str_contains;
use function str_ends_with;

/**
 * Moss, cracks, crops, abandoned (zombie) villages ... Every decision depends only on the position, so the parts
 * of a building that are drawn with different chunks fit together.
 */
final class JigsawProcessors{
	/** Blocks that structures never replace (#features_cannot_replace). */
	public const PROTECTED = ["bedrock", "spawner", "chest", "end_portal_frame", "reinforced_deepslate", "trial_spawner", "vault"];

	/** Number between 0 and 1 that is always the same for a position and salt. */
	public static function chance(int $x, int $y, int $z, int $salt) : float{
		$h = ($x * 73428767) ^ ($y * 912931) ^ ($z * 1299709) ^ ($salt * 40503);
		$h = (($h ^ ($h >> 32) ^ (($h >> 15) & 0x1ffffffffffff)) & 0xffffffff) * 0x2c1b3c6d & 0xffffffff; //masked first, so nothing overflows into a float
		$h = (($h ^ ($h >> 12)) * 0x297a2d39) & 0xffffffff;
		return ($h ^ ($h >> 15)) / 4294967296;
	}

	/** @return list<array<string, mixed>> */
	public static function resolve(mixed $processors) : array{
		if(is_string($processors)){
			$processors = VanillaTemplates::processors($processors);
		}
		if(!is_array($processors)){
			return [];
		}
		return $processors["processors"] ?? $processors;
	}

	/** @return array{string, array<string, string>} name and properties of "minecraft:oak_planks[axis=y]" or {"id": ..., "properties": ...} */
	public static function state(mixed $state) : array{
		if(is_array($state)){
			return [VanillaTemplates::name((string) ($state["id"] ?? $state["Name"] ?? "air")), $state["properties"] ?? $state["Properties"] ?? []];
		}
		$state = VanillaTemplates::name((string) $state);
		if(preg_match('/^([a-z0-9_]+)\[(.*)\]$/', $state, $m) !== 1){
			return [$state, []];
		}
		$properties = [];
		foreach(explode(",", $m[2]) as $pair){
			if(str_contains($pair, "=")){
				[$key, $value] = explode("=", $pair, 2);
				$properties[$key] = $value;
			}
		}
		return [$m[1], $properties];
	}

	/**
	 * @param array<string, string> $properties
	 * @param array<string, mixed> $predicate
	 */
	private static function matches(array $predicate, string $name, array $properties, float $chance) : bool{
		switch(VanillaTemplates::name($predicate["predicate_type"] ?? "always_true")){
			case "always_true":
				return true;
			case "block_match":
				return VanillaTemplates::name($predicate["block"]) === $name;
			case "random_block_match":
				return VanillaTemplates::name($predicate["block"]) === $name && $chance < (float) $predicate["probability"];
			case "blockstate_match":
				[$wanted, $wantedProperties] = self::state($predicate["block_state"] ?? []);
				if($wanted !== $name){
					return false;
				}
				foreach($wantedProperties as $key => $value){
					if(($properties[$key] ?? null) !== (string) $value){
						return false;
					}
				}
				return true;
			case "random_blockstate_match":
				[$wanted] = self::state($predicate["block_state"] ?? []);
				return $wanted === $name && $chance < (float) $predicate["probability"];
			case "tag_match":
				return self::tagged(VanillaTemplates::name($predicate["tag"]), $name);
			default:
				return false;
		}
	}

	private static function tagged(string $tag, string $name) : bool{
		return match($tag){
			"doors" => str_ends_with($name, "_door"),
			"trail_ruins_replaceable" => $name === "gravel",
			"ancient_city_replaceable" => str_contains($name, "deepslate") || in_array($name, ["gray_wool"], true),
			"features_cannot_replace" => in_array($name, self::PROTECTED, true),
			default => false,
		};
	}

	/**
	 * Runs the processors for one block. Returns null if nothing is to be placed.
	 * @param list<array<string, mixed>> $processors
	 * @param array<string, string> $properties
	 * @param \Closure(string) : bool $locationIs whether the world has the given block at the position
	 * @return array{string, array<string, string>}|null
	 */
	public static function apply(array $processors, string $name, array $properties, int $x, int $y, int $z, \Closure $locationIs) : ?array{
		for($i = 0, $n = count($processors); $i < $n; ++$i){
			$processor = $processors[$i];
			switch(VanillaTemplates::name($processor["processor_type"])){
				case "rule":
					foreach($processor["rules"] as $index => $rule){
						if(!self::matches($rule["input_predicate"], $name, $properties, self::chance($x, $y, $z, $i * 64 + $index * 2 + 1))){
							continue;
						}
						$location = $rule["location_predicate"];
						if(VanillaTemplates::name($location["predicate_type"]) !== "always_true" && !(isset($location["block"]) && $locationIs(VanillaTemplates::name($location["block"])))){
							continue;
						}
						[$name, $properties] = self::state($rule["output_state"]);
						break;
					}
					break;
				case "block_rot":
					$integrity = (float) $processor["integrity"];
					$tag = $processor["rottable_blocks"] ?? null;
					if(is_string($tag) && !self::tagged(VanillaTemplates::name(ltrim($tag, "#")), $name)){
						break;
					}
					if(self::chance($x, $y, $z, $i * 64 + 40) > $integrity){
						return null;
					}
					break;
				case "protected_blocks":
					foreach(self::PROTECTED as $block){
						if($locationIs($block)){
							return null;
						}
					}
					break;
				default:
					break; //"capped" (archaeology) is handled for the whole piece
			}
		}
		return [$name, $properties];
	}
}
