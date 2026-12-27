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
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Living;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Inventory;
use pocketmine\item\Durable;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\permission\DefaultPermissionNames;
use function array_slice;
use function count;
use function is_numeric;
use function max;
use function min;
use function strtolower;

/**
 * /replaceitem block <x> <y> <z> slot.container <slot> [destroy|keep] <item> [amount] [data]
 * /replaceitem entity <target> <slotType> <slot> [destroy|keep] <item> [amount] [data]
 */
final class ReplaceitemCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("replaceitem", "Replaces items in inventories.", "/replaceitem <block <position: x y z>|entity <target>> <slotType> <slotId: int> [destroy|keep] <itemName> [amount: int] [data: int]");
		$this->setPermission(DefaultPermissionNames::COMMAND_REPLACEITEM);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$kind = strtolower($args[0] ?? "");
		$skip = $kind === "block" ? 4 : 2;
		if(($kind !== "block" && $kind !== "entity") || count($args) < $skip + 3){
			throw new InvalidCommandSyntaxException();
		}
		$slotType = strtolower($args[$skip]);
		if(!is_numeric($args[$skip + 1])){
			throw new InvalidCommandSyntaxException();
		}
		$slot = (int) $args[$skip + 1];
		$rest = array_slice($args, $skip + 2);
		$mode = strtolower($rest[0]);
		if($mode === "destroy" || $mode === "keep"){
			$rest = array_slice($rest, 1);
		}else{
			$mode = "destroy";
		}
		if(count($rest) < 1){
			throw new InvalidCommandSyntaxException();
		}
		$name = strtolower($rest[0]);
		$item = $name === "air" || $name === "minecraft:air" ? VanillaItems::AIR() : StringToItemParser::getInstance()->parse($name);
		if($item === null){
			return $this->error($sender, "There is no such item with name " . $rest[0]);
		}
		if(!$item->isNull()){
			$item->setCount(max(1, min($item->getMaxStackSize(), (int) ($rest[1] ?? 1))));
			if($item instanceof Durable && isset($rest[2])){
				$item->setDamage(max(0, min($item->getMaxDurability() - 1, (int) $rest[2])));
			}
		}

		if($kind === "block"){
			$origin = $this->senderPosition($sender);
			$pos = $this->parsePosition($sender, $args, 1, $origin)->floor();
			$world = $origin->getWorld();
			$x = (int) $pos->x;
			$z = (int) $pos->z;
			$tile = $world->isInWorld($x, (int) $pos->y, $z) && $this->loadArea($world, $x, $z, $x, $z) ? $world->getTile($pos) : null;
			if($slotType !== "slot.container" || !$tile instanceof Container){
				return $this->error($sender, "Block at position is not a container");
			}
			return $this->put($sender, $tile->getInventory(), $slot, $item, $mode);
		}
		$targets = TargetSelector::select($sender, $args[1]);
		if(count($targets) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($targets as $target){
			$place = self::entitySlot($target, $slotType, $slot);
			if($place === null){
				$this->error($sender, "Could not replace slot $slotType, slot $slot");
				continue;
			}
			$this->put($sender, $place[0], $place[1], $item, $mode);
		}
		return true;
	}

	/** @return array{Inventory, int}|null */
	private static function entitySlot(Entity $entity, string $type, int $slot) : ?array{
		if($entity instanceof Living){
			$armor = match($type){
				"slot.armor.head" => ArmorInventory::SLOT_HEAD,
				"slot.armor.chest" => ArmorInventory::SLOT_CHEST,
				"slot.armor.legs" => ArmorInventory::SLOT_LEGS,
				"slot.armor.feet" => ArmorInventory::SLOT_FEET,
				default => null
			};
			if($armor !== null){
				return [$entity->getArmorInventory(), $armor];
			}
		}
		if(!$entity instanceof Human){
			return null;
		}
		return match($type){
			"slot.weapon.mainhand" => [$entity->getInventory(), $entity->getInventory()->getHeldItemIndex()],
			"slot.weapon.offhand" => [$entity->getOffHandInventory(), 0],
			"slot.hotbar" => $slot >= 0 && $slot < 9 ? [$entity->getInventory(), $slot] : null,
			"slot.inventory" => $slot >= 0 && $slot < 27 ? [$entity->getInventory(), $slot + 9] : null,
			"slot.enderchest" => $slot >= 0 && $slot < 27 ? [$entity->getEnderInventory(), $slot] : null,
			default => null
		};
	}

	private function put(CommandSender $sender, Inventory $inventory, int $slot, Item $item, string $mode) : bool{
		if(!$inventory->slotExists($slot)){
			return $this->error($sender, "Could not replace slot $slot: it does not exist");
		}
		if($mode === "keep" && !$inventory->isSlotEmpty($slot)){
			return $this->error($sender, "Slot $slot is not empty");
		}
		$inventory->setItem($slot, clone $item);
		$sender->sendMessage("Replaced slot $slot with " . $item->getCount() . " * " . $item->getName());
		return true;
	}
}
