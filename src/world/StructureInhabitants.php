<?php

/*
 * BetterPMMP - mobs that belong to a structure from the start (villagers, piglins, shulkers, elder guardians ...).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\block\BaseRail;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\GenericBedrockBlock;
use pocketmine\block\tile\Container;
use pocketmine\data\bedrock\item\SavedItemStackData;
use pocketmine\entity\AllayMob;
use pocketmine\entity\CamelMob;
use pocketmine\entity\CatMob;
use pocketmine\entity\Cow;
use pocketmine\entity\DrownedMob;
use pocketmine\entity\ElderGuardianMob;
use pocketmine\entity\EvokerMob;
use pocketmine\entity\HoglinMob;
use pocketmine\entity\HorseMob;
use pocketmine\entity\IronGolemMob;
use pocketmine\entity\Location;
use pocketmine\entity\object\ArmorStand;
use pocketmine\entity\object\ChestMinecartEntity;
use pocketmine\entity\object\Cushion;
use pocketmine\entity\Pig;
use pocketmine\entity\PiglinBruteMob;
use pocketmine\entity\PiglinMob;
use pocketmine\entity\property\MobVariants;
use pocketmine\entity\Sheep;
use pocketmine\entity\ShulkerMob;
use pocketmine\entity\Villager;
use pocketmine\entity\VindicatorMob;
use pocketmine\entity\WitchMob;
use pocketmine\entity\ZombieVillagerMob;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use pocketmine\world\generator\vanilla\structure\StructureStart;
use pocketmine\world\generator\vanilla\structure\WorldStructures;
use Symfony\Component\Filesystem\Path;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function method_exists;
use function mt_rand;
use function spl_object_id;
use function str_starts_with;

/**
 * Structures are generated in worker threads, which cannot create entities. A structure that should be
 * inhabited marks the spots ("mob:shulker:3" => [x, y, z]); once a player comes near and the chunk of a spot
 * is loaded, its mob is created like vanilla does it during generation. Trial spawners get their mob the same
 * way ("spawner:breeze:3"). Structures and spots that already got
 * their mobs are remembered in the world folder (betterpmmp_structure_mobs.json), so nothing doubles
 * after a restart.
 */
final class StructureInhabitants{
	private const FILE = "betterpmmp_structure_mobs.json";
	/** The black one among the looks of cats. */
	private const BLACK_CAT = 9;
	private const CLASSES = [
		"shulker" => ShulkerMob::class,
		"elder_guardian" => ElderGuardianMob::class,
		"witch" => WitchMob::class,
		"villager" => Villager::class,
		"zombie_villager" => ZombieVillagerMob::class,
		"iron_golem" => IronGolemMob::class,
		"cat" => CatMob::class,
		"black_cat" => CatMob::class,
		"horse" => HorseMob::class,
		"camel" => CamelMob::class,
		"cow" => Cow::class,
		"pig" => Pig::class,
		"sheep" => Sheep::class,
		"allay" => AllayMob::class,
		"piglin" => PiglinMob::class,
		"piglin_brute" => PiglinBruteMob::class,
		"hoglin" => HoglinMob::class,
		"drowned" => DrownedMob::class,
		"vindicator" => VindicatorMob::class,
		"evoker" => EvokerMob::class,
		"armor_stand" => ArmorStand::class,
		"cushion" => Cushion::class,
		"chest_minecart" => ChestMinecartEntity::class,
	];

	/** @var array<int, int> world id => calls of tick() */
	private static array $calls = [];
	/** @var array<int, array<string, true>> world object id => structures (type:x:z) and single spots (type:x:z#name) done */
	private static array $done = [];
	/** @var array<int, array<string, true>> world object id => structures whose buildings were seen in the world */
	private static array $built = [];

	public static function tick(World $world) : void{
		//called every 10 ticks per world: look every 4th call (2 seconds)
		if((self::$calls[$world->getId()] = (self::$calls[$world->getId()] ?? 0) + 1) % 4 !== 0 || $world->getPlayers() === []){
			return;
		}
		$manager = WorldStructures::get($world);
		if($manager === null){
			return;
		}
		$done = &self::done($world);
		$changed = false;
		foreach($world->getPlayers() as $player){
			$cx = $player->getPosition()->getFloorX() >> 4;
			$cz = $player->getPosition()->getFloorZ() >> 4;
			foreach($manager->startsAround($cx, $cz, 4) as $start){
				$key = $start->type . ":" . $start->chunkX . ":" . $start->chunkZ;
				if(isset($done[$key])){
					continue;
				}
				$changed = self::settle($world, $start, $key, $done) || $changed;
			}
		}
		if($changed){
			@file_put_contents(Path::join($world->getProvider()->getPath(), self::FILE), json_encode(array_keys($done)));
		}
	}

	/**
	 * Fills the spots of a structure whose chunks are loaded.
	 *
	 * @param array<string, true> $done
	 * @return bool whether something has to be remembered
	 */
	private static function settle(World $world, StructureStart $start, string $key, array &$done) : bool{
		$open = $ready = [];
		foreach($start->markers as $name => $position){
			$name = (string) $name;
			if((str_starts_with($name, "mob:") || str_starts_with($name, "spawner:")) && !isset($done[$key . "#" . $name])){
				$open[$name] = true;
				if($world->isChunkLoaded($position[0] >> 4, $position[2] >> 4) && $world->isChunkPopulated($position[0] >> 4, $position[2] >> 4)){
					$ready[$name] = $position;
				}
			}
		}
		if($open === []){
			$done[$key] = true;
			return false;
		}
		if($ready === []){
			return false;
		}
		$built = self::isBuilt($world, $start, $key);
		if($built === null){
			return false; //its first building is not loaded yet
		}
		if(!$built){
			$done[$key] = true; //this part of the world is older than the building plan
			return true;
		}
		foreach($ready as $name => [$x, $y, $z]){
			self::fill($world, $start, $name, $x, $y, $z);
			$done[$key . "#" . $name] = true;
			unset($open[$name]);
		}
		if($open === []){
			//everything is filled: one entry is enough
			foreach($start->markers as $name => $position){
				unset($done[$key . "#" . $name]);
			}
			$done[$key] = true;
		}
		return true;
	}

	/** Fills all spots of a structure that was just built by hand (/place). */
	public static function settleNow(World $world, StructureStart $start) : void{
		foreach($start->markers as $name => [$x, $y, $z]){
			if((str_starts_with((string) $name, "mob:") || str_starts_with((string) $name, "spawner:")) && $world->isChunkLoaded($x >> 4, $z >> 4)){
				self::fill($world, $start, (string) $name, $x, $y, $z);
			}
		}
	}

	private static function fill(World $world, StructureStart $start, string $name, int $x, int $y, int $z) : void{
		$parts = explode(":", $name);
		if($parts[0] === "spawner"){
			$block = $world->getBlockAt($x, $y, $z);
			if($block instanceof GenericBedrockBlock && $block->getBedrockName() === "minecraft:trial_spawner"){
				$world->getTrialManager()->setSpawnerMob(new Vector3($x, $y, $z), "minecraft:" . $parts[1]);
			}
		}elseif(isset(self::CLASSES[$parts[1]])){
			$spot = $start->templates ? self::floorNear($world, $x, $y, $z, $parts[1] === "drowned") : (self::fits($world, $parts[1], $x, $y, $z) ? $y : null);
			if($spot !== null){
				self::spawn($world, $parts[1], new Vector3($x + 0.5, $spot, $z + 0.5), ($parts[3] ?? "") === "baby");
			}
		}
	}

	private static function spawn(World $world, string $kind, Vector3 $position, bool $baby) : void{
		$class = self::CLASSES[$kind];
		$nbt = null;
		if($kind === "black_cat"){
			MobVariants::writeLook($nbt = CompoundTag::create(), [self::BLACK_CAT, -1, -1, -1]);
		}
		$entity = new $class(Location::fromObject($position, $world, mt_rand(0, 359), 0), $nbt);
		if($baby && method_exists($entity, "setBaby")){
			$entity->setBaby(true);
		}
		if($entity instanceof Cushion){
			$entity->setColor(Cushion::COLORS[mt_rand(0, count(Cushion::COLORS) - 1)]);
		}
		if($entity instanceof ChestMinecartEntity){
			$loot = LootTables::chestNbt("abandoned_mineshaft", new Random(mt_rand()))->getListTag(Container::TAG_ITEMS);
			foreach($loot ?? [] as $tag){
				if($tag instanceof CompoundTag){
					$entity->getInventory()->setItem($tag->getByte(SavedItemStackData::TAG_SLOT, 0), Item::nbtDeserialize($tag));
				}
			}
		}
		$entity->spawnToAll();
	}

	/** Whether the building stands in the world; null while the chunks that tell it are not loaded. */
	private static function isBuilt(World $world, StructureStart $start, string $key) : ?bool{
		$id = spl_object_id($world);
		if($start->evidence === null || isset(self::$built[$id][$key])){
			return true;
		}
		$matches = $total = 0;
		foreach(($start->evidence)() as [$x, $y, $z, $type]){
			if(!$world->isInWorld($x, $y, $z)){
				continue;
			}
			if(!$world->isChunkLoaded($x >> 4, $z >> 4) || !$world->isChunkPopulated($x >> 4, $z >> 4)){
				return null;
			}
			++$total;
			if($world->getBlockAt($x, $y, $z)->getTypeId() === $type){
				++$matches;
			}
		}
		if($total > 0 && $matches * 3 < $total){
			return false;
		}
		self::$built[$id][$key] = true;
		return true;
	}

	/** The nearest height at which a mob can stand: streets follow the ground, so the marked height is only about right. */
	private static function floorNear(World $world, int $x, int $y, int $z, bool $swims = false) : ?int{
		foreach([0, 1, -1, 2, -2, 3, -3, 4, -4] as $offset){
			$at = $y + $offset;
			if($world->isInWorld($x, $at - 1, $z) && $world->isInWorld($x, $at + 1, $z)
				&& $world->getBlockAt($x, $at - 1, $z)->isSolid() && !$world->getBlockAt($x, $at, $z)->isSolid() && ($swims || !$world->getBlockAt($x, $at, $z) instanceof \pocketmine\block\Liquid)){
				return $at;
			}
		}
		return null;
	}

	/**
	 * Only where the structure really is (a world generated with an older version may have a different building
	 * there): shulkers need air with a block next to them, guardians water, witches air above a floor.
	 */
	private static function fits(World $world, string $kind, int $x, int $y, int $z) : bool{
		if(!$world->isInWorld($x, $y, $z)){
			return false;
		}
		$here = $world->getBlockAt($x, $y, $z);
		$below = $world->getBlockAt($x, $y - 1, $z);
		return match($kind){
			"chest_minecart" => $here instanceof BaseRail,
			"elder_guardian" => $here instanceof \pocketmine\block\Water,
			"witch" => !$here->isSolid() && $below->isSolid(),
			default => $here->getTypeId() === BlockTypeIds::AIR && ($below->isSolid() || $world->getBlockAt($x, $y + 1, $z)->isSolid()),
		};
	}

	/** @return array<string, true> */
	private static function &done(World $world) : array{
		$id = spl_object_id($world);
		if(!isset(self::$done[$id])){
			self::$done[$id] = [];
			$file = Path::join($world->getProvider()->getPath(), self::FILE);
			$data = file_exists($file) ? json_decode((string) file_get_contents($file), true) : null;
			foreach(is_array($data) ? $data : [] as $key){
				self::$done[$id][(string) $key] = true;
			}
		}
		return self::$done[$id];
	}

	public static function forget(World $world) : void{
		unset(self::$done[spl_object_id($world)], self::$built[spl_object_id($world)]);
	}
}
