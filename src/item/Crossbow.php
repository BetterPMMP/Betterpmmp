<?php

/*
 * BetterPMMP - crossbow.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item;

use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\item\enchantment\ExtraEnchantments;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\sound\VanillaSound;
use function cos;
use function deg2rad;
use function intdiv;
use function max;
use function mt_rand;
use function sin;

/**
 * Vanilla crossbow: hold use to load (1.25 s, Quick Charge -0.25 s per
 * level), the loaded arrow is kept in the item ("chargedItem", so the client
 * shows the loaded crossbow), the next use fires it at 3.15 blocks per tick.
 * Multishot fires three arrows (±10°) for one, loading takes the ammo.
 */
class Crossbow extends SimpleDurableItem implements Releasable{

	public const TAG_CHARGED = "chargedItem";
	private const SPEED = 3.15;
	/** the client counts the draw itself; its "loaded" may arrive a few ticks early when the start was delayed */
	private const LATENCY_TOLERANCE = 3;

	private bool $justFired = false;

	public function getChargeTicks() : int{
		return max(0, 25 - 5 * $this->getEnchantmentLevel(ExtraEnchantments::get("quick_charge")));
	}

	public function isCharged() : bool{
		return $this->getNamedTag()->getTag(self::TAG_CHARGED) instanceof CompoundTag;
	}

	/** Loads the crossbow directly (mobs charge their own). */
	public function load(Item $projectile) : void{
		$this->setCharged((clone $projectile)->setCount(1));
	}

	private function setCharged(?Item $projectile) : void{
		$tag = $this->getNamedTag();
		if($projectile === null){
			$tag->removeTag(self::TAG_CHARGED);
		}else{
			$tag->setTag(self::TAG_CHARGED, $projectile->nbtSerialize());
		}
		$this->setNamedTag($tag);
	}

	public function canStartUsingItem(Player $player) : bool{
		if($this->justFired){
			$this->justFired = false;
			return false;
		}
		if($this->isCharged()){
			return false;
		}
		return !$player->hasFiniteResources() || $player->getOffHandInventory()->getItem(0) instanceof FireworkRocket || Arrow::findAmmo($player) !== null;
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		$this->justFired = false;
		if($this->isCharged()){
			$this->fire($player);
			$this->justFired = true;
			return ItemUseResult::SUCCESS;
		}
		if($this->canStartUsingItem($player)){
			$quick = $this->getEnchantmentLevel(ExtraEnchantments::get("quick_charge")) > 0;
			$player->getWorld()->addSound($player->getPosition(), new VanillaSound($quick ? LevelSoundEvent::CROSSBOW_QUICK_CHARGE_START : LevelSoundEvent::CROSSBOW_LOADING_START));
		}
		return ItemUseResult::NONE;
	}

	public function onReleaseUsing(Player $player, array &$returnedItems) : ItemUseResult{
		if($this->isCharged() || $player->getItemUseDuration() < $this->getChargeTicks() - self::LATENCY_TOLERANCE){
			return ItemUseResult::FAIL;
		}
		$arrow = VanillaItems::ARROW();
		// vanilla: a firework rocket in the off hand is loaded instead of an arrow
		$offHand = $player->getOffHandInventory()->getItem(0);
		if($offHand instanceof FireworkRocket){
			$rocket = (clone $offHand)->setCount(1);
			if($player->hasFiniteResources()){
				$offHand->pop();
				$player->getOffHandInventory()->setItem(0, $offHand);
			}
			$this->setCharged($rocket);
			$player->getWorld()->addSound($player->getPosition(), new VanillaSound(LevelSoundEvent::CROSSBOW_LOADING_END));
			return ItemUseResult::SUCCESS;
		}
		//BetterPMMP: any arrow (also tipped ones), off hand first, then the inventory in slot order
		$ammo = Arrow::findAmmo($player);
		if($ammo !== null){
			$stack = $ammo[0]->getItem($ammo[1]);
			$arrow = (clone $stack)->setCount(1);
			if($player->hasFiniteResources()){
				$stack->pop();
				$ammo[0]->setItem($ammo[1], $stack);
			}
		}elseif($player->hasFiniteResources()){
			return ItemUseResult::FAIL;
		}
		$this->setCharged($arrow);
		$quick = $this->getEnchantmentLevel(ExtraEnchantments::get("quick_charge")) > 0;
		$player->getWorld()->addSound($player->getPosition(), new VanillaSound($quick ? LevelSoundEvent::CROSSBOW_QUICK_CHARGE_END : LevelSoundEvent::CROSSBOW_LOADING_END));
		return ItemUseResult::SUCCESS;
	}

	/** The clicking of the string half way through the draw, heard by everyone nearby. */
	public function tickLoading(Player $player) : void{
		if(!$this->isCharged() && $player->getItemUseDuration() === max(1, intdiv($this->getChargeTicks(), 2))){
			$quick = $this->getEnchantmentLevel(ExtraEnchantments::get("quick_charge")) > 0;
			$player->getWorld()->addSound($player->getPosition(), new VanillaSound($quick ? LevelSoundEvent::CROSSBOW_QUICK_CHARGE_MIDDLE : LevelSoundEvent::CROSSBOW_LOADING_MIDDLE));
		}
	}

	private function chargedItem() : ?Item{
		$tag = $this->getNamedTag()->getCompoundTag(self::TAG_CHARGED);
		if($tag === null){
			return null;
		}
		try{
			return Item::nbtDeserialize($tag);
		}catch(\Exception){
			return null;
		}
	}

	private function fire(Player $player) : void{
		$projectile = $this->chargedItem();
		$this->setCharged(null);
		$piercing = $this->getEnchantmentLevel(ExtraEnchantments::get("piercing"));
		$multishot = $this->getEnchantmentLevel(ExtraEnchantments::get("multishot")) > 0;
		foreach($multishot ? [0.0, -10.0, 10.0] : [0.0] as $index => $offset){
			$location = $player->getLocation();
			$yaw = $location->yaw + $offset;
			$pitch = $location->pitch;
			$y = -sin(deg2rad($pitch));
			$xz = cos(deg2rad($pitch));
			$direction = new Vector3(-$xz * sin(deg2rad($yaw)), $y, $xz * cos(deg2rad($yaw)));
			$location = Location::fromObject($player->getEyePos(), $player->getWorld(), ($yaw > 180 ? 360 : 0) - $yaw, -$pitch);
			if($projectile instanceof FireworkRocket){
				$entity = new \pocketmine\entity\object\CrossbowFirework($location, ($projectile->getFlightTimeMultiplier() + 1) * 10 + mt_rand(0, 12), $projectile->getExplosions());
				$entity->setOwningEntity($player);
				$entity->setMotion($direction->multiply(1.6));
			}else{
				$entity = new ArrowEntity($location, $player, false);
				if($projectile instanceof Arrow){
					$entity->setTippedArrow($projectile);
				}
				$entity->setMotion($direction->multiply(self::SPEED));
				$entity->setPiercing($piercing);
				if($index > 0 || !$player->hasFiniteResources() || $piercing > 0){
					$entity->setPickupMode(ArrowEntity::PICKUP_CREATIVE);
				}
			}
			$ev = new ProjectileLaunchEvent($entity);
			$ev->call();
			if($ev->isCancelled()){
				$entity->flagForDespawn();
				continue;
			}
			$entity->spawnToAll();
		}
		$player->getWorld()->addSound($player->getPosition(), new VanillaSound(LevelSoundEvent::CROSSBOW_SHOOT));
		if($player->hasFiniteResources()){
			$this->applyDamage(($multishot ? 3 : 1) * ($projectile instanceof FireworkRocket ? 3 : 1));
		}
	}
}
