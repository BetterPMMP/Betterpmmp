<?php

/*
 * BetterPMMP - vanilla maps (empty map -> filled map, rendering, markers).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\map;

use pocketmine\block\Liquid;
use pocketmine\block\Water;
use pocketmine\color\Color;
use pocketmine\item\ExtraVanillaItems;
use pocketmine\item\Item;
use pocketmine\network\mcpe\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\MapDecoration;
use pocketmine\network\mcpe\protocol\types\MapTrackedObject;
use pocketmine\network\mcpe\protocol\types\MapImage;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\World;
use function base64_decode;
use function base64_encode;
use function chr;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function floor;
use function intdiv;
use function is_array;
use function array_map;
use function dirname;
use function is_int;
use function is_dir;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function mkdir;
use function mt_rand;
use function ord;
use function str_contains;
use function str_repeat;
use function strlen;

/**
 * Vanilla maps: using an empty map creates a filled map centred on the
 * vanilla map grid (128 blocks per map at scale 0). The map is drawn from the
 * world with vanilla map colours and north-south height shading, keeps
 * drawing while a player holds it and shows the holder as a marker. Maps are
 * stored in the world folder (betterpmmp_maps) and survive restarts.
 */
final class MapManager{

	public const TAG_UUID = "map_uuid";
	public const TAG_SCALE = "map_scale";

	/** @var array<int, array{world: string, x: int, z: int, scale: int, pixels: string, target?: array{int, int, int, bool}|null, locked?: bool}> */
	private static array $maps = [];
	/** @var array<int, int> state id => rgb */
	private static array $colorCache = [];
	private static int $ticker = 0;
	/** @var array<int, array<int, true>> player entity id => map ids the client asked for */
	private static array $requested = [];

	public static function createFilledMap(Player $player, int $scale = 0) : ?Item{
		$item = ExtraVanillaItems::get("minecraft:filled_map");
		if($item === null){
			return null;
		}
		$size = 128 << $scale;
		$pos = $player->getPosition();
		// vanilla map grid alignment
		$cx = (int) (floor(($pos->x + 64) / $size) * $size + intdiv($size, 2) - 64);
		$cz = (int) (floor(($pos->z + 64) / $size) * $size + intdiv($size, 2) - 64);
		$id = mt_rand(1, 0x7fffffff) * 4096 + mt_rand(0, 4095);
		self::$maps[$id] = ["world" => $player->getWorld()->getFolderName(), "x" => $cx, "z" => $cz, "scale" => $scale, "pixels" => str_repeat("\0", 128 * 128 * 3)];
		self::render($id, $player->getWorld(), 0, 0, 127, 127);
		self::save($id, $player->getWorld());
		Server::getInstance()->getLogger()->info("BetterPMMP Karte: Karte $id für " . $player->getName() . " erstellt");
		$tag = $item->getNamedTag();
		$tag->setLong(self::TAG_UUID, $id);
		$tag->setInt(self::TAG_SCALE, $scale);
		$tag->setByte("map_display_players", 1);
		// vanilla filled maps are marked as initialised, otherwise the client shows an empty map
		$tag->setByte("map_is_init", 1);
		$tag->setByte("map_is_scaling", 0);
		$tag->setInt("map_name_index", 1);
		$item->setNamedTag($tag);
		return $item;
	}

	/**
	 * BetterPMMP: an explorer / treasure map centred on a target with its
	 * marker (icon: 4 = red X, 14 = mansion, 15 = monument).
	 */
	public static function createTargetMap(World $world, int $targetX, int $targetZ, int $scale, int $icon, bool $treasure) : ?Item{
		$item = ExtraVanillaItems::get("minecraft:filled_map");
		if($item === null){
			return null;
		}
		$size = 128 << $scale;
		$cx = (int) (floor(($targetX + 64) / $size) * $size + intdiv($size, 2) - 64);
		$cz = (int) (floor(($targetZ + 64) / $size) * $size + intdiv($size, 2) - 64);
		$id = mt_rand(1, 0x7fffffff) * 4096 + mt_rand(0, 4095);
		self::$maps[$id] = ["world" => $world->getFolderName(), "x" => $cx, "z" => $cz, "scale" => $scale, "pixels" => str_repeat("\0", 128 * 128 * 3), "target" => [$targetX, $targetZ, $icon, !$treasure]];
		self::render($id, $world, 0, 0, 127, 127);
		self::save($id, $world);
		$tag = $item->getNamedTag();
		$tag->setLong(self::TAG_UUID, $id);
		$tag->setInt(self::TAG_SCALE, $scale);
		$tag->setByte("map_display_players", 1);
		$tag->setByte("map_is_init", 1);
		$tag->setByte("map_is_scaling", 0);
		$tag->setInt("map_name_index", 1);
		$item->setNamedTag($tag);
		return $item;
	}

	/** Map id of a filled map item, or null. */
	public static function idOf(Item $item) : ?int{
		$id = $item->getNamedTag()->getTag(self::TAG_UUID)?->getValue();
		return is_int($id) && self::load($id) ? $id : null;
	}

	public static function scaleOf(int $id) : int{
		return self::$maps[$id]["scale"] ?? 0;
	}

	public static function isLocked(int $id) : bool{
		return (bool) (self::$maps[$id]["locked"] ?? false);
	}

	/**
	 * BetterPMMP cartography table: a new map derived from one - "zoom" (one
	 * scale bigger, same area re-aligned, drawn while exploring) or "lock" (a
	 * frozen copy). It is only saved by {@link persist()} when the player takes it.
	 */
	public static function derive(Item $map, string $mode) : ?Item{
		$id = self::idOf($map);
		if($id === null){
			return null;
		}
		$data = self::$maps[$id];
		$newId = mt_rand(1, 0x7fffffff) * 4096 + mt_rand(0, 4095);
		if($mode === "zoom"){
			if($data["scale"] >= 4){
				return null;
			}
			$scale = $data["scale"] + 1;
			$size = 128 << $scale;
			$cx = (int) (floor(($data["x"] + 64) / $size) * $size + intdiv($size, 2) - 64);
			$cz = (int) (floor(($data["z"] + 64) / $size) * $size + intdiv($size, 2) - 64);
			self::$maps[$newId] = ["world" => $data["world"], "x" => $cx, "z" => $cz, "scale" => $scale, "pixels" => str_repeat("\0", 128 * 128 * 3), "target" => $data["target"] ?? null];
			try{
				$world = Server::getInstance()->getWorldManager()->getWorldByName($data["world"]);
			}catch(\RuntimeException){
				$world = null;
			}
			if($world !== null){
				self::render($newId, $world, 0, 0, 127, 127);
			}
		}else{
			self::$maps[$newId] = $data;
			self::$maps[$newId]["locked"] = true;
		}
		$item = clone $map;
		$tag = $item->getNamedTag();
		$tag->setLong(self::TAG_UUID, $newId);
		$tag->setInt(self::TAG_SCALE, self::$maps[$newId]["scale"]);
		$tag->setByte("map_is_scaling", $mode === "zoom" ? 1 : 0);
		$tag->setByte("map_locked", $mode === "lock" ? 1 : 0);
		$item->setNamedTag($tag);
		return $item->setCount(1);
	}

	public static function persist(Item $map) : void{
		$id = $map->getNamedTag()->getTag(self::TAG_UUID)?->getValue();
		if(is_int($id) && isset(self::$maps[$id]) && ($world = Server::getInstance()->getWorldManager()->getWorldByName(self::$maps[$id]["world"])) !== null){
			self::save($id, $world);
		}
	}

	private static function mapFile(World $world, int $id) : string{
		return $world->getProvider()->getPath() . "/betterpmmp_maps/" . $id . ".json";
	}

	/** BetterPMMP: maps are also kept in the server folder, so a world plugin or a moved world cannot lose them. */
	private static function serverMapFile(int $id) : ?string{
		try{
			return Server::getInstance()->getDataPath() . "betterpmmp_maps/" . $id . ".json";
		}catch(\RuntimeException){
			return null;
		}
	}

	private static function save(int $id, World $world) : void{
		$data = self::$maps[$id] ?? null;
		if($data === null){
			return;
		}
		$json = json_encode(["world" => $data["world"], "x" => $data["x"], "z" => $data["z"], "scale" => $data["scale"], "pixels" => base64_encode($data["pixels"]), "target" => $data["target"] ?? null, "locked" => $data["locked"] ?? false]);
		if($json === false){
			return;
		}
		foreach([self::mapFile($world, $id), self::serverMapFile($id)] as $file){
			if($file === null){
				continue;
			}
			$dir = dirname($file);
			if(!is_dir($dir)){
				@mkdir($dir, 0777, true);
			}
			if(@file_put_contents($file, $json) === false){
				Server::getInstance()->getLogger()->warning("BetterPMMP Karte: konnte Karte $id nicht nach $file speichern");
			}
		}
	}

	/** Loads a map from the server folder or any loaded world's folder. */
	private static function load(int $id) : bool{
		if(isset(self::$maps[$id])){
			return true;
		}
		$files = [];
		if(($central = self::serverMapFile($id)) !== null){
			$files[] = [$central, null];
		}
		foreach(Server::getInstance()->getWorldManager()->getWorlds() as $world){
			$files[] = [self::mapFile($world, $id), $world];
		}
		foreach($files as [$file, $world]){
			if(!file_exists($file)){
				continue;
			}
			$data = json_decode((string) file_get_contents($file), true);
			if(!is_array($data)){
				continue;
			}
			$pixels = base64_decode((string) ($data["pixels"] ?? ""), true);
			self::$maps[$id] = [
				"world" => (string) ($data["world"] ?? ($world?->getFolderName() ?? "world")),
				"x" => (int) ($data["x"] ?? 0),
				"z" => (int) ($data["z"] ?? 0),
				"scale" => (int) ($data["scale"] ?? 0),
				"pixels" => $pixels !== false && strlen($pixels) === 128 * 128 * 3 ? $pixels : str_repeat("\0", 128 * 128 * 3),
				"locked" => (bool) ($data["locked"] ?? false),
				"target" => is_array($data["target"] ?? null) && count($data["target"]) === 4 ? [(int) $data["target"][0], (int) $data["target"][1], (int) $data["target"][2], (bool) $data["target"][3]] : null,
			];
			return true;
		}
		Server::getInstance()->getLogger()->info("BetterPMMP Karte: Karte $id nicht gefunden (gesucht: " . implode(", ", array_map(fn($f) => $f[0], $files)) . ")");
		return false;
	}

	/** Base colour of a block on maps (vanilla MapColor palette), -1 = nothing to see. */
	public static function blockColor(int $stateId) : int{
		if(isset(self::$colorCache[$stateId])){
			return self::$colorCache[$stateId];
		}
		try{
			$name = GlobalBlockStateHandlers::getSerializer()->serialize($stateId)->getName();
		}catch(\Throwable){
			$name = "";
		}
		$has = fn(string ...$words) : bool => self::containsAny($name, $words);
		$color = match(true){
			$name === "minecraft:air" || $name === "" => -1,
			$name === "minecraft:grass_block" => 0x7fb238,
			$has("water") => 0x4040ff,
			$has("lava", "fire", "magma") => 0xff0000,
			$has("ice") => 0xa0a0ff,
			$has("snow") => 0xffffff,
			$has("leaves", "vine", "sapling", "fern", "short_grass", "tall_grass", "flower", "kelp", "seagrass", "cactus", "sugar_cane", "lily", "bush", "azalea", "moss", "dandelion", "poppy", "tulip", "orchid", "allium", "bluet", "daisy", "cornflower", "lilac", "peony", "rose") => 0x007c00,
			$has("red_sand", "terracotta", "acacia") => 0xd87f33,
			$has("sand", "end_stone", "birch", "glowstone", "bone") => 0xf7e9a3,
			$has("white") => 0xffffff,
			$has("orange") => 0xd87f33,
			$has("magenta") => 0xb24cd8,
			$has("light_blue") => 0x6699d8,
			$has("yellow") => 0xe5e533,
			$has("lime") => 0x7fcc19,
			$has("pink") => 0xf27fa5,
			$has("light_gray") => 0x999999,
			$has("gray") => 0x4c4c4c,
			$has("cyan") => 0x4c7f99,
			$has("purple") => 0x7f3fb2,
			$has("blue") => 0x334cb2,
			$has("brown") => 0x664c33,
			$has("green") => 0x667f33,
			$has("red") => 0x993333,
			$has("black") => 0x191919,
			$has("dirt", "farmland", "path", "podzol", "mud", "rooted", "mycelium", "granite", "jungle") => 0x976d4d,
			$has("netherrack", "nether", "crimson", "warped") => 0x700200,
			$has("deepslate", "tuff", "basalt", "blackstone") => 0x646464,
			$has("quartz", "diorite", "calcite") => 0xfffcf5,
			$has("iron", "anvil", "chain") => 0xa7a7a7,
			$has("clay") => 0xa4a8b8,
			$has("planks", "log", "wood", "oak", "spruce", "mangrove", "cherry", "chest", "crafting", "bookshelf", "fence", "door", "stairs") => 0x8f7748,
			$has("gold") => 0xfaee4d,
			$has("diamond") => 0x5cdbd5,
			$has("emerald") => 0x00d93a,
			$has("lapis") => 0x4a80ff,
			$has("obsidian") => 0x191919,
			default => 0x707070,
		};
		return self::$colorCache[$stateId] = $color;
	}

	/** @param string[] $words */
	private static function containsAny(string $name, array $words) : bool{
		foreach($words as $word){
			if(str_contains($name, $word)){
				return true;
			}
		}
		return false;
	}

	/** Draws pixels [x1..x2] x [y1..y2] of a map from loaded chunks. */
	private static function render(int $id, World $world, int $x1, int $y1, int $x2, int $y2) : bool{
		$map = self::$maps[$id];
		$step = 1 << $map["scale"];
		$originX = $map["x"] - 64 * $step;
		$originZ = $map["z"] - 64 * $step;
		$pixels = $map["pixels"];
		$changed = false;
		for($py = max(0, $y1); $py <= min(127, $y2); ++$py){
			$wz = $originZ + $py * $step;
			$northHeight = null;
			for($px = max(0, $x1); $px <= min(127, $x2); ++$px){
				$wx = $originX + $px * $step;
				if(!$world->isChunkLoaded($wx >> 4, $wz >> 4)){
					continue;
				}
				$top = $world->getHighestBlockAt($wx, $wz);
				if($top === null){
					continue;
				}
				$block = $world->getBlockAt($wx, $top, $wz);
				$rgb = self::blockColor($block->getStateId());
				if($rgb < 0){
					continue;
				}
				// vanilla shading: compare with the block one step to the north
				$north = $world->isChunkLoaded($wx >> 4, ($wz - $step) >> 4) ? ($world->getHighestBlockAt($wx, $wz - $step) ?? $top) : $top;
				if($block instanceof Water || ($block instanceof Liquid && $rgb === 0x4040ff)){
					$depth = 0;
					for($d = $top; $d > $world->getMinY() && $depth < 10 && $world->getBlockAt($wx, $d, $wz) instanceof Water; --$d){
						++$depth;
					}
					$shade = $depth > 7 ? 180 : ($depth > 3 ? 220 : 255);
				}else{
					$shade = $top > $north ? 255 : ($top === $north ? 220 : 180);
				}
				$r = (($rgb >> 16) & 0xff) * $shade >> 8;
				$g = (($rgb >> 8) & 0xff) * $shade >> 8;
				$b = ($rgb & 0xff) * $shade >> 8;
				$offset = ($py * 128 + $px) * 3;
				$new = chr($r) . chr($g) . chr($b);
				if($pixels[$offset] . $pixels[$offset + 1] . $pixels[$offset + 2] !== $new){
					$pixels[$offset] = $new[0];
					$pixels[$offset + 1] = $new[1];
					$pixels[$offset + 2] = $new[2];
					$changed = true;
				}
			}
		}
		self::$maps[$id]["pixels"] = $pixels;
		return $changed;
	}

	private static function image(int $id, int $x1, int $y1, int $x2, int $y2) : MapImage{
		$pixels = self::$maps[$id]["pixels"];
		$rows = [];
		for($py = $y1; $py <= $y2; ++$py){
			$row = [];
			for($px = $x1; $px <= $x2; ++$px){
				$offset = ($py * 128 + $px) * 3;
				$r = ord($pixels[$offset]);
				$g = ord($pixels[$offset + 1]);
				$b = ord($pixels[$offset + 2]);
				// 1.26.60 sends map pixels as big-endian B,G,R,A (see gophertunnel BEARGB); the protocol
				// library writes Color::toRGBA() big-endian (R,G,B,A), so red and blue are swapped here
				$row[] = ($r | $g | $b) === 0 ? new Color(0, 0, 0, 0) : new Color($b, $g, $r);
			}
			$rows[] = $row;
		}
		return new MapImage($rows);
	}

	/**
	 * Markers with the tracked objects they belong to. The 26.60 protocol pairs
	 * every decoration with a tracked actor (same list length) - sending markers
	 * without them makes the client disconnect.
	 * @return array{MapDecoration[], MapTrackedObject[]}
	 */
	private static function decorations(int $id, World $world) : array{
		$map = self::$maps[$id];
		$step = 1 << $map["scale"];
		$decorations = [];
		$tracked = [];
		foreach($world->getPlayers() as $player){
			$pos = $player->getPosition();
			$dx = ($pos->x - $map["x"]) / $step;
			$dz = ($pos->z - $map["z"]) / $step;
			if($dx < -64 || $dx >= 64 || $dz < -64 || $dz >= 64){
				continue;
			}
			$rotation = ((int) floor($player->getLocation()->getYaw() * 16 / 360 + 0.5)) & 0x0f;
			$decorations[] = new MapDecoration(0, $rotation, ((int) ($dx * 2)) & 0xff, ((int) ($dz * 2)) & 0xff, "", new Color(255, 255, 255));
			$object = new MapTrackedObject();
			$object->type = MapTrackedObject::TYPE_ENTITY;
			$object->actorUniqueId = $player->getId();
			$tracked[] = $object;
		}
		$target = $map["target"] ?? null;
		if($target !== null){
			$dx = ($target[0] - $map["x"]) / $step;
			$dz = ($target[1] - $map["z"]) / $step;
			if($dx >= -64 && $dx < 64 && $dz >= -64 && $dz < 64){
				$decorations[] = new MapDecoration($target[2], 8, ((int) ($dx * 2)) & 0xff, ((int) ($dz * 2)) & 0xff, "", new Color(255, 255, 255));
				$object = new MapTrackedObject();
				$object->type = MapTrackedObject::TYPE_BLOCK;
				$object->blockPosition = new BlockPosition($target[0], 64, $target[1]);
				$tracked[] = $object;
			}
		}
		return [$decorations, $tracked];
	}

	private static function packet(int $id, World $world, ?array $region = null) : ClientboundMapItemDataPacket{
		$map = self::$maps[$id];
		[$x1, $y1, $x2, $y2] = $region ?? [0, 0, 127, 127];
		$packet = new ClientboundMapItemDataPacket();
		$packet->mapId = $id;
		$packet->dimensionId = $world->getDimensionId();
		$packet->origin = new BlockPosition($map["x"], 0, $map["z"]);
		$packet->scale = $map["scale"];
		[$packet->decorations, $packet->trackedEntities] = self::decorations($id, $world);
		$packet->xOffset = $x1;
		$packet->yOffset = $y1;
		$packet->colors = self::image($id, $x1, $y1, $x2, $y2);
		return $packet;
	}

	/** The client asks for a map's contents (MapInfoRequest). */
	public static function handleRequest(Player $player, int $id) : void{
		if(!self::load($id)){
			Server::getInstance()->getLogger()->info("BetterPMMP Karte: " . $player->getName() . " fragt unbekannte Karte $id an");
			return;
		}
		Server::getInstance()->getLogger()->info("BetterPMMP Karte: " . $player->getName() . " fragt Karte $id an");
		$world = Server::getInstance()->getWorldManager()->getWorldByName(self::$maps[$id]["world"]) ?? $player->getWorld();
		$first = !isset(self::$requested[$player->getId()][$id]);
		self::$requested[$player->getId()][$id] = true;
		if($first && \pocketmine\BetterPMMPConfig::flag("maps", "send-creation-packet", true)){
			// vanilla first sends the map "creation" (the map ids it is part of), then the image
			$creation = new ClientboundMapItemDataPacket();
			$creation->mapId = $id;
			$creation->dimensionId = $world->getDimensionId();
			$creation->origin = new BlockPosition(self::$maps[$id]["x"], 0, self::$maps[$id]["z"]);
			$creation->parentMapIds = [$id];
			$creation->scale = self::$maps[$id]["scale"];
			$player->getNetworkSession()->sendDataPacket($creation);
			Server::getInstance()->getLogger()->info("BetterPMMP Karte: Erstellung von Karte $id an " . $player->getName() . " gesendet");
		}
		if(\pocketmine\BetterPMMPConfig::flag("maps", "send-images", true)){
			$player->getNetworkSession()->sendDataPacket(self::packet($id, $world));
			Server::getInstance()->getLogger()->info("BetterPMMP Karte: Bild von Karte $id an " . $player->getName() . " gesendet");
		}
	}

	/** Keeps drawing maps held by players and moves their markers (every 20 ticks). */
	public static function tick() : void{
		if(++self::$ticker < 4){
			return;
		}
		self::$ticker = 0;
		foreach(Server::getInstance()->getOnlinePlayers() as $player){
			if(!$player->isConnected() || !$player->isAlive()){
				continue;
			}
			$hand = $player->getInventory()->getItemInHand();
			if(ExplorerMaps::isUnresolved($hand)){
				$resolved = ExplorerMaps::resolve($player, $hand);
				if($resolved !== null){
					$resolved->setCount($hand->getCount());
					$player->getInventory()->setItemInHand($resolved);
				}
				continue;
			}
			foreach([$player->getInventory()->getItemInHand(), $player->getOffHandInventory()->getItem(0)] as $item){
				$id = $item->getNamedTag()->getTag(self::TAG_UUID)?->getValue();
				if(!is_int($id) || !self::load($id)){
					continue;
				}
				$map = self::$maps[$id];
				$world = $player->getWorld();
				if($world->getFolderName() !== $map["world"]){
					continue;
				}
				// a buried treasure is dug in when its finder comes close
				$target = $map["target"] ?? null;
				if($target !== null && !$target[3] && $player->getPosition()->distanceSquared(new \pocketmine\math\Vector3($target[0], $player->getPosition()->y, $target[1])) < 48 * 48
					&& ExplorerMaps::placeTreasure($world, $target[0], $target[1])){
					self::$maps[$id]["target"][3] = true;
					self::save($id, $world);
				}
				// vanilla servers only send map data for maps the client has asked for
				if(!isset(self::$requested[$player->getId()][$id])){
					continue;
				}
				$step = 1 << $map["scale"];
				$px = (int) floor(($player->getPosition()->x - $map["x"]) / $step) + 64;
				$py = (int) floor(($player->getPosition()->z - $map["z"]) / $step) + 64;
				$changed = false;
				if(!self::isLocked($id) && $px >= -16 && $px < 144 && $py >= -16 && $py < 144){
					$changed = self::render($id, $world, max(0, $px - 16), max(0, $py - 16), min(127, $px + 16), min(127, $py + 16));
					if($changed){
						self::save($id, $world);
					}
				}
				// full image (markers move every update)
				if(\pocketmine\BetterPMMPConfig::flag("maps", "send-images", true)){
					$player->getNetworkSession()->sendDataPacket(self::packet($id, $world));
				}
			}
		}
	}
}
