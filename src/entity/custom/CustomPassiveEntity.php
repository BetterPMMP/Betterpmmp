<?php

/*
 * BetterPMMP - a custom entity on the ground that wanders and flees (behaviour: passive), can be bred and tamed.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\BreedableAnimal;
use pocketmine\entity\GenericAnimalMob;
use pocketmine\entity\Location;
use pocketmine\entity\TameablePet;
use pocketmine\entity\TameableTrait;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\player\Player;
use function max;
use function min;

class CustomPassiveEntity extends GenericAnimalMob implements CustomEntity, TameablePet{
	use TameableTrait;
	use CustomEntityTrait {
		initEntity as private initCustomEntity;
		saveNBT as private saveCustomEntity;
		syncNetworkData as private syncCustomEntity;
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$this->initCustomEntity($nbt);
		if($this->type->taming !== null){
			$this->initTameable($nbt);
			if($this->isTamed()){
				//a tamed one may have more health than a wild one
				$this->setHealth(max(0.0, min($nbt->getFloat("Health", $this->getMaxHealth()), $this->getMaxHealth())));
			}
		}
	}

	public function saveNBT() : CompoundTag{
		return $this->type->taming !== null ? $this->saveTameable($this->saveCustomEntity()) : $this->saveCustomEntity();
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		$this->syncCustomEntity($properties);
		$this->syncTameable($properties);
	}

	public function setBaby(bool $baby) : void{
		parent::setBaby($baby);
		$this->applyScale();
	}

	/** Like vanilla animals, those that players breed stay; the others come and go with the "spawn" setting. */
	protected function isPersistentKind() : bool{
		return $this->type->breedingItems !== [];
	}

	/** @return list<\pocketmine\item\Item> */
	protected function getBreedingFoods() : array{
		return $this->type->parseItems($this->type->breedingItems);
	}

	protected function isMate(BreedableAnimal $other) : bool{
		return $other instanceof self && $other->type === $this->type;
	}

	protected function createChild(Location $location) : static{
		return new static($location, null, $this->type);
	}

	protected function getTamingItems() : array{
		return $this->type->taming !== null ? $this->type->parseItems($this->type->taming["items"]) : [];
	}

	protected function getTameChance() : int{
		return $this->type->taming["chance"] ?? 1;
	}

	protected function getTamedMaxHealth() : int{
		return $this->type->taming["health"] ?? $this->type->health;
	}

	protected function petAttackDamage() : float{
		return $this->type->taming["damage"] ?? 0.0;
	}

	protected function shouldFleeFromAttacker(EntityDamageByEntityEvent $source) : bool{
		return !$this->isTamed();
	}

	protected function acceptsRider(Player $player) : bool{
		return $this->type->taming === null || $this->isOwnedBy($player);
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		//the owner mounts with an ordinary click and makes it sit while sneaking
		if($this->isOwnedBy($player) && !$this->isBreedingFood($player->getInventory()->getItemInHand()) && $this->tryMount($player)){
			$this->setSitting(false);
			return true;
		}
		return $this->tameableInteract($player) ?? (parent::onInteract($player, $clickPos) || $this->tryMount($player));
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->tickRidden() || (!$this->isPanicking() && $this->tickPet($tickDiff))){
			return;
		}
		parent::tickWandering($tickDiff);
	}
}
