<?php

/*
 * BetterPMMP - the game's own structure templates, fetched from Mojang by the server.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\BetterPMMPConfig;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Internet;
use Symfony\Component\Filesystem\Path;
use function array_key_exists;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function gzdecode;
use function hash_file;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function putenv;
use function rename;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function unlink;

/**
 * Villages, outposts, bastions, ancient cities, trial chambers ... are put together from several hundred small
 * templates. They belong to Mojang, so BetterPMMP does not contain them: the server downloads the official
 * Minecraft server once from Mojang and takes the structure files out of it ("structures" in betterpmmp.yml).
 * Without them the generator falls back to BetterPMMP's own, simpler buildings.
 *
 * Generation runs in worker threads. The folder is therefore announced through an environment variable, which
 * all threads of the process share; it is only set once, before the first world is loaded.
 */
final class VanillaTemplates{
	private const ENV = "BETTERPMMP_VANILLA_STRUCTURES";
	public const GAME_VERSION = "26.4.1";
	/** Raise when the layout of the prepared files changes. */
	private const FORMAT = 1;
	private const SERVER_URL = "https://piston-data.mojang.com/v1/objects/20079a472e74225dc17f924ae69eb7710b372f58/server.jar";
	private const SERVER_SHA1 = "20079a472e74225dc17f924ae69eb7710b372f58";
	private const NESTED_JAR = "META-INF/versions/" . self::GAME_VERSION . "/server-" . self::GAME_VERSION . ".jar";

	private static ?string $dir = null;
	private static bool $looked = false;
	/** @var array<string, array<string, mixed>> */
	private static array $json = [];

	/** Folder with the prepared templates, or null if the server does not have them. */
	public static function dir() : ?string{
		if(!self::$looked){
			self::$looked = true;
			$dir = getenv(self::ENV);
			self::$dir = $dir !== false && $dir !== "" && is_file($dir . "/version.txt") ? $dir : null;
		}
		return self::$dir;
	}

	public static function available() : bool{
		return self::dir() !== null;
	}

	/** Makes the templates in a prepared folder available to all threads. */
	public static function activate(string $dir) : void{
		putenv(self::ENV . "=" . $dir);
		self::$looked = false;
		self::$json = [];
	}

	/** Called once at server start, before any world is loaded. */
	public static function prepare(string $dataPath, \Logger $logger) : void{
		if(!BetterPMMPConfig::flag("structures", "vanilla-templates", true)){
			return;
		}
		$dir = Path::join($dataPath, "vanilla-structures");
		$version = self::GAME_VERSION . "-" . self::FORMAT;
		if(is_file($dir . "/version.txt") && file_get_contents($dir . "/version.txt") === $version){
			self::activate($dir);
			return;
		}
		$jar = Path::join($dataPath, "vanilla-structures-download-" . getmypid() . ".jar");
		try{
			$logger->info("[Strukturen] Lade die Original-Baupläne einmalig von Mojang (ca. 61 MB) ...");
			$result = Internet::getURL(self::SERVER_URL, 300, ["User-Agent: BetterPMMP"], $err);
			if($result === null || $result->getCode() !== 200){
				throw new \RuntimeException($err ?? "HTTP " . ($result?->getCode() ?? 0));
			}
			Filesystem::safeFilePutContents($jar, $result->getBody());
			unset($result);
			if(hash_file("sha1", $jar) !== self::SERVER_SHA1){
				throw new \RuntimeException("Prüfsumme stimmt nicht");
			}
			$count = self::install($jar, $dir);
			self::activate($dir);
			$logger->info("[Strukturen] $count Original-Baupläne bereit (Minecraft " . self::GAME_VERSION . ", © Mojang, es gilt die Minecraft-EULA)");
		}catch(\Throwable $e){
			$logger->warning("[Strukturen] Original-Baupläne nicht verfügbar (" . $e->getMessage() . "), neue Dörfer usw. nutzen die einfachen BetterPMMP-Gebäude. Nächster Versuch beim nächsten Start.");
		}finally{
			@unlink($jar);
		}
	}

	/** Takes the structure files out of the official server jar and prepares the indexes used by the generator. */
	public static function install(string $serverJar, string $dir) : int{
		$work = $dir . ".tmp";
		if(is_dir($work)){
			Filesystem::recursiveUnlink($work);
		}
		@mkdir($work, 0777, true);
		$inner = $work . "/server.jar";
		$zip = new \ZipArchive();
		if($zip->open($serverJar) !== true){
			throw new \RuntimeException("Datei ist kein Archiv");
		}
		$nested = $zip->getFromName(self::NESTED_JAR);
		$zip->close();
		if($nested === false){
			throw new \RuntimeException("Server-Archiv hat einen anderen Aufbau");
		}
		file_put_contents($inner, $nested);
		unset($nested);
		$zip = new \ZipArchive();
		if($zip->open($inner) !== true){
			throw new \RuntimeException("Server-Archiv ist beschädigt");
		}
		$index = $pools = $processors = $loot = [];
		$prefix = "data/minecraft/";
		for($i = 0; $i < $zip->numFiles; ++$i){
			$name = (string) $zip->getNameIndex($i);
			if(!str_starts_with($name, $prefix) || str_contains($name, "..")){
				continue;
			}
			$name = substr($name, strlen($prefix));
			if(str_starts_with($name, "structure/") && str_ends_with($name, ".nbt")){
				$data = (string) $zip->getFromIndex($i);
				$file = $work . "/" . $name;
				if(!is_dir(dirname($file))){
					mkdir(dirname($file), 0777, true);
				}
				file_put_contents($file, $data);
				$index[substr($name, 10, -4)] = self::describe($data);
			}elseif(str_ends_with($name, ".json")){
				foreach(["worldgen/template_pool/", "worldgen/processor_list/", "loot_table/chests/"] as $kind => $folder){
					if(!str_starts_with($name, $folder)){
						continue;
					}
					$json = json_decode((string) $zip->getFromIndex($i), true);
					$key = substr($name, strlen($folder), -5);
					match($kind){
						0 => $pools[$key] = $json,
						1 => $processors[$key] = $json,
						default => $loot[basename($key)] = $json,
					};
				}
			}
		}
		$zip->close();
		unlink($inner);
		if(count($index) < 1000 || count($pools) < 100){
			throw new \RuntimeException("zu wenige Baupläne gefunden (" . count($index) . ")");
		}
		foreach(["index" => $index, "pools" => $pools, "processors" => $processors, "loot" => $loot] as $file => $data){
			file_put_contents($work . "/" . $file . ".json", json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
		}
		file_put_contents($work . "/version.txt", self::GAME_VERSION . "-" . self::FORMAT);
		if(is_dir($dir)){
			Filesystem::recursiveUnlink($dir);
		}
		if(!rename($work, $dir)){
			throw new \RuntimeException("Ordner $dir kann nicht angelegt werden");
		}
		return count($index);
	}

	/**
	 * What the layout needs to know about a template, so it does not have to read its blocks.
	 * @return array{size: list<int>, jigsaws: list<array<string, mixed>>, mobs: list<array{string, float, float, float, bool}>}
	 */
	private static function describe(string $data) : array{
		$root = (new BigEndianNbtSerializer())->read((string) gzdecode($data))->mustGetCompoundTag();
		$size = [];
		foreach($root->getListTag("size") ?? [] as $dimension){
			$size[] = (int) $dimension->getValue();
		}
		$palette = [];
		$list = $root->getListTag("palette") ?? $root->getListTag("palettes")?->get(0) ?? [];
		foreach($list as $entry){
			$properties = $entry->getCompoundTag("Properties") ?? $entry->getCompoundTag("properties");
			$orientation = $properties?->getTag("orientation");
			$palette[] = $orientation instanceof StringTag ? $orientation->getValue() : null;
		}
		$jigsaws = [];
		foreach($root->getListTag("blocks") ?? [] as $block){
			$orientation = $palette[$block->getInt("state")] ?? null;
			$nbt = $block->getCompoundTag("nbt");
			if($orientation === null || $nbt === null){
				continue;
			}
			$pos = [];
			foreach($block->getListTag("pos") ?? [] as $coordinate){
				$pos[] = (int) $coordinate->getValue();
			}
			[$front, $top] = explode("_", $orientation);
			$jigsaws[] = [
				"pos" => $pos,
				"front" => $front,
				"top" => $top,
				"name" => self::name($nbt->getString("name", "empty")),
				"target" => self::name($nbt->getString("target", "empty")),
				"pool" => self::name($nbt->getString("pool", "empty")),
				"rollable" => $nbt->getString("joint", $front === "up" || $front === "down" ? "rollable" : "aligned") === "rollable",
				"final" => $nbt->getString("final_state", "minecraft:air"),
				"selection" => $nbt->getInt("selection_priority", 0),
				"placement" => $nbt->getInt("placement_priority", 0),
			];
		}
		$mobs = [];
		foreach($root->getListTag("entities") ?? [] as $entity){
			$nbt = $entity->getCompoundTag("nbt");
			$pos = [];
			foreach($entity->getListTag("pos") ?? [] as $coordinate){
				$pos[] = (float) $coordinate->getValue();
			}
			if($nbt instanceof CompoundTag && count($pos) === 3){
				$mobs[] = [self::name($nbt->getString("id", "")), $pos[0], $pos[1], $pos[2], $nbt->getInt("Age", 0) < 0 || $nbt->getByte("IsBaby", 0) !== 0];
			}
		}
		return ["size" => $size, "jigsaws" => $jigsaws, "mobs" => $mobs];
	}

	public static function name(string $id) : string{
		return str_replace("minecraft:", "", $id);
	}

	/** @return array<string, mixed> */
	private static function json(string $file) : array{
		if(!array_key_exists($file, self::$json)){
			$dir = self::dir();
			$data = $dir === null ? null : json_decode((string) @file_get_contents($dir . "/" . $file . ".json"), true);
			self::$json[$file] = is_array($data) ? $data : [];
		}
		return self::$json[$file];
	}

	/** @return array{size: list<int>, jigsaws: list<array<string, mixed>>, mobs: list<array{string, float, float, float, bool}>}|null */
	public static function info(string $template) : ?array{
		return self::json("index")[self::name($template)] ?? null;
	}

	/** @return array<string, mixed>|null */
	public static function pool(string $name) : ?array{
		return self::json("pools")[self::name($name)] ?? null;
	}

	/** @return array<string, mixed>|null */
	public static function processors(string $name) : ?array{
		return self::json("processors")[self::name($name)] ?? null;
	}

	/** @return array<string, mixed>|null */
	public static function loot(string $name) : ?array{
		return self::json("loot")[basename(self::name($name))] ?? null;
	}
}
