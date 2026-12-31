<?php

/*
 * BetterPMMP - the tools every connected AI gets.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\block\BaseSign;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\utils\SignText;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Living;
use pocketmine\lang\Translatable;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use pocketmine\world\generator\GeneratorManager;
use pocketmine\world\Position;
use pocketmine\world\structure\McStructure;
use pocketmine\world\World;
use pocketmine\world\WorldCreationOptions;
use Symfony\Component\Filesystem\Path;
use function abs;
use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function file_get_contents;
use function implode;
use function intdiv;
use function is_array;
use function is_file;
use function is_string;
use function max;
use function mb_str_split;
use function min;
use function preg_match;
use function preg_replace;
use function round;
use function sprintf;
use function sqrt;
use function str_contains;
use function str_replace;
use function strtolower;

final class DefaultAiTools{
	/** blocks one call may look at */
	private const MAX_READ = 32768;
	private const MAX_VIEW = 400000;
	/** written at once, more would be felt by the players */
	private const MAX_SAVE = 40000;
	private const SYMBOLS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789#%&*+=@$<>?!~^/|;:ÄÖÜäöüßÀÁÂÃÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕØÙÚÛÝÞàáâãåæçèéêëìíîïðñòóôõøùúûýþÿ";
	private const BOX = ["x1", "y1", "z1", "x2", "y2", "z2"];

	private function __construct(){
		//NOOP
	}

	/**
	 * @param array<string, array<string, mixed>> $parameters
	 * @param list<string>                        $required
	 */
	private static function add(string $name, AiLevel $level, string $description, array $parameters, array $required, \Closure $handler) : void{
		if(AiTools::get($name) === null){
			AiTools::register(new AiTool($name, $description, $level, $parameters, $required, $handler));
		}
	}

	/** @return array<string, mixed> */
	private static function text(string $description) : array{ return ["type" => "string", "description" => $description]; }

	/** @return array<string, mixed> */
	private static function number(string $description = "") : array{ return ["type" => "integer"] + ($description === "" ? [] : ["description" => $description]); }

	/** @return array<string, mixed> */
	private static function flag(string $description) : array{ return ["type" => "boolean", "description" => $description]; }

	/**
	 * @param list<string> $values
	 * @return array<string, mixed>
	 */
	private static function choice(array $values, string $description) : array{ return ["type" => "string", "enum" => $values, "description" => $description]; }

	public static function register() : void{
		$world = ["world" => self::text("Folder name of the world, default world if left out")];
		$box = [];
		foreach(self::BOX as $name){
			$box[$name] = self::number();
		}
		$at = ["x" => self::number(), "y" => self::number(), "z" => self::number()];

		self::add("server_info", AiLevel::READ, "Version, speed, worlds, players and what you are allowed to do.", [], [], self::serverInfo(...));
		self::add("read_area", AiLevel::READ,
			"Reads all blocks of a box (at most " . self::MAX_READ . ", both corners included). layers[0] is the lowest y; in a layer every text is a row from north (min z) to south and every character a block from west (min x) to east. The palette says what a character means, \".\" is air. build_layers takes the same format.",
			$box + $world, self::BOX, self::readArea(...));
		self::add("view_area", AiLevel::READ,
			"Shows a box as a picture: from above, from one side, or \"3d\" (from the south-east above). Colours are rough map colours. Use it to see a place before building and to check the result.",
			$box + ["view" => self::choice(["3d", "top", "north", "south", "east", "west"], "Where you look from, 3d if left out")] + $world, self::BOX, self::viewArea(...));
		self::add("surface", AiLevel::READ,
			"Height and block of the ground around a point, to find a good place for building.",
			["x" => self::number(), "z" => self::number(), "radius" => self::number("1 to 64, 16 if left out"), "step" => self::number("Distance between the measured columns, 1 to 16, 4 if left out")] + $world, ["x", "z"], self::surface(...));
		self::add("find_blocks", AiLevel::READ,
			"Searches block names (all words must appear) and shows their states with the default values.",
			["query" => self::text("For example \"oak stairs\""), "limit" => self::number("1 to 100, 20 if left out")], ["query"], self::findBlocks(...));
		self::add("list_entities", AiLevel::READ,
			"Players, creatures and other entities around a point.",
			$at + ["radius" => self::number("1 to 128, 32 if left out")] + $world, ["x", "y", "z"], self::listEntities(...));
		self::add("read_log", AiLevel::READ,
			"The last lines of the server log, to look for errors. IP addresses are hidden.",
			["lines" => self::number("1 to 300, 60 if left out"), "contains" => self::text("Only lines with this text")], [], self::readLog(...));
		self::add("list_structures", AiLevel::READ, "Structures saved on this server, for load_structure.", [], [], self::listStructures(...));
		self::add("list_changes", AiLevel::READ, "Your changes that can still be undone, newest first.", [], [], self::listChanges(...));

		self::add("set_blocks", AiLevel::BUILD,
			"Sets single blocks.",
			["blocks" => ["type" => "array", "items" => ["type" => "object", "properties" => $at + ["block" => self::text("Name and states")], "required" => ["x", "y", "z", "block"]]]] + $world, ["blocks"], self::setBlocks(...));
		self::add("fill", AiLevel::BUILD,
			"Fills a box with a block.",
			$box + ["block" => self::text("Name and states"), "mode" => self::choice(["all", "keep", "outline", "walls", "hollow"], "all = every block (default), keep = only where there is air, outline = only the shell, walls = only the four sides, hollow = the shell, with air inside"), "only" => self::text("Replace only this block (all of its states)")] + $world, [...self::BOX, "block"], self::fill(...));
		self::add("shape", AiLevel::BUILD,
			"Builds a round or pointed form. x, y, z is the centre of a sphere, the middle of the lowest layer of cylinder, cone, pyramid and dome, and the start of a line.",
			["shape" => self::choice(["sphere", "dome", "cylinder", "cone", "pyramid", "line"], "Form")] + $at + ["block" => self::text("Name and states"), "radius" => self::number("0 to 64; the thickness of a line is 2 * radius + 1 (0 if left out)"), "height" => self::number("For cylinder, cone and pyramid"), "hollow" => self::flag("Only the shell"), "x2" => self::number("End of a line"), "y2" => self::number("End of a line"), "z2" => self::number("End of a line")] + $world,
			["shape", "x", "y", "z", "block"], self::shape(...));
		self::add("build_layers", AiLevel::BUILD,
			"Builds from drawn layers, best for houses and details. x, y, z is the north-west corner of the lowest layer. Every layer is a list of rows from north to south, every character a block from west to east. \".\" is air, a space keeps what is there, everything else is explained in the palette.",
			$at + ["palette" => ["type" => "object", "description" => "Character => block, for example {\"W\": \"oak_planks\", \"D\": \"wooden_door[direction=1]\"}", "additionalProperties" => ["type" => "string"]], "layers" => ["type" => "array", "items" => ["type" => "array", "items" => ["type" => "string"]]]] + $world,
			["x", "y", "z", "palette", "layers"], self::buildLayers(...));
		self::add("copy_area", AiLevel::BUILD,
			"Copies a box to another place. x, y, z is the new lowest north-west corner.",
			$box + $at + ["with_air" => self::flag("Copy air as well, true if left out"), "world" => self::text("World to copy from"), "to_world" => self::text("World to copy to, the same if left out")], [...self::BOX, "x", "y", "z"], self::copyArea(...));
		self::add("set_sign", AiLevel::BUILD,
			"Writes on a sign that is already there.",
			$at + ["text" => self::text("Up to four lines, separated by line breaks"), "back" => self::flag("Write on the back")] + $world, ["x", "y", "z", "text"], self::setSign(...));
		self::add("save_structure", AiLevel::BUILD,
			"Saves a box (at most 64 blocks wide and long, " . self::MAX_SAVE . " blocks in all) as a structure file. Existing names are refused.",
			$box + ["name" => self::text("Lower case letters, digits, _ and -")] + $world, [...self::BOX, "name"], self::saveStructure(...));
		self::add("load_structure", AiLevel::BUILD,
			"Builds a saved structure. x, y, z is its lowest north-west corner.",
			$at + ["name" => self::text("Name from list_structures"), "rotation" => ["type" => "integer", "enum" => [0, 90, 180, 270], "description" => "Clockwise"], "mirror" => self::choice(["none", "x", "z", "xz"], "Mirror")] + $world, ["x", "y", "z", "name"], self::loadStructure(...));
		self::add("undo", AiLevel::BUILD, "Takes back your last change to a world. Can be used several times.", [], [], static fn(AiArguments $args, AiContext $context) => $context->getAi()->undoLast($context));
		self::add("set_world", AiLevel::BUILD,
			"Changes time, weather or the spawn of a world. undo does not take this back.",
			["time" => self::number("0 = morning, 6000 = noon, 12000 = evening, 18000 = midnight"), "stop_time" => self::flag("true = the time stands still"), "weather" => self::choice(["clear", "rain", "thunder"], "Weather"), "spawn" => ["type" => "object", "properties" => $at, "required" => ["x", "y", "z"]]] + $world, [], self::setWorld(...));

		self::add("run_command", AiLevel::FULL,
			"Runs a server command with the rights of the console and returns its answer, for example \"give Steve diamond 3\", \"tp Steve 0 70 0\" or \"summon cow 10 65 10\". ~ and the world refer to the given place.",
			["command" => self::text("Without the slash"), "x" => self::number(), "y" => self::number(), "z" => self::number()] + $world, ["command"], self::runCommand(...));
		self::add("list_commands", AiLevel::FULL, "All commands of the server and its plugins.", ["contains" => self::text("Only commands with this text")], [], self::listCommands(...));
		self::add("create_world", AiLevel::FULL,
			"Creates a new world and loads it.",
			["name" => self::text("Letters, digits, _ and -"), "type" => self::choice(["void", "flat", "vanilla", "vanilla_nether", "vanilla_end"], "Terrain"), "seed" => self::number("Random if left out")], ["name", "type"], self::createWorld(...));
		self::add("load_world", AiLevel::FULL, "Loads a world that is already on the server.", ["name" => self::text("Folder name")], ["name"], self::loadWorld(...));
	}

	/** @return array<string, mixed> */
	private static function serverInfo(AiArguments $args, AiContext $context) : array{
		$server = $context->server;
		$worlds = [];
		foreach($server->getWorldManager()->getWorlds() as $world){
			$spawn = $world->getSpawnLocation();
			$worlds[] = [
				"name" => $world->getFolderName(),
				"default" => $world === $server->getWorldManager()->getDefaultWorld(),
				"dimension" => match($world->getDimensionId()){ 1 => "nether", 2 => "end", default => "overworld" },
				"spawn" => [$spawn->getFloorX(), $spawn->getFloorY(), $spawn->getFloorZ()],
				"y" => [$world->getMinY(), $world->getMaxY() - 1],
				"time" => $world->getTimeOfDay(),
				"players" => count($world->getPlayers()),
				"you_may_build" => $context->getAi()->level->allows(AiLevel::BUILD) && $context->getAi()->mayChange($world),
			];
		}
		return [
			"server" => VersionInfo::NAME . " " . VersionInfo::BETTERPMMP_BUILD,
			"level" => strtolower($context->getAi()->level->name),
			"tps" => $server->getTicksPerSecondAverage(),
			"load_percent" => $server->getTickUsageAverage(),
			"max_players" => $server->getMaxPlayers(),
			"max_blocks_per_call" => $context->maxBlocks(),
			"worlds" => $worlds,
			"players" => array_map(self::entity(...), array_values($server->getOnlinePlayers())),
			"plugins" => array_values(array_map(static fn($plugin) => $plugin->getDescription()->getFullName() . ($plugin->isEnabled() ? "" : " (disabled)"), $server->getPluginManager()->getPlugins())),
		];
	}

	/** @return array<string, mixed> */
	private static function entity(Entity $entity) : array{
		$at = $entity->getPosition();
		$data = ["type" => "player"];
		if(!$entity instanceof Player){
			$parts = explode("\\", $entity::class);
			try{
				$data["type"] = EntityFactory::getInstance()->getSaveId($entity::class);
			}catch(\InvalidArgumentException){
				$data["type"] = $parts[count($parts) - 1];
			}
		}
		$name = TextFormat::clean($entity instanceof Player ? $entity->getName() : $entity->getNameTag());
		if($name !== ""){
			$data["name"] = $name;
		}
		$data["world"] = $at->isValid() ? $at->getWorld()->getFolderName() : "";
		$data["position"] = [round($at->x, 1), round($at->y, 1), round($at->z, 1)];
		if($entity instanceof Living){
			$data["health"] = round($entity->getHealth(), 1);
		}
		if($entity instanceof Player){
			$data["gamemode"] = strtolower($entity->getGamemode()->name);
		}
		return $data;
	}

	/** @return \Generator<mixed, mixed, mixed, array<string, mixed>> */
	private static function readArea(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$box = $args->box($world, self::MAX_READ);
		yield from $context->load($world, $box, false);
		$air = VanillaBlocks::AIR()->getStateId();
		$symbols = mb_str_split(self::SYMBOLS);
		$used = [$air => "."];
		$palette = $signs = $layers = [];
		for($y = $box->minY; $y <= $box->maxY; ++$y){
			$layer = [];
			for($z = $box->minZ; $z <= $box->maxZ; ++$z){
				$row = "";
				for($x = $box->minX; $x <= $box->maxX; ++$x){
					$block = $world->getBlockAt($x, $y, $z, true, false);
					$state = $block->getStateId();
					if(!isset($used[$state])){
						$symbol = $symbols[count($palette)] ?? throw new AiToolException("Too many different blocks for one call, read a smaller area");
						$used[$state] = $symbol;
						$palette[$symbol] = AiBlocks::format($state);
					}
					$row .= $used[$state];
					if($block instanceof BaseSign){
						$text = TextFormat::clean(implode("\n", $block->getText()->getLines()));
						$signs[] = ["at" => [$x, $y, $z], "text" => $text];
					}
				}
				$layer[] = $row;
				yield;
			}
			$layers[] = $layer;
		}
		$result = ["from" => [$box->minX, $box->minY, $box->minZ], "palette" => (object) $palette, "layers" => $layers];
		if($signs !== []){
			$result["signs"] = $signs;
		}
		return $result;
	}

	/** @return \Generator<mixed, mixed, mixed, AiImage> */
	private static function viewArea(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$box = $args->box($world, self::MAX_VIEW);
		$view = $args->choice("view", ["3d", "top", "north", "south", "east", "west"], "3d");
		yield from $context->load($world, $box, false);
		$sx = $box->sizeX();
		$sy = $box->sizeY();
		$sz = $box->sizeZ();
		//colour of every block, -1 = nothing
		$colors = [];
		for($x = 0; $x < $sx; ++$x){
			for($z = 0; $z < $sz; ++$z){
				for($y = 0; $y < $sy; ++$y){
					$color = \pocketmine\world\map\MapManager::blockColor($world->getBlockAt($box->minX + $x, $box->minY + $y, $box->minZ + $z, false, false)->getStateId());
					if($color >= 0){
						$colors[($x * $sz + $z) * $sy + $y] = $color;
					}
				}
				yield;
			}
		}
		$caption = "x " . $box->minX . " to " . $box->maxX . ", y " . $box->minY . " to " . $box->maxY . ", z " . $box->minZ . " to " . $box->maxZ . " in " . $world->getFolderName() . ". ";
		if($view === "3d"){
			return yield from self::view3d($colors, $sx, $sy, $sz, $caption);
		}
		//columns and rows of the picture, and how deep one can look
		[$w, $h, $depth] = match($view){
			"top" => [$sx, $sz, $sy],
			"north", "south" => [$sx, $sy, $sz],
			default => [$sz, $sy, $sx],
		};
		$scale = max(1, min(16, intdiv(800, max($w, $h))));
		if(max($w, $h) > 2000){
			throw new AiToolException("Too wide for a picture, at most 2000 blocks");
		}
		$image = new AiImage($w * $scale, $h * $scale, $caption . match($view){
			"top" => "Seen from above: left is west, top is north. Higher blocks are brighter.",
			"north" => "Seen from the north: left is east. Farther blocks are darker.",
			"south" => "Seen from the south: left is west. Farther blocks are darker.",
			"east" => "Seen from the east: left is south. Farther blocks are darker.",
			default => "Seen from the west: left is north. Farther blocks are darker.",
		} . " One block is $scale pixels.");
		for($i = 0; $i < $w; ++$i){
			for($j = 0; $j < $h; ++$j){
				for($d = 0; $d < $depth; ++$d){
					[$x, $y, $z] = match($view){
						"top" => [$i, $sy - 1 - $d, $j],
						"north" => [$sx - 1 - $i, $sy - 1 - $j, $d],
						"south" => [$i, $sy - 1 - $j, $sz - 1 - $d],
						"east" => [$sx - 1 - $d, $sy - 1 - $j, $sz - 1 - $i],
						default => [$d, $sy - 1 - $j, $i],
					};
					$color = $colors[($x * $sz + $z) * $sy + $y] ?? -1;
					if($color >= 0){
						$image->rect($i * $scale, $j * $scale, $scale, $scale, AiImage::shade($color, 1.0 - 0.55 * $d / max(1, $depth - 1)));
						break;
					}
				}
			}
			yield;
		}
		return $image;
	}

	/**
	 * Every block is a small cube with a bright top and two darker sides, drawn from the back to the front.
	 *
	 * @param array<int, int> $colors
	 * @return \Generator<mixed, mixed, mixed, AiImage>
	 */
	private static function view3d(array $colors, int $sx, int $sy, int $sz, string $caption) : \Generator{
		//half the width of a cube; its height is the same
		$s = max(2, min(12, 2 * intdiv(450, max($sx + $sz, intdiv($sx + $sz, 2) + $sy))));
		$width = ($sx + $sz) * $s;
		$height = intdiv(($sx + $sz) * $s, 2) + $sy * $s;
		if($width * $height > 4_000_000){
			throw new AiToolException("Too big for a 3d picture, use a smaller area or view \"top\"");
		}
		$image = new AiImage($width, $height, $caption . "Seen from the south-east above: north is at the upper right, west at the upper left, the nearest corner is max x / max z.");
		for($x = 0; $x < $sx; ++$x){
			for($z = 0; $z < $sz; ++$z){
				$column = ($x * $sz + $z) * $sy;
				for($y = 0; $y < $sy; ++$y){
					$color = $colors[$column + $y] ?? -1;
					if($color < 0){
						continue;
					}
					$top = $y + 1 >= $sy || !isset($colors[$column + $y + 1]);
					$east = $x + 1 >= $sx || !isset($colors[$column + $sz * $sy + $y]);
					$south = $z + 1 >= $sz || !isset($colors[$column + $sy + $y]);
					if(!$top && !$east && !$south){
						continue;
					}
					//left corner of the cube, middle of its top face
					$left = ($x - $z + $sz - 1) * $s;
					$middle = intdiv(($x + $z + 1) * $s, 2) + ($sy - 1 - $y) * $s;
					for($i = 0; $i < 2 * $s; ++$i){
						$half = intdiv(($i < $s ? $i : 2 * $s - 1 - $i), 2) + 1;
						if($top){
							$image->rect($left + $i, $middle - $half, 1, 2 * $half, $color);
						}
						if($i < $s ? $south : $east){
							$image->rect($left + $i, $middle + $half, 1, $s, AiImage::shade($color, $i < $s ? 0.78 : 0.6));
						}
					}
				}
				yield;
			}
		}
		return $image;
	}

	/** @return \Generator<mixed, mixed, mixed, array<string, mixed>> */
	private static function surface(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$x = $args->int("x");
		$z = $args->int("z");
		$radius = $args->int("radius", 16, 1, 64);
		$step = $args->int("step", 4, 1, 16);
		$box = AiBox::of($x - $radius, 0, $z - $radius, $x + $radius, 0, $z + $radius);
		yield from $context->load($world, $box, false);
		$heights = $blocks = [];
		$low = \PHP_INT_MAX;
		$high = \PHP_INT_MIN;
		for($cz = $box->minZ; $cz <= $box->maxZ; $cz += $step){
			$row = [];
			for($cx = $box->minX; $cx <= $box->maxX; $cx += $step){
				$y = $world->getHighestBlockAt($cx, $cz);
				$row[] = $y;
				if($y !== null){
					$low = min($low, $y);
					$high = max($high, $y);
					$name = explode("[", AiBlocks::format($world->getBlockAt($cx, $y, $cz)->getStateId()))[0];
					$blocks[$name] = ($blocks[$name] ?? 0) + 1;
				}
			}
			$heights[] = $row;
			yield;
		}
		\arsort($blocks);
		return ["from" => [$box->minX, $box->minZ], "step" => $step, "rows" => "north to south, values west to east; null = no block", "highest_block_y" => $heights, "lowest" => $blocks === [] ? null : $low, "highest" => $blocks === [] ? null : $high, "top_blocks" => (object) $blocks];
	}

	/** @return array<string, mixed> */
	private static function findBlocks(AiArguments $args, AiContext $context) : array{
		$result = [];
		foreach(AiBlocks::search($args->string("query", null, 100), $args->int("limit", 20, 1, 100)) as $name){
			$result[$name] = (object) AiBlocks::defaultStates($name);
		}
		return ["blocks" => (object) $result];
	}

	/** @return array<string, mixed> */
	private static function listEntities(AiArguments $args, AiContext $context) : array{
		$world = $args->world($context->server);
		$r = $args->int("radius", 32, 1, 128);
		$x = $args->int("x");
		$y = $args->int("y");
		$z = $args->int("z");
		$all = $world->getNearbyEntities(new AxisAlignedBB($x - $r, $y - $r, $z - $r, $x + $r, $y + $r, $z + $r));
		return ["count" => count($all), "entities" => array_map(self::entity(...), array_slice(array_values($all), 0, 200))];
	}

	private static function readLog(AiArguments $args, AiContext $context) : string{
		$file = Path::join($context->server->getDataPath(), "server.log");
		$handle = is_file($file) ? \fopen($file, "rb") : false;
		if($handle === false){
			throw new AiToolException("There is no server.log");
		}
		\fseek($handle, -min(1024 * 1024, (int) \filesize($file)), \SEEK_END);
		$lines = explode("\n", TextFormat::clean((string) \stream_get_contents($handle)));
		\fclose($handle);
		$search = strtolower($args->string("contains", "", 200));
		if($search !== ""){
			$lines = array_filter($lines, static fn(string $line) : bool => str_contains(strtolower($line), $search));
		}
		$text = implode("\n", array_slice(array_filter($lines, static fn(string $line) : bool => $line !== ""), -$args->int("lines", 60, 1, 300)));
		//IPv4, IPv6 and anything that looks like a key
		return (string) preg_replace(['/\b\d{1,3}(?:\.\d{1,3}){3}\b(?!\.\d)/', '/(?<![\w:])(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{0,4}|(?<![\w:])(?:[0-9a-f]{1,4}:){1,6}(?::[0-9a-f]{1,4}){1,6}(?![\w:])/i', '/\b[0-9a-f]{40,}\b/i'], ["<ip>", "<ip>", "<hidden>"], $text);
	}

	private static function structureFile(Server $server, string $name) : string{
		if(preg_match('/^[a-z0-9_\-]{1,64}(:[a-z0-9_\-]{1,64})?$/', $name) !== 1){
			throw new AiToolException("Structure names have only lower case letters, digits, _ and -");
		}
		return Path::join($server->getDataPath(), "structures", str_replace(":", "/", $name) . ".mcstructure");
	}

	/** @return array<string, mixed> */
	private static function listStructures(AiArguments $args, AiContext $context) : array{
		$dir = Path::join($context->server->getDataPath(), "structures");
		$names = [];
		foreach([...(\glob($dir . "/*.mcstructure") ?: []), ...(\glob($dir . "/*/*.mcstructure") ?: [])] as $file){
			$names[] = str_replace("/", ":", Path::makeRelative(\substr($file, 0, -12), $dir));
		}
		return ["structures" => array_slice($names, 0, 500)];
	}

	/** @return array<string, mixed> */
	private static function listChanges(AiArguments $args, AiContext $context) : array{
		$result = [];
		foreach(\array_reverse($context->getAi()->edits()) as $edit){
			$area = $edit->area();
			$result[] = ["change" => $edit->label, "world" => $edit->world->getFolderName(), "blocks" => $edit->count(), "seconds_ago" => $edit->age(), "area" => $area === null ? null : [$area->minX, $area->minY, $area->minZ, $area->maxX, $area->maxY, $area->maxZ]];
		}
		return ["changes" => $result];
	}

	/**
	 * Sets what a generator yields as [x, y, z, block, block entity], null = nothing this time.
	 *
	 * @param \Generator<int, array{int, int, int, Block, 4?: ?\pocketmine\nbt\tag\CompoundTag}|null, mixed, mixed> $blocks
	 * @return \Generator<mixed, mixed, mixed, string>
	 */
	private static function apply(AiContext $context, World $world, AiBox $box, \Generator $blocks) : \Generator{
		$edit = $context->edit($world);
		yield from $context->load($world, $box, true);
		$max = $context->maxBlocks();
		$n = 0;
		foreach($blocks as $entry){
			if($entry !== null){
				if($edit->count() >= $max){
					return "Stopped: the limit of $max blocks for one call is reached. Go on with another call or use undo.";
				}
				$edit->set($entry[0], $entry[1], $entry[2], $entry[3], $entry[4] ?? null);
			}
			if((++$n & 15) === 0){
				yield;
			}
		}
		return $edit->count() . " blocks changed";
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function setBlocks(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$list = [];
		$box = null;
		$entries = $args->list("blocks");
		if(count($entries) > 10000){
			throw new AiToolException("At most 10000 blocks in one call, use fill, shape or build_layers for more");
		}
		foreach($entries as $i => $entry){
			if(!is_array($entry)){
				throw new AiToolException("blocks[$i] must be an object");
			}
			$one = new AiArguments($entry);
			[$x, $y, $z] = [$one->int("x"), $one->int("y"), $one->int("z")];
			$list[] = [$x, $y, $z, AiBlocks::parse($one->string("block"))];
			$box = $box === null ? [$x, $y, $z, $x, $y, $z] : [min($box[0], $x), min($box[1], $y), min($box[2], $z), max($box[3], $x), max($box[4], $y), max($box[5], $z)];
		}
		if($box === null){
			return "Nothing to do";
		}
		$area = AiBox::of(...$box);
		$area->check($world, \PHP_INT_MAX);
		return yield from self::apply($context, $world, $area, (static function() use ($list) : \Generator{
			yield from $list;
		})());
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function fill(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$mode = $args->choice("mode", ["all", "keep", "outline", "walls", "hollow"], "all");
		$block = AiBlocks::parse($args->string("block"));
		$only = $args->has("only") ? AiBlocks::parse($args->string("only")) : null;
		$box = $args->box($world, $context->maxBlocks() * 4);
		$air = VanillaBlocks::AIR();
		return yield from self::apply($context, $world, $box, (static function() use ($world, $mode, $block, $only, $box, $air) : \Generator{
			for($y = $box->minY; $y <= $box->maxY; ++$y){
				for($x = $box->minX; $x <= $box->maxX; ++$x){
					for($z = $box->minZ; $z <= $box->maxZ; ++$z){
						$side = $x === $box->minX || $x === $box->maxX || $z === $box->minZ || $z === $box->maxZ;
						$shell = $side || $y === $box->minY || $y === $box->maxY;
						$target = $block;
						if(($mode === "walls" && !$side) || ($mode === "outline" && !$shell)){
							yield null;
							continue;
						}
						if($mode === "hollow" && !$shell){
							$target = $air;
						}
						if($mode === "keep" || $only !== null){
							$type = $world->getBlockAt($x, $y, $z, true, false)->getTypeId();
							if(($mode === "keep" && $type !== BlockTypeIds::AIR) || ($only !== null && $type !== $only->getTypeId())){
								yield null;
								continue;
							}
						}
						yield [$x, $y, $z, $target];
					}
				}
			}
		})());
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function shape(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$shape = $args->choice("shape", ["sphere", "dome", "cylinder", "cone", "pyramid", "line"]);
		$block = AiBlocks::parse($args->string("block"));
		$x = $args->int("x");
		$y = $args->int("y");
		$z = $args->int("z");
		$r = $args->int("radius", $shape === "line" ? 0 : null, 0, 64);
		$hollow = $args->bool("hollow", false);
		if($shape === "line"){
			$to = [$args->int("x2"), $args->int("y2"), $args->int("z2")];
			$box = AiBox::of(min($x, $to[0]) - $r, min($y, $to[1]) - $r, min($z, $to[2]) - $r, max($x, $to[0]) + $r, max($y, $to[1]) + $r, max($z, $to[2]) + $r);
			$box->check($world, \PHP_INT_MAX);
			$steps = max(abs($to[0] - $x), abs($to[1] - $y), abs($to[2] - $z), 1);
			if($steps * (2 * $r + 1) ** 2 > $context->maxBlocks() * 4){
				throw new AiToolException("The line is too big for one call");
			}
			return yield from self::apply($context, $world, $box, (static function() use ($x, $y, $z, $to, $steps, $r, $block) : \Generator{
				for($i = 0; $i <= $steps; ++$i){
					$px = (int) round($x + ($to[0] - $x) * $i / $steps);
					$py = (int) round($y + ($to[1] - $y) * $i / $steps);
					$pz = (int) round($z + ($to[2] - $z) * $i / $steps);
					for($dx = -$r; $dx <= $r; ++$dx){
						for($dy = -$r; $dy <= $r; ++$dy){
							for($dz = -$r; $dz <= $r; ++$dz){
								yield $dx * $dx + $dy * $dy + $dz * $dz <= ($r + 0.5) ** 2 ? [$px + $dx, $py + $dy, $pz + $dz, $block] : null;
							}
						}
					}
				}
			})());
		}
		$height = match($shape){
			"sphere" => 2 * $r + 1,
			"dome" => $r + 1,
			default => $args->int("height", $shape === "cylinder" ? 1 : $r + 1, 1, 384),
		};
		$bottom = $shape === "sphere" ? -$r : 0;
		//whether a block belongs to the form, relative to the centre
		$inside = static function(int $dx, int $dy, int $dz) use ($shape, $r, $height, $bottom) : bool{
			if($dy < $bottom || $dy >= $bottom + $height){
				return false;
			}
			if($shape === "sphere" || $shape === "dome"){
				return $dx * $dx + $dy * $dy + $dz * $dz <= ($r + 0.5) ** 2;
			}
			if($shape === "cylinder"){
				return $dx * $dx + $dz * $dz <= ($r + 0.5) ** 2;
			}
			$now = $height === 1 ? $r : $r * (1 - $dy / ($height - 1));
			return $shape === "cone" ? sqrt($dx * $dx + $dz * $dz) <= $now + 0.5 : max(abs($dx), abs($dz)) <= $now + 0.001;
		};
		$box = AiBox::of($x - $r, $y + $bottom, $z - $r, $x + $r, $y + $bottom + $height - 1, $z + $r);
		$box->check($world, $context->maxBlocks() * 8);
		return yield from self::apply($context, $world, $box, (static function() use ($x, $y, $z, $r, $bottom, $height, $hollow, $inside, $block) : \Generator{
			for($dy = $bottom; $dy < $bottom + $height; ++$dy){
				for($dx = -$r; $dx <= $r; ++$dx){
					for($dz = -$r; $dz <= $r; ++$dz){
						yield $inside($dx, $dy, $dz) && !($hollow &&
							$inside($dx - 1, $dy, $dz) && $inside($dx + 1, $dy, $dz) &&
							$inside($dx, $dy - 1, $dz) && $inside($dx, $dy + 1, $dz) &&
							$inside($dx, $dy, $dz - 1) && $inside($dx, $dy, $dz + 1)
						) ? [$x + $dx, $y + $dy, $z + $dz, $block] : null;
					}
				}
			}
		})());
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function buildLayers(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$x = $args->int("x");
		$y = $args->int("y");
		$z = $args->int("z");
		$palette = ["." => VanillaBlocks::AIR(), " " => null];
		foreach($args->map("palette") as $symbol => $name){
			$symbol = (string) $symbol;
			if(\mb_strlen($symbol) !== 1 || $symbol === " " || !is_string($name)){
				throw new AiToolException("The palette maps single characters (not the space) to block names");
			}
			$palette[$symbol] = AiBlocks::parse($name);
		}
		$grid = [];
		$width = $length = $total = 0;
		foreach($args->list("layers") as $dy => $layer){
			if(!is_array($layer)){
				throw new AiToolException("layers[$dy] must be a list of rows");
			}
			foreach(array_values($layer) as $dz => $row){
				if(!is_string($row)){
					throw new AiToolException("layers[$dy][$dz] must be a text");
				}
				$cells = $row === "" ? [] : mb_str_split($row);
				foreach($cells as $dx => $symbol){
					if(!\array_key_exists($symbol, $palette)){
						throw new AiToolException("\"$symbol\" in layers[$dy][$dz] is not in the palette");
					}
					if(++$total > $context->maxBlocks()){
						throw new AiToolException("More than " . $context->maxBlocks() . " blocks, split it into several calls");
					}
				}
				$grid[$dy][$dz] = $cells;
				$width = max($width, count($cells));
				$length = max($length, $dz + 1);
			}
		}
		if($width === 0){
			return "Nothing to do";
		}
		$box = AiBox::of($x, $y, $z, $x + $width - 1, $y + count($args->list("layers")) - 1, $z + $length - 1);
		$box->check($world, \PHP_INT_MAX);
		return yield from self::apply($context, $world, $box, (static function() use ($x, $y, $z, $grid, $palette) : \Generator{
			foreach($grid as $dy => $layer){
				foreach($layer as $dz => $cells){
					foreach($cells as $dx => $symbol){
						$block = $palette[$symbol];
						yield $block === null ? null : [$x + $dx, $y + $dy, $z + $dz, $block];
					}
				}
			}
		})());
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function copyArea(AiArguments $args, AiContext $context) : \Generator{
		$from = $args->world($context->server);
		$to = $args->has("to_world") ? (new AiArguments(["world" => $args->string("to_world")]))->world($context->server) : $from;
		$box = $args->box($from, $context->maxBlocks());
		$air = $args->bool("with_air", true);
		[$x, $y, $z] = [$args->int("x"), $args->int("y"), $args->int("z")];
		$target = AiBox::of($x, $y, $z, $x + $box->sizeX() - 1, $y + $box->sizeY() - 1, $z + $box->sizeZ() - 1);
		$target->check($to, \PHP_INT_MAX);
		$context->edit($to); //refuse before anything is read
		yield from $context->load($from, $box, false);
		//everything is read before anything is written: the areas may overlap
		$copy = [];
		for($bx = $box->minX; $bx <= $box->maxX; ++$bx){
			for($by = $box->minY; $by <= $box->maxY; ++$by){
				for($bz = $box->minZ; $bz <= $box->maxZ; ++$bz){
					$block = $from->getBlockAt($bx, $by, $bz, true, false);
					if($air || $block->getTypeId() !== BlockTypeIds::AIR){
						$copy[] = [$bx - $box->minX + $x, $by - $box->minY + $y, $bz - $box->minZ + $z, $block, $from->getTileAt($bx, $by, $bz)?->saveNBT()];
					}
				}
				yield;
			}
		}
		return yield from self::apply($context, $to, $target, (static function() use ($copy) : \Generator{
			yield from $copy;
		})());
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function setSign(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		[$x, $y, $z] = [$args->int("x"), $args->int("y"), $args->int("z")];
		$box = AiBox::of($x, $y, $z, $x, $y, $z);
		$box->check($world, 1);
		$lines = explode("\n", $args->string("text", null, 500));
		if(count($lines) > SignText::LINE_COUNT){
			throw new AiToolException("A sign has " . SignText::LINE_COUNT . " lines");
		}
		$edit = $context->edit($world);
		yield from $context->load($world, $box, false);
		$sign = $world->getBlockAt($x, $y, $z);
		if(!$sign instanceof BaseSign){
			throw new AiToolException("There is no sign at $x, $y, $z but " . AiBlocks::format($sign->getStateId()));
		}
		$sign = (clone $sign)->setFaceText(!$args->bool("back", false), new SignText($lines));
		$edit->set($x, $y, $z, $sign);
		return "Written";
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function saveStructure(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$name = $args->string("name");
		$file = self::structureFile($context->server, $name);
		$box = $args->box($world, self::MAX_SAVE);
		if($box->sizeX() > 64 || $box->sizeZ() > 64){
			throw new AiToolException("A structure is at most 64 x 384 x 64");
		}
		if(is_file($file)){
			throw new AiToolException("There is already a structure \"$name\", take another name");
		}
		yield from $context->load($world, $box, false);
		$min = new Vector3($box->minX, $box->minY, $box->minZ);
		$data = McStructure::capture($world, $min, new Vector3($box->maxX, $box->maxY, $box->maxZ), false, true)->write($min);
		$dir = \dirname($file);
		if((!\is_dir($dir) && !@\mkdir($dir, 0777, true)) || @\file_put_contents($file, $data) === false){
			throw new AiToolException("The file could not be written");
		}
		return "Saved as \"$name\"";
	}

	/** @return \Generator<mixed, mixed, mixed, string> */
	private static function loadStructure(AiArguments $args, AiContext $context) : \Generator{
		$world = $args->world($context->server);
		$name = $args->string("name");
		$file = self::structureFile($context->server, $name);
		if(!is_file($file)){
			throw new AiToolException("There is no structure \"$name\", see list_structures");
		}
		$degrees = $args->int("rotation", 0, 0, 270);
		if($degrees % 90 !== 0){
			throw new AiToolException("\"rotation\" must be 0, 90, 180 or 270");
		}
		$turns = intdiv($degrees, 90);
		$mirror = $args->choice("mirror", ["none", "x", "z", "xz"], "none");
		try{
			$structure = McStructure::read((string) file_get_contents($file));
		}catch(\Throwable $e){
			throw new AiToolException("The structure cannot be read: " . $e->getMessage());
		}
		[$sx, $sy, $sz] = $structure->rotatedSize($turns);
		[$x, $y, $z] = [$args->int("x"), $args->int("y"), $args->int("z")];
		$box = AiBox::of($x, $y, $z, $x + $sx - 1, $y + $sy - 1, $z + $sz - 1);
		$box->check($world, \PHP_INT_MAX);
		return yield from self::apply($context, $world, $box, (static function() use ($structure, $turns, $mirror, $x, $y, $z) : \Generator{
			foreach($structure->blocks($turns, $mirror) as [$dx, $dy, $dz, $block, $tile]){
				yield [$x + $dx, $y + $dy, $z + $dz, $block, $tile];
			}
		})());
	}

	private static function setWorld(AiArguments $args, AiContext $context) : string{
		$world = $args->world($context->server);
		$context->edit($world); //refuses protected worlds
		//check everything before changing anything
		$time = $args->has("time") ? $args->int("time", null, 0, 23999) : null;
		$stop = $args->has("stop_time") ? $args->bool("stop_time", false) : null;
		$weather = $args->has("weather") ? $args->choice("weather", ["clear", "rain", "thunder"]) : null;
		$spawn = null;
		if($args->has("spawn")){
			$at = new AiArguments($args->map("spawn"));
			$spawn = new Vector3($at->int("x"), $at->int("y", null, $world->getMinY(), $world->getMaxY() - 1), $at->int("z"));
		}
		$done = [];
		if($time !== null){
			$world->setTime($time);
			$done[] = "time $time";
		}
		if($stop !== null){
			$stop ? $world->stopTime() : $world->startTime();
			$done[] = $stop ? "time stands still" : "time goes on";
		}
		if($weather !== null){
			$world->getWeather()->set($weather !== "clear", $weather === "thunder");
			$done[] = "weather $weather";
		}
		if($spawn !== null){
			$world->setSpawnLocation($spawn);
			$done[] = sprintf("spawn %d %d %d", $spawn->x, $spawn->y, $spawn->z);
		}
		return $done === [] ? "Nothing to do" : $world->getFolderName() . ": " . implode(", ", $done);
	}

	/** @return array<string, mixed> */
	private static function runCommand(AiArguments $args, AiContext $context) : array{
		$command = \ltrim(\trim($args->string("command")), "/");
		if($command === "" || preg_match('/[\r\n]/', $command) === 1){
			throw new AiToolException("One command without line breaks");
		}
		$world = $args->world($context->server);
		$spawn = $world->getSpawnLocation();
		$sender = new AiCommandSender($context->server);
		$place = \pocketmine\command\utils\ExecuteContext::of($sender)->with(position: new Position($args->int("x", $spawn->getFloorX()), $args->int("y", $spawn->getFloorY()), $args->int("z", $spawn->getFloorZ()), $world));
		$found = $context->server->dispatchCommand($place, $command);
		return ["found" => $found, "answer" => $sender->getMessages()];
	}

	/** @return array<string, mixed> */
	private static function listCommands(AiArguments $args, AiContext $context) : array{
		$search = strtolower($args->string("contains", "", 100));
		$language = $context->server->getLanguage();
		$text = static fn(Translatable|string $value) : string => TextFormat::clean($value instanceof Translatable ? $language->translate($value) : $value);
		$result = [];
		foreach($context->server->getCommandMap()->getCommands() as $command){
			$line = $text($command->getUsage()) . " - " . $text($command->getDescription());
			if($search === "" || str_contains(strtolower($command->getName() . " " . $line), $search)){
				$result[$command->getName()] = $line;
			}
		}
		\ksort($result);
		return ["commands" => (object) $result];
	}

	private static function createWorld(AiArguments $args, AiContext $context) : string{
		$name = $args->string("name");
		if(preg_match('/^[A-Za-z0-9_\-]{1,48}$/', $name) !== 1){
			throw new AiToolException("World names have only letters, digits, _ and -");
		}
		$type = $args->choice("type", ["void", "flat", "vanilla", "vanilla_nether", "vanilla_end"]);
		$manager = $context->server->getWorldManager();
		$entry = GeneratorManager::getInstance()->getGenerator($type) ?? throw new AiToolException("This server has no generator \"$type\"");
		if($manager->isWorldGenerated($name) || \file_exists(Path::join($context->server->getDataPath(), "worlds", $name))){
			throw new AiToolException("There is already a world \"$name\"");
		}
		$seed = $args->int("seed", \mt_rand(), -2147483648, 2147483647);
		$spawn = $type === "void" ? new Vector3(0, 65, 0) : $entry->getSpawnPosition($seed);
		$options = WorldCreationOptions::create()->setGeneratorClass($entry->getGeneratorClass())->setSeed($seed);
		if($spawn !== null){
			$options->setSpawnPosition($spawn);
		}
		if(!$manager->generateWorld($name, $options)){
			throw new AiToolException("The world could not be created");
		}
		$world = $manager->getWorldByName($name);
		return "World \"$name\" is ready" . ($type === "void" ? ". It is empty: build something to stand on below 0, 65, 0" : "") .
			($world !== null && !$context->getAi()->mayChange($world) ? ". You may not build in it: the owner has to add it to ai-connection -> worlds" : "");
	}

	private static function loadWorld(AiArguments $args, AiContext $context) : string{
		$name = $args->string("name");
		if(preg_match('#^[^/\\\\\x00-\x1f]{1,64}$#', $name) !== 1 || str_contains($name, "..")){
			throw new AiToolException("This is not a world name");
		}
		$manager = $context->server->getWorldManager();
		if($manager->isWorldLoaded($name)){
			return "World \"$name\" is already loaded";
		}
		if(!$manager->isWorldGenerated($name) || !$manager->loadWorld($name)){
			throw new AiToolException("World \"$name\" could not be loaded");
		}
		return "World \"$name\" is loaded";
	}
}
