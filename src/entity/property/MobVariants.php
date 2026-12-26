<?php

/*
 * BetterPMMP - colours and patterns of vanilla mobs.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\property;

use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\entity\Mob;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\utils\Binary;
use pocketmine\world\weather\Weather;
use function count;
use function max;
use function min;
use function mt_rand;
use function str_contains;

/**
 * Which colour a naturally spawned animal has, like vanilla: at random (horses, cats, parrots, tropical fish),
 * by biome (wolves, foxes, rabbits, farm animals) and inherited from one of the parents when bred.
 *
 * The look is [variant, mark variant, colour, second colour]; -1 = the mob does not use that value.
 */
final class MobVariants{

	/** NBT tag that holds the look of a mob, also on fish buckets */
	public const TAG_LOOK = "BetterPMMPLook";
	private const TAG_CLIMATE = "BetterPMMPClimate";
	private const TAG_SOUND = "BetterPMMPSoundVariant";

	private const DYES = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14];

	/** the 22 named tropical fish of vanilla: variant, pattern, base colour, pattern colour */
	private const NAMED_FISH = [
		[1, 1, 1, 7], [1, 0, 7, 7], [0, 1, 7, 11], [0, 4, 0, 7], [0, 1, 11, 7], [0, 0, 1, 0], [0, 5, 6, 3], [1, 3, 10, 4],
		[1, 5, 0, 14], [0, 5, 0, 4], [1, 2, 0, 7], [1, 5, 0, 1], [0, 3, 9, 6], [0, 4, 5, 3], [1, 4, 14, 0], [0, 2, 7, 14],
		[1, 3, 14, 0], [1, 0, 0, 4], [0, 1, 14, 0], [0, 1, 7, 0], [0, 3, 9, 4], [1, 1, 4, 4],
	];

	private function __construct(){
		//NOOP
	}

	/** @param list<int> $weights */
	private static function weighted(array $weights) : int{
		$total = 0;
		foreach($weights as $weight){
			$total += $weight;
		}
		$roll = mt_rand(1, $total);
		foreach($weights as $index => $weight){
			if(($roll -= $weight) <= 0){
				return $index;
			}
		}
		return 0;
	}

	private static function biomeName(Mob $mob) : string{
		$pos = $mob->getPosition();
		return LegacyBiomeIdToStringIdMap::getInstance()->legacyToString($mob->getWorld()->getBiomeId($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())) ?? "";
	}

	private static function temperature(Mob $mob) : float{
		$pos = $mob->getPosition();
		return Weather::biomeClimate($mob->getWorld()->getBiomeId($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()))[0];
	}

	private static function wolf(string $biome) : int{
		return match(true){
			str_contains($biome, "grove") => 5, // snowy
			str_contains($biome, "cold_taiga") => 1, // ashen
			str_contains($biome, "redwood_taiga") => 3, // chestnut
			str_contains($biome, "mega_taiga") => 2, // black
			str_contains($biome, "jungle") => 4, // rusty
			str_contains($biome, "savanna") => 6, // spotted
			str_contains($biome, "mesa") => 7, // striped
			str_contains($biome, "forest") => 8, // woods
			default => 0, // pale
		};
	}

	/**
	 * A random look as a naturally spawned mob would get it at its place, null if this kind has none.
	 *
	 * @return array{int, int, int, int}|null
	 */
	public static function randomLook(Mob $mob) : ?array{
		switch($mob::getNetworkTypeId()){
			case EntityIds::AXOLOTL: return [mt_rand(0, 3), -1, -1, -1];
			case EntityIds::CAT: return [mt_rand(0, 10), -1, -1, -1];
			case EntityIds::FOX: return [self::temperature($mob) < 0.2 ? 1 : 0, -1, -1, -1];
			case EntityIds::GOAT: return [mt_rand(1, 50) === 1 ? 1 : 0, -1, -1, -1];
			case EntityIds::HORSE: return [mt_rand(0, 6), mt_rand(0, 4), -1, -1];
			case EntityIds::HUSK: return [2, -1, -1, -1];
			case EntityIds::LLAMA: return [mt_rand(0, 3), 0, -1, -1];
			case EntityIds::TRADER_LLAMA: return [mt_rand(0, 3), 1, -1, -1];
			case EntityIds::PARROT: return [mt_rand(0, 4), -1, -1, -1];
			case EntityIds::RABBIT:
				if(str_contains(self::biomeName($mob), "desert")){
					return [4, -1, -1, -1];
				}
				if(self::temperature($mob) < 0.2){
					return [mt_rand(1, 100) <= 80 ? 1 : 3, -1, -1, -1];
				}
				return [[0, 2, 5][self::weighted([50, 40, 10])], -1, -1, -1];
			case EntityIds::SHEEP: return [-1, -1, [0, 15, 7, 8, 12, 6][self::weighted([81836, 5000, 5000, 5000, 3000, 164])], -1];
			case EntityIds::SHULKER: return [16, -1, -1, -1]; // undyed, the purple one of end cities
			case EntityIds::TROPICALFISH:
				if(mt_rand(1, 100) <= 90){
					return self::NAMED_FISH[mt_rand(0, count(self::NAMED_FISH) - 1)];
				}
				return [mt_rand(0, 1), mt_rand(0, 5), self::DYES[mt_rand(0, 14)], self::DYES[mt_rand(0, 14)]];
			case EntityIds::WOLF: return [self::wolf(self::biomeName($mob)), -1, -1, -1];
			case EntityIds::ZOMBIE_VILLAGER: return [mt_rand(0, 14), -1, -1, -1];
			default: return null;
		}
	}

	/** @return array{int, int, int, int}|null */
	public static function load(Mob $mob, CompoundTag $nbt) : ?array{
		$id = $mob::getNetworkTypeId();
		if(ActorProperties::values($id, "minecraft:climate_variant") !== []){
			$climate = $nbt->getString(self::TAG_CLIMATE, "");
			if($climate === ""){
				$temperature = self::temperature($mob);
				$climate = $temperature <= 0.3 ? "cold" : ($temperature >= 0.95 ? "warm" : "temperate");
			}
			$mob->setSyncedActorProperty("minecraft:climate_variant", $climate);
		}
		$sounds = ActorProperties::values($id, "minecraft:sound_variant");
		if($sounds !== []){
			$sound = $nbt->getString(self::TAG_SOUND, "");
			$mob->setSyncedActorProperty("minecraft:sound_variant", $sound !== "" ? $sound : $sounds[mt_rand(0, count($sounds) - 1)]);
		}
		$saved = self::readLook($nbt);
		if($id === EntityIds::SHEEP && $nbt->getTag(self::TAG_LOOK) === null && $nbt->getTag("Sheared") !== null){
			return [-1, -1, 0, -1]; // sheep of older builds stay white
		}
		return $saved ?? self::randomLook($mob);
	}

	/**
	 * Saves a look, for example in the NBT of an item or an entity.
	 *
	 * @param array{int, int, int, int} $look
	 */
	public static function writeLook(CompoundTag $nbt, array $look) : void{
		self::checkLook($look);
		$nbt->setIntArray(self::TAG_LOOK, $look);
	}

	/**
	 * @param int[] $look
	 *
	 * @throws \InvalidArgumentException if the client could not be sent this look
	 */
	public static function checkLook(array $look) : void{
		if(count($look) !== 4 || !isset($look[0], $look[1], $look[2], $look[3])){
			throw new \InvalidArgumentException("A look needs four numbers: variant, mark variant, colour, second colour");
		}
		if(min($look) < -1 || max($look[0], $look[1]) > 0x7fffffff || max($look[2], $look[3]) > 0x7f){
			throw new \InvalidArgumentException("Look values must be -1 (not used) or more, colours at most 127");
		}
	}

	/**
	 * Reads a look saved by {@link writeLook()}, null if there is none or it is damaged.
	 * NBT gives the numbers of int arrays back unsigned: a saved -1 returns as 4294967295.
	 *
	 * @return array{int, int, int, int}|null
	 */
	public static function readLook(CompoundTag $nbt) : ?array{
		$saved = $nbt->getIntArray(self::TAG_LOOK, []);
		if(count($saved) !== 4){
			return null;
		}
		$look = [Binary::signInt($saved[0]), Binary::signInt($saved[1]), Binary::signInt($saved[2]), Binary::signInt($saved[3])];
		try{
			self::checkLook($look);
		}catch(\InvalidArgumentException){
			return null; // damaged data
		}
		return $look;
	}

	/** @param array{int, int, int, int}|null $look */
	public static function save(Mob $mob, CompoundTag $nbt, ?array $look) : void{
		if($look !== null){
			self::writeLook($nbt, $look);
		}
		foreach(["minecraft:climate_variant" => self::TAG_CLIMATE, "minecraft:sound_variant" => self::TAG_SOUND] as $property => $tag){
			$value = $mob->getSyncedActorPropertyValue($property);
			if($value !== null){
				$nbt->setString($tag, $value);
			}
		}
	}

	/** A child looks like one of its parents. */
	public static function inherit(Mob $child, Mob $mother, Mob $father) : void{
		$parent = mt_rand(0, 1) === 0 ? $mother : $father;
		$look = $parent->getLook();
		if($look !== null){
			if($child::getNetworkTypeId() === EntityIds::AXOLOTL && mt_rand(1, 1200) === 1){
				$look[0] = 4; // the rare blue axolotl
			}
			$child->setLook($look);
		}
		foreach(["minecraft:climate_variant", "minecraft:sound_variant"] as $property){
			$value = $parent->getSyncedActorPropertyValue($property);
			if($value !== null){
				$child->setSyncedActorProperty($property, $value);
			}
		}
	}
}
