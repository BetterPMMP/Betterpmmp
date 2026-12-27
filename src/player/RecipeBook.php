<?php

/*
 * BetterPMMP - the recipes a player has unlocked.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\player;

use pocketmine\crafting\RecipeUnlocks;
use pocketmine\entity\ai\MobBehaviours;
use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\JavaBridge;
use pocketmine\network\mcpe\protocol\types\recipe\RecipeUnlockingContext;
use pocketmine\network\mcpe\protocol\UnlockedRecipesPacket;
use pocketmine\world\GameRules;
use function array_keys;
use function count;

/**
 * Recipes unlock when the player gets one of their unlock items, like in vanilla. The game rule recipesUnlock
 * decides whether the recipe book hides locked recipes, doLimitedCrafting whether they can be crafted at all.
 */
final class RecipeBook{
	private const TAG_RECIPES = "BetterPMMPRecipes";
	private const MANY_ITEMS = 10;

	/** @var array<string, true> */
	private array $unlocked = [];
	/** @var array<int, true> item state IDs already looked at since the player joined */
	private array $seen = [];
	private bool $sent = false;

	public function __construct(private readonly Player $player){}

	private function unlocks() : RecipeUnlocks{
		return $this->player->getServer()->getCraftingManager()->getUnlocks();
	}

	/** @internal */
	public function load(CompoundTag $nbt) : void{
		$list = $nbt->getTag(self::TAG_RECIPES);
		if($list instanceof ListTag){
			foreach($list as $tag){
				if($tag instanceof StringTag){
					$this->unlocked[$tag->getValue()] = true;
				}
			}
		}
	}

	/** @internal */
	public function save(CompoundTag $nbt) : void{
		$list = [];
		foreach($this->unlocked as $name => $_){
			$list[] = new StringTag((string) $name);
		}
		$nbt->setTag(self::TAG_RECIPES, new ListTag($list));
	}

	public function has(string $name) : bool{
		$index = $this->unlocks()->getIndex($name);
		return $index !== null && $this->hasIndex($index);
	}

	public function hasIndex(int $index) : bool{
		$unlocks = $this->unlocks();
		return !$unlocks->isLockable($index) || isset($this->unlocked[$unlocks->getName($index) ?? ""]);
	}

	/** @return string[] */
	public function getUnlocked() : array{ return array_keys($this->unlocked); }

	/**
	 * @param string[] $names full recipe names, see RecipeUnlocks
	 * @return int how many of them were new
	 */
	public function unlock(array $names) : int{
		$new = [];
		$unlocks = $this->unlocks();
		foreach($names as $name){
			$index = $unlocks->getIndex($name);
			if($index !== null && !isset($this->unlocked[$name]) && $unlocks->isLockable($index)){
				$this->unlocked[$name] = true;
				$new[] = $name;
			}
		}
		if(count($new) > 0){
			$this->send(UnlockedRecipesPacket::TYPE_NEWLY_UNLOCKED, $new);
		}
		return count($new);
	}

	/**
	 * @param string[] $names
	 * @return int how many of them were unlocked before
	 */
	public function lock(array $names) : int{
		$gone = [];
		foreach($names as $name){
			if(isset($this->unlocked[$name])){
				unset($this->unlocked[$name]);
				$gone[] = $name;
			}
		}
		if(count($gone) > 0){
			$this->send(UnlockedRecipesPacket::TYPE_REMOVE, $gone);
		}
		return count($gone);
	}

	/** @internal */
	public function onItem(Item $item) : void{
		if($item->isNull()){
			return;
		}
		$id = $item->getStateId();
		if(!isset($this->seen[$id])){
			$this->seen[$id] = true;
			$this->unlock($this->unlocks()->getUnlockedBy($item));
		}
	}

	/** @internal once a second: unlocks that depend on what the player does, not on an item */
	public function tick() : void{
		$unlocks = $this->unlocks();
		if(MobBehaviours::isInWater($this->player)){
			$this->unlock($unlocks->getUnlockedByContext(RecipeUnlockingContext::PLAYER_IN_WATER));
		}
		if(count($this->player->getInventory()->getContents()) >= self::MANY_ITEMS){
			$this->unlock($unlocks->getUnlockedByContext(RecipeUnlockingContext::PLAYER_HAS_MANY_ITEMS));
		}
	}

	/** @internal sends everything unlocked so far; the client got the recipes just before */
	public function sendAll() : void{
		foreach($this->player->getInventory()->getContents() as $item){
			$this->onItem($item);
		}
		$this->sent = true;
		$this->send(UnlockedRecipesPacket::TYPE_INITIALLY_UNLOCKED, array_keys($this->unlocked));
	}

	/** @internal after a world change or when the game rule was switched on */
	public function resend() : void{
		$this->send(UnlockedRecipesPacket::TYPE_INITIALLY_UNLOCKED, array_keys($this->unlocked));
	}

	/** @param string[] $names */
	private function send(int $type, array $names) : void{
		//Java players get no recipe book from the bridge
		if($this->sent && GameRules::bool($this->player->getWorld(), "recipesunlock") && !JavaBridge::isJavaPlayer($this->player)){
			$this->player->getNetworkSession()->sendDataPacket(UnlockedRecipesPacket::create($type, $names));
		}
	}
}
