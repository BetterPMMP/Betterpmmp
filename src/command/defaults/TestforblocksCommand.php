<?php

/*
 * BetterPMMP - vanilla command.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\block\BlockTypeIds;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function max;
use function min;
use function strtolower;

/** /testforblocks <begin> <end> <destination> [all|masked] */
final class TestforblocksCommand extends WorldEditingCommand{
	private const MAX_BLOCKS = 524288;

	public function __construct(){
		parent::__construct("testforblocks", "Tests whether the blocks in two regions match.", "/testforblocks <begin: x y z> <end: x y z> <destination: x y z> [all|masked]");
		$this->setPermission(DefaultPermissionNames::COMMAND_TESTFORBLOCKS);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 9){
			throw new InvalidCommandSyntaxException();
		}
		$mode = strtolower($args[9] ?? "all");
		if($mode !== "all" && $mode !== "masked"){
			throw new InvalidCommandSyntaxException();
		}
		$origin = $this->senderPosition($sender);
		$world = $origin->getWorld();
		$a = $this->parsePosition($sender, $args, 0, $origin)->floor();
		$b = $this->parsePosition($sender, $args, 3, $origin)->floor();
		$d = $this->parsePosition($sender, $args, 6, $origin)->floor();
		$minX = (int) min($a->x, $b->x);
		$minY = (int) min($a->y, $b->y);
		$minZ = (int) min($a->z, $b->z);
		$maxX = (int) max($a->x, $b->x);
		$maxY = (int) max($a->y, $b->y);
		$maxZ = (int) max($a->z, $b->z);
		$volume = ($maxX - $minX + 1) * ($maxY - $minY + 1) * ($maxZ - $minZ + 1);
		if($volume > self::MAX_BLOCKS){
			return $this->error($sender, "Too many blocks in the specified area ($volume > " . self::MAX_BLOCKS . ")");
		}
		$dx = (int) $d->x - $minX;
		$dy = (int) $d->y - $minY;
		$dz = (int) $d->z - $minZ;
		foreach([[0, 0, 0], [$dx, $dy, $dz]] as [$ox, $oy, $oz]){
			if(!$world->isInWorld($minX + $ox, $minY + $oy, $minZ + $oz) || !$world->isInWorld($maxX + $ox, $maxY + $oy, $maxZ + $oz) || !$this->loadArea($world, $minX + $ox, $minZ + $oz, $maxX + $ox, $maxZ + $oz)){
				return $this->error($sender, "Cannot access blocks outside of the world");
			}
		}
		$count = 0;
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				for($y = $minY; $y <= $maxY; ++$y){
					$block = $world->getBlockAt($x, $y, $z, addToCache: false);
					if($mode === "masked" && $block->getTypeId() === BlockTypeIds::AIR){
						continue;
					}
					if($block->getStateId() !== $world->getBlockAt($x + $dx, $y + $dy, $z + $dz, addToCache: false)->getStateId()){
						return $this->error($sender, "Source and destination are not identical");
					}
					++$count;
				}
			}
		}
		$sender->sendMessage("$count blocks compared");
		return true;
	}
}
