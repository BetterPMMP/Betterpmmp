<?php

/*
 * BetterPMMP - /place
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\BlockWriter;
use pocketmine\world\generator\vanilla\FeatureCatalog;
use pocketmine\world\generator\vanilla\structure\JigsawStructure;
use pocketmine\world\generator\vanilla\structure\StructureStart;
use pocketmine\world\generator\vanilla\structure\VanillaTemplates;
use pocketmine\world\Position;
use pocketmine\world\StructurePlacer;
use pocketmine\world\World;
use function array_keys;
use function count;
use function ctype_digit;
use function implode;
use function mt_rand;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * Puts structures and features into the world. The game only knows trail ruins and trial chambers as structures;
 * here all structures of the world generators can be placed.
 */
final class PlaceCommand extends WorldEditingCommand{

	private const VILLAGES = [
		"village_plains" => BiomeIds::PLAINS, "village_desert" => BiomeIds::DESERT, "village_savanna" => BiomeIds::SAVANNA,
		"village_snowy" => BiomeIds::ICE_PLAINS, "village_taiga" => BiomeIds::TAIGA,
	];

	public function __construct(){
		parent::__construct("place", "Places a structure, jigsaw, feature or feature rule in the world.",
			"/place structure <structure> [x y z] [ignoreStartHeight] [keepJigsaws] [includeEntities] [liquidSettings] | /place jigsaw <pool> <target> <maxDepth> [x y z] [keepJigsaws] [includeEntities] [liquidSettings] | /place <feature|featurerule> <name> [x y z]");
		$this->setPermission(DefaultPermissionNames::COMMAND_PLACE);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 2){
			throw new InvalidCommandSyntaxException();
		}
		return match(strtolower($args[0])){
			"structure" => $this->structure($sender, $args),
			"jigsaw" => $this->jigsaw($sender, $args),
			"feature" => $this->feature($sender, $args, FeatureCatalog::get(strtolower($args[1])), FeatureCatalog::names()),
			"featurerule" => $this->feature($sender, $args, FeatureCatalog::rule(strtolower($args[1])), FeatureCatalog::ruleNames()),
			default => throw new InvalidCommandSyntaxException(),
		};
	}

	/** @param string[] $args */
	private function structure(CommandSender $sender, array $args) : bool{
		$name = self::plain($args[1]);
		$at = $this->target($sender, $args, 2);
		if(self::flag($args[5] ?? null, false)){
			return $this->error($sender, "ignoreStartHeight is not supported: structures choose their height themselves");
		}
		$this->checkOptions($args, 6);
		$world = $at->getWorld();
		$structures = StructurePlacer::structures($world);
		$structure = $structures[LocateCommand::structureName($name)] ?? null;
		if($structure === null){
			return $this->error($sender, "Unknown structure: " . $args[1] . " (" . implode(", ", array_keys($structures)) . ")");
		}
		$start = $structure->buildForced(StructurePlacer::context($world, self::VILLAGES[$name] ?? null), $at->getFloorX() >> 4, $at->getFloorZ() >> 4, new Random(mt_rand()));
		if($start === null){
			return $this->error($sender, "The structure $name could not be laid out here");
		}
		return $this->start($sender, $world, $start, "the structure $name", self::flag($args[7] ?? null, true));
	}

	/** @param string[] $args */
	private function jigsaw(CommandSender $sender, array $args) : bool{
		if(count($args) < 4 || !ctype_digit($args[3]) || (int) $args[3] < 1 || (int) $args[3] > 20){
			throw new InvalidCommandSyntaxException();
		}
		$pool = self::plain($args[1]);
		$at = $this->target($sender, $args, 4);
		$this->checkOptions($args, 7);
		if(!VanillaTemplates::available()){
			return $this->error($sender, "The template pools of the game are not available on this server (betterpmmp.yml: structures.vanilla-templates)");
		}
		if(VanillaTemplates::pool($pool) === null){
			return $this->error($sender, "Unknown template pool: " . $args[1]);
		}
		$world = $at->getWorld();
		$start = JigsawStructure::fromPool(StructurePlacer::context($world), $pool, self::plain($args[2]), (int) $args[3], $at->getFloorX(), $at->getFloorY(), $at->getFloorZ(), new Random(mt_rand()));
		if($start === null){
			return $this->error($sender, "The pool $pool has nothing to place");
		}
		return $this->start($sender, $world, $start, "the jigsaw $pool", self::flag($args[8] ?? null, true));
	}

	private function start(CommandSender $sender, World $world, StructureStart $start, string $name, bool $entities) : bool{
		if(!StructurePlacer::build($world, $start, $name, $entities, $sender)){
			return $this->error($sender, "Too many structures are being placed at the moment");
		}
		$sender->sendMessage("Placing $name from $start->minX $start->minY $start->minZ to $start->maxX $start->maxY $start->maxZ ...");
		return true;
	}

	/**
	 * @param string[] $args
	 * @param list<string> $names
	 * @phpstan-param (\Closure(BlockWriter, int, int, int, Random) : bool)|null $feature
	 */
	private function feature(CommandSender $sender, array $args, ?\Closure $feature, array $names) : bool{
		if($feature === null){
			return $this->error($sender, "Unknown feature: " . $args[1] . " (" . implode(", ", $names) . ")");
		}
		$at = $this->target($sender, $args, 2);
		[$x, $y, $z] = [$at->getFloorX(), $at->getFloorY() - 1, $at->getFloorZ()];
		$placed = StructurePlacer::feature($at->getWorld(), $x, $y, $z, static fn(BlockWriter $w, Random $r) : bool => $feature($w, $x, $y, $z, $r));
		if($placed !== true){
			return $this->error($sender, $placed === null ? "Cannot place features outside of the loaded world" : "Failed to place " . $args[1] . " here");
		}
		$sender->sendMessage("Placed " . $args[1] . " at $x " . ($y + 1) . " $z");
		return true;
	}

	/**
	 * The position in the arguments, or else where the sender is.
	 * @param string[] $args
	 */
	private function target(CommandSender $sender, array $args, int $offset) : Position{
		$base = $this->senderPosition($sender);
		return isset($args[$offset]) ? Position::fromObject($this->parsePosition($sender, $args, $offset, $base), $base->getWorld()) : $base;
	}

	/**
	 * [keepJigsaws] [includeEntities] [liquidSettings]: only the usual values of the first and the last are possible.
	 * @param string[] $args
	 */
	private function checkOptions(array $args, int $offset) : void{
		if(self::flag($args[$offset] ?? null, false) || strtolower($args[$offset + 2] ?? "apply_waterlogging") !== "apply_waterlogging" || isset($args[$offset + 3])){
			throw new InvalidCommandSyntaxException();
		}
		self::flag($args[$offset + 1] ?? null, true);
	}

	private static function flag(?string $value, bool $default) : bool{
		return match(strtolower($value ?? "")){
			"" => $default,
			"true" => true,
			"false" => false,
			default => throw new InvalidCommandSyntaxException(),
		};
	}

	private static function plain(string $name) : string{
		$name = strtolower($name);
		return str_starts_with($name, "minecraft:") ? substr($name, 10) : $name;
	}
}
