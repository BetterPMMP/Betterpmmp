<?php

/*
 * BetterPMMP - vanilla command.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\block\tile\Container;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\LootTables;
use function array_slice;
use function array_values;
use function count;
use function mt_rand;
use function strrpos;
use function strtolower;
use function substr;

/**
 * /loot spawn <x> <y> <z> | give <players> | insert <x> <y> <z>
 *       loot <table> | kill <entity> | mine <x> <y> <z> [tool|mainhand]
 */
final class LootCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("loot", "Drops loot from a loot table, a mob or a block.", "/loot <spawn <x y z>|give <players: target>|insert <x y z>> <loot <table>|kill <entity: target>|mine <x y z> [tool|mainhand]>");
		$this->setPermission(DefaultPermissionNames::COMMAND_LOOT);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$to = strtolower($args[0] ?? "");
		$skip = match($to){
			"spawn", "insert" => 4,
			"give" => 2,
			default => throw new InvalidCommandSyntaxException()
		};
		$source = array_slice($args, $skip);
		if(count($source) < 2){
			throw new InvalidCommandSyntaxException();
		}
		$items = $this->loot($sender, $source);
		if($items === null){
			return true;
		}
		$given = 0;
		foreach($items as $item){
			$given += $item->getCount();
		}

		if($to === "give"){
			$players = TargetSelector::selectPlayers($sender, $args[1]);
			if(count($players) === 0){
				return $this->error($sender, "No targets matched selector");
			}
			foreach($players as $player){
				foreach($items as $item){
					foreach($player->getInventory()->addItem(clone $item) as $left){
						$player->getWorld()->dropItem($player->getPosition(), $left);
					}
				}
			}
			$sender->sendMessage("Gave $given item(s) to " . count($players) . " player(s)");
			return true;
		}
		$origin = $this->senderPosition($sender);
		$world = $origin->getWorld();
		$pos = $this->parsePosition($sender, $args, 1, $origin);
		$x = $pos->getFloorX();
		$z = $pos->getFloorZ();
		if(!$world->isInWorld($x, $pos->getFloorY(), $z) || !$this->loadArea($world, $x, $z, $x, $z)){
			return $this->error($sender, "Cannot place loot outside of the world");
		}
		if($to === "spawn"){
			foreach($items as $item){
				$world->dropItem($pos, $item);
			}
			$sender->sendMessage("Dropped $given item(s)");
			return true;
		}
		$tile = $world->getTile($pos->floor());
		if(!$tile instanceof Container){
			return $this->error($sender, "Block at position is not a container");
		}
		$tile->getInventory()->addItem(...$items);
		$sender->sendMessage("Inserted $given item(s)");
		return true;
	}

	/**
	 * @param string[] $source
	 * @phpstan-param list<string> $source
	 *
	 * @return Item[]|null null: the sender was told what is wrong
	 */
	private function loot(CommandSender $sender, array $source) : ?array{
		switch(strtolower($source[0])){
			case "loot":
				//Mojang writes the folder too: "chests/simple_dungeon"
				$slash = strrpos($source[1], "/");
				$table = strtolower($slash === false ? $source[1] : substr($source[1], $slash + 1));
				if(!LootTables::has($table)){
					$this->error($sender, "Loot table '" . $source[1] . "' not found");
					return null;
				}
				return array_values(LootTables::roll($table, new Random(mt_rand())));
			case "kill":
				$targets = TargetSelector::select($sender, $source[1]);
				if(count($targets) !== 1 || !$targets[0] instanceof Living || $targets[0] instanceof Player){
					$this->error($sender, "Select exactly one mob");
					return null;
				}
				return array_values($targets[0]->getDrops());
			case "mine":
				$origin = $this->senderPosition($sender);
				$pos = $this->parsePosition($sender, $source, 1, $origin)->floor();
				$x = (int) $pos->x;
				$z = (int) $pos->z;
				$world = $origin->getWorld();
				if(!$world->isInWorld($x, (int) $pos->y, $z) || !$this->loadArea($world, $x, $z, $x, $z)){
					$this->error($sender, "Cannot access blocks outside of the world");
					return null;
				}
				$tool = strtolower($source[4] ?? "");
				$item = $tool === "mainhand" ? ($sender instanceof Player ? $sender->getInventory()->getItemInHand() : VanillaItems::AIR()) : ($tool === "" ? VanillaItems::AIR() : StringToItemParser::getInstance()->parse($tool));
				if($item === null){
					$this->error($sender, "There is no such item with name $tool");
					return null;
				}
				return array_values($world->getBlock($pos)->getDrops($item));
			default:
				throw new InvalidCommandSyntaxException();
		}
	}
}
