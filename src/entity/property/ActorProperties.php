<?php

/*
 * BetterPMMP - vanilla actor properties (looks and animation states of newer mobs).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\property;

use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\protocol\SyncActorPropertyPacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use function array_search;
use function array_values;
use function count;
use function is_array;
use function is_bool;
use function is_int;
use function max;
use function min;

/**
 * Newer vanilla mobs do not use metadata flags for their look and their animations but named "actor properties":
 * a rolled up armadillo, a frozen creaking, a bee with nectar, warm and cold cows ... The client only knows them
 * after the server has described them in a SyncActorPropertyPacket (one per mob type, at login); the values are
 * then sent by number: the place of the property in that list, and for enums the place of the value.
 *
 * Only properties the client uses are listed.
 */
final class ActorProperties{

	private const TYPE_INT = 0;
	private const TYPE_BOOL = 2;
	private const TYPE_ENUM = 3;

	private const CLIMATE = ["temperate", "warm", "cold"];

	/**
	 * mob => property => true (bool), [min, max] (int) or list of names (enum)
	 * @var array<string, array<string, true|array{int, int}|list<string>>>
	 */
	private const DEFINITIONS = [
		EntityIds::ARMADILLO => ["minecraft:armadillo_state" => ["unrolled", "rolled_up", "rolled_up_peeking", "rolled_up_relaxing", "rolled_up_unrolling"]],
		EntityIds::BEE => ["minecraft:has_nectar" => true],
		EntityIds::CAT => ["minecraft:sound_variant" => ["default", "royal"]],
		EntityIds::CHICKEN => ["minecraft:climate_variant" => self::CLIMATE, "minecraft:sound_variant" => ["default", "picky"]],
		EntityIds::COPPER_GOLEM => [
			"minecraft:chest_interaction" => ["none", "take", "take_fail", "put", "put_fail"],
			"minecraft:has_flower" => true,
			"minecraft:oxidation_level" => ["unoxidized", "exposed", "weathered", "oxidized"],
		],
		EntityIds::COW => ["minecraft:climate_variant" => self::CLIMATE, "minecraft:sound_variant" => ["default", "moody"]],
		EntityIds::CREAKING => [
			"minecraft:creaking_state" => ["neutral", "hostile_observed", "hostile_unobserved", "twitching", "crumbling"],
			"minecraft:creaking_swaying_ticks" => [0, 6],
		],
		EntityIds::EGG => ["minecraft:climate_variant" => self::CLIMATE],
		EntityIds::FROSTBITE => ["minecraft:is_ranged_mode" => true],
		EntityIds::HAPPY_GHAST => ["minecraft:can_move" => true],
		EntityIds::PIG => ["minecraft:climate_variant" => self::CLIMATE, "minecraft:sound_variant" => ["default", "big", "mini"]],
		EntityIds::SULFUR_CUBE => ["minecraft:sulfur_cube_archetype" => ["none", "bouncy", "regular", "slow_bouncy", "slow_flat", "fast_flat", "light", "fast_sliding", "slow_sliding", "sticky", "high_resistance", "explosive", "hot", "cold"]],
		EntityIds::WOLF => ["minecraft:sound_variant" => ["default", "big", "cute", "grumpy", "mad", "puglin", "sad"]],
		EntityIds::ZOMBIE_NAUTILUS => ["minecraft:variant" => ["default", "coral"]],
	];

	/** @var SyncActorPropertyPacket[]|null */
	private static ?array $packets = null;

	private function __construct(){
		//NOOP
	}

	private static function isRange(mixed $definition) : bool{
		return is_array($definition) && count($definition) === 2 && is_int($definition[0]);
	}

	/**
	 * The number of a property and the number of its value, or null when this mob has no such property or value.
	 * @return array{int, int}|null
	 */
	public static function encode(string $entityId, string $name, int|bool|string $value) : ?array{
		$index = 0;
		foreach(self::DEFINITIONS[$entityId] ?? [] as $property => $definition){
			if($property !== $name){
				++$index;
				continue;
			}
			if($definition === true){
				return is_bool($value) ? [$index, $value ? 1 : 0] : null;
			}
			if(self::isRange($definition)){
				return is_int($value) ? [$index, max($definition[0], min($definition[1], $value))] : null;
			}
			$place = array_search($value, $definition, true);
			return is_int($place) ? [$index, $place] : null;
		}
		return null;
	}

	/**
	 * Every property of this mob with its default value. Clients (and the Java bridge) get the complete list.
	 * @return array<int, int>
	 */
	public static function defaults(string $entityId) : array{
		$defaults = [];
		foreach(self::DEFINITIONS[$entityId] ?? [] as $property => $definition){
			$defaults[] = $property === "minecraft:can_move" ? 1 : (self::isRange($definition) ? $definition[0] : 0);
		}
		return $defaults;
	}

	/** @return list<string> values of an enum property */
	public static function values(string $entityId, string $name) : array{
		$definition = self::DEFINITIONS[$entityId][$name] ?? [];
		return is_array($definition) && !self::isRange($definition) ? array_values($definition) : [];
	}

	/** @return SyncActorPropertyPacket[] the descriptions a client needs before the first mob appears */
	public static function packets() : array{
		if(self::$packets !== null){
			return self::$packets;
		}
		$packets = [];
		foreach(self::DEFINITIONS as $entityId => $properties){
			$list = [];
			foreach($properties as $name => $definition){
				$tag = CompoundTag::create()->setString("name", $name);
				if($definition === true){
					$tag->setInt("type", self::TYPE_BOOL);
				}elseif(self::isRange($definition)){
					$tag->setInt("type", self::TYPE_INT)->setInt("min", $definition[0])->setInt("max", $definition[1]);
				}else{
					$values = [];
					foreach($definition as $value){
						$values[] = new StringTag($value);
					}
					$tag->setInt("type", self::TYPE_ENUM)->setTag("enum", new ListTag($values, NBT::TAG_String));
				}
				$list[] = $tag;
			}
			$packets[] = SyncActorPropertyPacket::create(new CacheableNbt(CompoundTag::create()
				->setString("type", $entityId)
				->setTag("properties", new ListTag($list, NBT::TAG_Compound))
			));
		}
		return self::$packets = $packets;
	}
}
