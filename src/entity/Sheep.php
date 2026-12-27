<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace pocketmine\entity;

use pocketmine\block\BlockTypeIds;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\utils\DyeColor;
use pocketmine\data\bedrock\DyeColorIdMap;
use pocketmine\item\Dye;
use pocketmine\item\Item;
use pocketmine\item\Shears;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\player\Player;
use function max;
use function mt_rand;

/** BetterPMMP: sheep come in vanilla's natural colours, can be dyed, and graze to grow their wool back. */
class Sheep extends Animal{
	private const TAG_SHEARED = "Sheared";
	private const GRAZE_TICKS = 40;
	private bool $sheared = false;
	private int $grazeTicks = 0;

	public static function getNetworkTypeId() : string{ return EntityIds::SHEEP; }
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->sheared = $nbt->getByte(self::TAG_SHEARED, 0) !== 0; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte(self::TAG_SHEARED, $this->sheared ? 1 : 0); }
	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(1.3, 0.9); }
	public function getName() : string{ return "Sheep"; }
	public function getXpDropAmount() : int{ return mt_rand(1, 3); }
	public function getPickedItem() : ?Item{ return VanillaItems::SHEEP_SPAWN_EGG(); }

	public function getColor() : DyeColor{ return DyeColorIdMap::getInstance()->fromId(max(0, $this->getLook()[2] ?? 0)) ?? DyeColor::WHITE; }
	public function setColor(DyeColor $color) : void{ $this->setLook([-1, -1, DyeColorIdMap::getInstance()->toId($color), -1]); }
	public function isSheared() : bool{ return $this->sheared; }

	private function wool(int $count) : Item{ return VanillaBlocks::WOOL()->setColor($this->getColor())->asItem()->setCount($count); }

	public function getDrops() : array{
		$drops = [VanillaItems::RAW_MUTTON()->setCount(mt_rand(1, 2))];
		if(!$this->sheared && !$this->isBaby()){
			$drops[] = $this->wool(1);
		}
		return $drops;
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if(!$this->isBaby() && !$this->sheared && $held instanceof Shears){
			$this->sheared = true;
			\pocketmine\achievement\Achievements::earn($player, "shearful_day"); //BetterPMMP
			$this->networkPropertiesDirty = true;
			$this->playMobSound(LevelSoundEvent::SHEAR);
			$this->getWorld()->dropItem($this->getPosition()->add(0, 1, 0), $this->wool(mt_rand(1, 3)));
			if($player->hasFiniteResources()){
				$held->applyDamage(1);
				$player->getInventory()->setItemInHand($held->isBroken() ? VanillaItems::AIR() : $held);
			}
			return true;
		}
		if($held instanceof Dye && !$this->sheared && $held->getColor() !== $this->getColor()){
			$this->setColor($held->getColor());
			if($player->hasFiniteResources()){
				$held->pop();
				$player->getInventory()->setItemInHand($held);
			}
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}

	/** Vanilla EatBlockGoal: the head goes down for two seconds, then the grass is gone and the wool is back. */
	protected function tickWandering(int $tickDiff) : void{
		if($this->grazeTicks > 0){
			$motion = $this->getMotion();
			$this->setMotion(new Vector3(0, $motion->y, 0));
			$before = $this->grazeTicks;
			$this->grazeTicks = $this->isPanicking() ? 0 : max(0, $this->grazeTicks - $tickDiff);
			if($before > 4 && $this->grazeTicks <= 4 && !$this->isPanicking()){
				$this->eatGrass();
			}
			return;
		}
		if(mt_rand(1, $this->isBaby() ? 50 : 1000) === 1 && $this->isOnGround() && !$this->isPanicking() && $this->grassPosition() !== null){
			$this->grazeTicks = self::GRAZE_TICKS;
			$this->getNavigator()->stop();
			$this->resetHead();
			$this->sendMobEvent(ActorEvent::EAT_GRASS_ANIMATION);
			return;
		}
		parent::tickWandering($tickDiff);
	}

	private function grassPosition() : ?Vector3{
		$pos = $this->getPosition()->floor();
		$world = $this->getWorld();
		if($world->getBlock($pos)->getTypeId() === BlockTypeIds::TALL_GRASS){
			return $pos;
		}
		return $world->getBlock($pos->down())->getTypeId() === BlockTypeIds::GRASS ? $pos->down() : null;
	}

	private function eatGrass() : void{
		$pos = $this->grassPosition();
		if($pos === null){
			return;
		}
		$world = $this->getWorld();
		if(\pocketmine\world\GameRules::bool($world, "mobgriefing")){
			$world->setBlock($pos, $world->getBlock($pos)->getTypeId() === BlockTypeIds::GRASS ? VanillaBlocks::DIRT() : VanillaBlocks::AIR());
		}
		$this->sheared = false;
		$this->networkPropertiesDirty = true;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::SHEARED, $this->sheared);
	}
}
