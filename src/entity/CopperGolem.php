<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace pocketmine\entity;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\CopperGolemStatue;
use pocketmine\block\tile\Chest as TileChest;
use pocketmine\block\tile\CopperGolemStatue as TileCopperGolemStatue;
use pocketmine\block\utils\CopperGolemPose;
use pocketmine\block\utils\CopperOxidation;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\VanillaCopperChest;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Axe;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\Shears;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\sound\ChestCloseSound;
use pocketmine\world\sound\ChestOpenSound;
use pocketmine\world\World;
use function abs;
use function array_rand;
use function count;
use function floor;
use function max;
use function min;
use function mt_rand;

/**
 * Vanilla copper golem: takes up to 16 items out of a copper chest and puts them into a chest that already holds
 * this item, or an empty one. It oxidises in four stages and finally freezes into a statue; honeycomb stops that,
 * an axe or lightning scrapes a stage off.
 */
class CopperGolem extends Mob{
	private const TAG_OXIDATION = "CopperOxidation";
	private const TAG_WAXED = "CopperWaxed";
	private const TAG_NEXT_STAGE = "CopperNextStage";
	private const TAG_FLOWER = "HasFlower";
	private const TAG_ITEM = "CarriedItem";

	private const SEARCH_RANGE = 32;
	private const SEARCH_HEIGHT = 8;
	private const STACK_SIZE = 16;
	private const MAX_VISITED = 10;
	private const FIRST_COOLDOWN = 60;
	private const IDLE_COOLDOWN = 140;
	private const WORK_TICKS = 60;
	/** Longest walk to one chest before the golem gives it up. */
	private const WALK_TICKS = 600;
	/** One in so many ticks a fully oxidised golem freezes (Mojang: 0.58 % per tick). */
	private const STATUE_CHANCE = 172;

	private CopperOxidation $oxidation = CopperOxidation::NONE;
	private bool $waxed = false;
	private int $nextStage = 0;
	private bool $flower = false;
	private ?Item $carried = null;

	private int $cooldown = self::FIRST_COOLDOWN;
	/** @var array<int, true> hashes of the chests this round already looked into */
	private array $visited = [];
	private ?Vector3 $chest = null;
	private int $walkTicks = 0;
	private int $workTicks = 0;
	private bool $workSucceeds = false;
	private bool $chestOpened = false;

	public static function getNetworkTypeId() : string{ return EntityIds::COPPER_GOLEM; }

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(0.98, 0.6);
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$this->setMaxHealth(12);
		parent::initEntity($nbt);
		$this->waxed = $nbt->getByte(self::TAG_WAXED, 0) !== 0;
		$this->nextStage = $nbt->getInt(self::TAG_NEXT_STAGE, 0);
		$item = $nbt->getCompoundTag(self::TAG_ITEM);
		$this->carried = $item !== null ? Item::safeNbtDeserialize($item, "Copper golem item") : null;
		if($this->carried !== null && $this->carried->isNull()){
			$this->carried = null;
		}
		$this->setFlower($nbt->getByte(self::TAG_FLOWER, 0) !== 0);
		$nextStage = $this->nextStage;
		$this->setOxidation(CopperOxidation::tryFrom($nbt->getInt(self::TAG_OXIDATION, 0)) ?? CopperOxidation::NONE);
		if($nextStage > 0){
			$this->nextStage = $nextStage;
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT()
			->setInt(self::TAG_OXIDATION, $this->oxidation->value)
			->setByte(self::TAG_WAXED, $this->waxed ? 1 : 0)
			->setInt(self::TAG_NEXT_STAGE, $this->nextStage)
			->setByte(self::TAG_FLOWER, $this->flower ? 1 : 0);
		if($this->carried !== null){
			$nbt->setTag(self::TAG_ITEM, $this->carried->nbtSerialize());
		}
		return $nbt;
	}

	public function getName() : string{
		return "Copper Golem";
	}

	public function getPickedItem() : ?Item{
		return VanillaBlocks::COPPER_GOLEM_STATUE()->asItem();
	}

	public function canBeLeashed() : bool{ return true; }

	protected function shownHandItem() : ?Item{ return $this->carried ?? VanillaItems::AIR(); }

	public function getDrops() : array{
		$drops = [VanillaItems::COPPER_INGOT()->setCount(mt_rand(1, 3))];
		if($this->flower){
			$drops[] = VanillaBlocks::POPPY()->asItem();
		}
		if($this->carried !== null){
			$drops[] = clone $this->carried;
		}
		return $drops;
	}

	// --- oxidation -------------------------------------------------------------

	public function getOxidation() : CopperOxidation{ return $this->oxidation; }

	/** Sets the stage and starts the time to the next one (7 to 7.7 hours) again. */
	public function setOxidation(CopperOxidation $oxidation) : void{
		$this->oxidation = $oxidation;
		$this->nextStage = mt_rand(504000, 552000);
		$this->setSyncedActorProperty("minecraft:oxidation_level", match($oxidation){
			CopperOxidation::NONE => "unoxidized",
			CopperOxidation::EXPOSED => "exposed",
			CopperOxidation::WEATHERED => "weathered",
			CopperOxidation::OXIDIZED => "oxidized",
		});
	}

	public function isWaxed() : bool{ return $this->waxed; }

	public function setWaxed(bool $waxed) : void{ $this->waxed = $waxed; }

	public function hasFlower() : bool{ return $this->flower; }

	/** Iron golems put a poppy on the head of a copper golem. */
	public function setFlower(bool $flower) : void{
		$this->flower = $flower;
		$this->setSyncedActorProperty("minecraft:has_flower", $flower);
	}

	/** The item the golem is carrying to a chest. */
	public function getCarriedItem() : ?Item{ return $this->carried === null ? null : clone $this->carried; }

	public function setCarriedItem(?Item $item) : void{
		$this->carried = $item === null || $item->isNull() ? null : clone $item;
		$this->broadcastHandItems();
	}

	/** Lightning does not hurt a copper golem, it takes off one stage. */
	public function onLightningStrike() : void{
		$younger = $this->oxidation->getPrevious();
		if(!$this->waxed && $younger !== null){
			$this->setOxidation($younger);
			$this->copperParticles(LevelEvent::COPPER_SCRAPE);
		}
	}

	private function copperParticles(int $event) : void{
		$pos = $this->getPosition()->add(0, 0.5, 0);
		$this->getWorld()->broadcastPacketToViewers($pos, LevelEventPacket::create($event, 0, $pos));
	}

	public function playSpawnSound() : void{
		$this->playNamedSound("mob.copper_golem.spawn");
	}

	private function tickOxidation(int $tickDiff) : bool{
		if($this->waxed){
			return false;
		}
		if($this->oxidation === CopperOxidation::OXIDIZED){
			return mt_rand(1, max(1, (int) floor(self::STATUE_CHANCE / $tickDiff))) === 1 && $this->becomeStatue();
		}
		if(($this->nextStage -= $tickDiff) <= 0){
			$this->setOxidation($this->oxidation->getNext() ?? CopperOxidation::OXIDIZED);
		}
		return false;
	}

	/** Freezes on the spot when there is room for the block. */
	public function becomeStatue() : bool{
		$world = $this->getWorld();
		$pos = $this->getPosition()->floor();
		if(!$world->isInWorld((int) $pos->x, (int) $pos->y, (int) $pos->z) || $world->getBlock($pos)->getTypeId() !== BlockTypeIds::AIR){
			return false;
		}
		$this->stopWork();
		if($this->carried !== null){
			$world->dropItem($this->getPosition()->add(0, 0.5, 0), $this->carried);
			$this->setCarriedItem(null);
		}
		if($this->flower){
			$world->dropItem($this->getPosition()->add(0, 0.5, 0), VanillaBlocks::POPPY()->asItem());
			$this->setFlower(false);
		}
		$this->unleash();
		$yaw = $this->getLocation()->getYaw();
		$statue = VanillaBlocks::COPPER_GOLEM_STATUE()->setOxidation(CopperOxidation::OXIDIZED)->setFacing(match(((int) floor(($yaw + 45) / 90)) & 3){
			1 => Facing::WEST,
			2 => Facing::NORTH,
			3 => Facing::EAST,
			default => Facing::SOUTH
		});
		$data = $this->saveNBT();
		//only what the golem keeps; the place comes from the statue
		$data->removeTag(Entity::TAG_POS, Entity::TAG_MOTION, Entity::TAG_ROTATION, "id", "identifier", "UniqueID");
		$world->setBlock($pos, $statue);
		$tile = $world->getTile($pos);
		if($tile instanceof TileCopperGolemStatue){
			$tile->setGolemData($data);
			$tile->setPose(CopperGolemPose::cases()[array_rand(CopperGolemPose::cases())]);
		}
		$this->playNamedSound("mob.copper_golem.becoming_statue");
		$this->flagForDespawn();
		return true;
	}

	// --- players ---------------------------------------------------------------

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		$used = false;
		if($held->isNull() && $this->carried !== null){
			$this->stopWork();
			$this->getWorld()->dropItem($this->getPosition()->add(0, 0.5, 0), $this->carried);
			$this->setCarriedItem(null);
			return true;
		}
		if($held->getTypeId() === ItemTypeIds::HONEYCOMB && !$this->waxed){
			$this->setWaxed(true);
			$this->copperParticles(LevelEvent::COPPER_WAX_ON);
			$held->pop();
			$used = true;
		}elseif($held instanceof Axe && $this->waxed){
			$this->setWaxed(false);
			$this->copperParticles(LevelEvent::COPPER_WAX_OFF);
			$held->applyDamage(1);
			$used = true;
		}elseif($held instanceof Axe && ($younger = $this->oxidation->getPrevious()) !== null){
			$this->setOxidation($younger);
			$this->copperParticles(LevelEvent::COPPER_SCRAPE);
			$held->applyDamage(1);
			$used = true;
		}elseif($held instanceof Shears && $this->flower){
			$this->setFlower(false);
			$this->playMobSound(LevelSoundEvent::SHEAR);
			$this->getWorld()->dropItem($this->getPosition()->add(0, 1, 0), VanillaBlocks::POPPY()->asItem());
			$held->applyDamage(1);
			$used = true;
		}
		if(!$used){
			return parent::onInteract($player, $clickPos);
		}
		if($player->hasFiniteResources()){
			$player->getInventory()->setItemInHand($held->isNull() || ($held instanceof \pocketmine\item\Durable && $held->isBroken()) ? VanillaItems::AIR() : $held);
		}
		return true;
	}

	public function attack(EntityDamageEvent $source) : void{
		if($source->getCause() === EntityDamageEvent::CAUSE_FALL){
			$source->cancel();
		}
		parent::attack($source);
		if(!$source->isCancelled()){
			$this->stopWork();
		}
	}

	protected function shouldFleeFromAttacker(EntityDamageByEntityEvent $source) : bool{ return true; }

	protected function onDispose() : void{
		if($this->chestOpened && $this->getLocation()->isValid()){
			$this->setChestOpen(false);
		}
		parent::onDispose();
	}

	// --- sorting chests --------------------------------------------------------

	protected function tickWandering(int $tickDiff) : void{
		if($this->tickOxidation($tickDiff)){
			return;
		}
		if($this->isPanicking()){
			$this->stopWork();
			parent::tickWandering($tickDiff);
			return;
		}
		if($this->chest !== null){
			$this->tickWork($this->chest, $tickDiff);
			return;
		}
		if(($this->cooldown -= $tickDiff) <= 0){
			$this->cooldown = 20;
			$chest = count($this->visited) < self::MAX_VISITED ? $this->findChest() : null;
			if($chest !== null){
				$this->chest = $chest;
				$this->walkTicks = 0;
				$this->workTicks = 0;
				$this->getNavigator()->stop();
				return;
			}
			$this->visited = [];
			$this->cooldown = self::IDLE_COOLDOWN;
		}
		parent::tickWandering($tickDiff);
	}

	private function isWantedChest(Block $block) : bool{
		return $this->carried === null ?
			$block instanceof VanillaCopperChest :
			$block->getTypeId() === BlockTypeIds::CHEST || $block->getTypeId() === BlockTypeIds::TRAPPED_CHEST;
	}

	/** The nearest chest of the kind the golem needs now that it has not looked into yet. */
	private function findChest() : ?Vector3{
		$world = $this->getWorld();
		$pos = $this->getPosition();
		$best = null;
		$bestDistance = PHP_INT_MAX;
		$r = self::SEARCH_RANGE;
		for($cx = ($pos->getFloorX() - $r) >> 4; $cx <= ($pos->getFloorX() + $r) >> 4; ++$cx){
			for($cz = ($pos->getFloorZ() - $r) >> 4; $cz <= ($pos->getFloorZ() + $r) >> 4; ++$cz){
				$chunk = $world->isChunkLoaded($cx, $cz) ? $world->getChunk($cx, $cz) : null;
				if($chunk === null){
					continue;
				}
				foreach($chunk->getTiles() as $tile){
					if(!$tile instanceof TileChest || $tile->isClosed()){
						continue;
					}
					$at = $tile->getPosition();
					if(abs($at->x - $pos->x) > $r || abs($at->z - $pos->z) > $r || abs($at->y - $pos->y) > self::SEARCH_HEIGHT || isset($this->visited[self::hash($at)])){
						continue;
					}
					$distance = $at->distanceSquared($pos);
					if($distance < $bestDistance && $this->isWantedChest($world->getBlock($at)) && $world->getBlock($at->getSide(Facing::UP))->isTransparent()){
						$best = $at->asVector3();
						$bestDistance = $distance;
					}
				}
			}
		}
		return $best;
	}

	private static function hash(Vector3 $pos) : int{
		return World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
	}

	private function chestTile(Vector3 $pos) : ?TileChest{
		$world = $this->getWorld();
		if(!$world->isInLoadedTerrain($pos) || !$this->isWantedChest($world->getBlock($pos))){
			return null;
		}
		$tile = $world->getTile($pos);
		return $tile instanceof TileChest ? $tile : null;
	}

	private function tickWork(Vector3 $pos, int $tickDiff) : void{
		$tile = $this->chestTile($pos);
		if($tile === null){
			$this->stopWork();
			return;
		}
		$navigator = $this->getNavigator();
		$center = $pos->add(0.5, 0, 0.5);
		$dx = $center->x - $this->getPosition()->x;
		$dz = $center->z - $this->getPosition()->z;
		if($this->workTicks === 0 && ($dx * $dx + $dz * $dz > 1.7 * 1.7 || abs($center->y - $this->getPosition()->y) > 2)){
			$this->resetHead();
			$navigator->moveTo($center, $this->getWalkSpeed(), 1.5);
			$this->walkTicks += $tickDiff;
			if((!$navigator->tick($tickDiff) && $this->walkTicks > 40) || $this->walkTicks > self::WALK_TICKS){
				$this->finishChest($tile); //no way there
			}
			return;
		}

		$before = $this->workTicks;
		if($before === 0){
			$navigator->stop();
			$this->setMotion(new Vector3(0, $this->getMotion()->y, 0));
			[$yaw] = $this->anglesTo($pos->add(0.5, 0.5, 0.5));
			$this->setRotation($yaw, 0.0);
			$this->workSucceeds = $this->carried === null ? $this->firstItemSlot($tile) !== null : $this->accepts($tile);
			$this->setSyncedActorProperty("minecraft:chest_interaction", ($this->carried === null ? "take" : "put") . ($this->workSucceeds ? "" : "_fail"));
			$this->setChestOpen(true);
		}
		$this->workTicks += $tickDiff;
		if($before < 9 && $this->workTicks >= 9){
			$this->playNamedSound("mob.copper_golem.chest_interaction." . ($this->carried === null ? "take" : "put") . "_item" . ($this->workSucceeds ? "" : "_fail"));
		}
		if($this->workTicks < self::WORK_TICKS){
			return;
		}
		$moved = $this->carried === null ? $this->takeItems($tile) : $this->putItems($tile);
		$this->finishChest($tile);
		if($moved && ($this->carried === null) !== $this->startedEmpty){
			$this->visited = []; //the next kind of chest
			$this->cooldown = $this->carried === null ? self::FIRST_COOLDOWN : 1;
		}
	}

	/** Whether the hand was empty when the golem opened the chest. */
	private bool $startedEmpty = true;

	private function setChestOpen(bool $open) : void{
		if($this->chest === null || $this->chestOpened === $open){
			return;
		}
		$this->chestOpened = $open;
		if($open){
			$this->startedEmpty = $this->carried === null;
		}
		$world = $this->getWorld();
		$tile = $world->isInLoadedTerrain($this->chest) ? $world->getTile($this->chest) : null;
		if(!$tile instanceof TileChest || $tile->getInventory()->getViewerCount() > 0){
			return; //a player has it open
		}
		$tile->getRealInventory()->animateBlock($open);
		$tile->getPair()?->getRealInventory()->animateBlock($open);
		$world->addSound($this->chest->add(0.5, 0.5, 0.5), $open ? new ChestOpenSound() : new ChestCloseSound());
	}

	private function stopWork() : void{
		if($this->chest === null){
			return;
		}
		$this->setChestOpen(false);
		$this->chest = null;
		$this->workTicks = 0;
		$this->cooldown = 20;
		$this->setSyncedActorProperty("minecraft:chest_interaction", "none");
		$this->getNavigator()->stop();
	}

	private function finishChest(TileChest $tile) : void{
		$this->visited[self::hash($tile->getPosition())] = true;
		$pair = $tile->getPair();
		if($pair !== null){
			$this->visited[self::hash($pair->getPosition())] = true;
		}
		$this->stopWork();
	}

	private function firstItemSlot(TileChest $tile) : ?int{
		foreach($tile->getInventory()->getContents() as $slot => $item){
			if(!$item->isNull()){
				return $slot;
			}
		}
		return null;
	}

	/** Vanilla: only empty chests and chests that already hold this item, and only while there is room. */
	private function accepts(TileChest $tile) : bool{
		$carried = $this->carried;
		if($carried === null){
			return false;
		}
		$inventory = $tile->getInventory();
		$contents = $inventory->getContents();
		if(count($contents) === 0){
			return true;
		}
		foreach($contents as $item){
			if($item->getTypeId() === $carried->getTypeId() && $item->getStateId() === $carried->getStateId()){
				return $inventory->getAddableItemQuantity($carried) > 0;
			}
		}
		return false;
	}

	private function takeItems(TileChest $tile) : bool{
		$slot = $this->firstItemSlot($tile);
		if($slot === null){
			return false;
		}
		$inventory = $tile->getInventory();
		$item = $inventory->getItem($slot);
		$taken = $item->pop(min(self::STACK_SIZE, $item->getCount()));
		$inventory->setItem($slot, $item);
		$this->setCarriedItem($taken);
		return true;
	}

	private function putItems(TileChest $tile) : bool{
		if($this->carried === null || !$this->accepts($tile)){
			return false;
		}
		$left = $tile->getInventory()->addItem($this->carried);
		$this->setCarriedItem($left[0] ?? null);
		return true;
	}
}
