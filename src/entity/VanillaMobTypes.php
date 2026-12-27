<?php

declare(strict_types=1);

namespace pocketmine\entity;

use pocketmine\block\VanillaBlocks;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\BossEventPacket;
use pocketmine\network\mcpe\protocol\types\BossBarColor;
use pocketmine\network\mcpe\protocol\types\BossBarOverlay;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\player\Player;
use pocketmine\world\Explosion;
use pocketmine\world\Position;
use pocketmine\event\entity\EntityPreExplodeEvent;

/** Shared native representation for Bedrock entities not yet specialized. */
abstract class GenericVanillaMob extends Mob{
	/** BetterPMMP: piglins, piglin brutes and hoglins outside the Nether turn into zombified piglins / zoglins after 15 s */
	private int $zombifyTicks = 0;
	protected function setHeldFlag(int $flag, bool $on) : void{
		$this->setAnimationFlag($flag, $on); // the collection only sends real changes
	}
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && \pocketmine\entity\ai\MobBehaviours::isZombifiable(static::ENTITY_ID)){
			if(!\pocketmine\entity\ai\MobBehaviours::outsideNether($this)){
				if($this->zombifyTicks > 0){ $this->zombifyTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::VIBRATING, false); }
			}elseif($this->zombifyTicks === 0){
				$this->zombifyTicks = $tickDiff;
				$this->setAnimationFlag(EntityMetadataFlags::VIBRATING, true); // shakes while it changes
			}elseif(($this->zombifyTicks += $tickDiff) >= 300){
				$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(static::ENTITY_ID === EntityIds::HOGLIN ? \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::MOB_HOGLIN_CONVERTED_TO_ZOMBIFIED : \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CONVERTED_TO_ZOMBIFIED));
				\pocketmine\entity\ai\MobBehaviours::transform($this, static::ENTITY_ID === EntityIds::HOGLIN ? ZoglinMob::class : ZombiePigmanMob::class);
			}
		}
		return $hasUpdate;
	}
	protected const ENTITY_ID = "";
	protected const DISPLAY_NAME = "Mob";
	protected const SPAWN_EGG_GETTER = "";
	protected const WIDTH = 0.6;
	protected const HEIGHT = 1.8;
	public static function getNetworkTypeId() : string{ return static::ENTITY_ID; }
	protected function getInitialSizeInfo() : EntitySizeInfo{ $stats = \pocketmine\entity\ai\MobStats::get(static::ENTITY_ID); return $stats !== null ? new EntitySizeInfo($stats[5], $stats[4]) : new EntitySizeInfo(static::HEIGHT, static::WIDTH); }
	protected function initEntity(CompoundTag $nbt) : void{
		$stats = \pocketmine\entity\ai\MobStats::get(static::ENTITY_ID);
		if($stats !== null){
			$this->setMaxHealth($stats[0]);
			$this->setMovementSpeed($stats[1]);
		}
		parent::initEntity($nbt);
	}
	protected function getInitialGravity() : float{ return static::GRAVITY; }
	protected const GRAVITY = 0.08;
	public function getName() : string{ return static::DISPLAY_NAME; }
	public function getPickedItem() : ?Item{ $getter = static::SPAWN_EGG_GETTER; return VanillaItems::$getter(); }
	/** @return Item[] */
	public function getDrops() : array{
		$drops = [];
		switch(static::ENTITY_ID){
			case EntityIds::BLAZE: self::appendRandomDrop($drops, VanillaItems::BLAZE_ROD(), 0, 1); break;
			case EntityIds::BOGGED:
			case EntityIds::PARCHED:
			case EntityIds::SKELETON:
			case EntityIds::STRAY:
			case EntityIds::WITHER_SKELETON: self::appendRandomDrop($drops, VanillaItems::BONE(), 0, 2); self::appendRandomDrop($drops, VanillaItems::ARROW(), 0, 2); if(static::ENTITY_ID === EntityIds::WITHER_SKELETON && mt_rand(1, 1000) <= 25){ $drops[] = VanillaBlocks::MOB_HEAD()->setMobHeadType(\pocketmine\block\utils\MobHeadType::WITHER_SKELETON)->asItem(); } break;
			case EntityIds::CREEPER: self::appendRandomDrop($drops, VanillaItems::GUNPOWDER(), 0, 2); break;
			case EntityIds::COD:
			case EntityIds::DOLPHIN:
			case EntityIds::POLAR_BEAR:
			case EntityIds::PUFFERFISH:
			case EntityIds::TROPICALFISH: self::appendRandomDrop($drops, VanillaItems::RAW_FISH(), 0, 1); break;
			case EntityIds::SALMON: self::appendRandomDrop($drops, VanillaItems::RAW_SALMON(), 0, 1); break;
			case EntityIds::DROWNED:
			case EntityIds::HUSK:
			case EntityIds::ZOMBIE:
			case EntityIds::ZOMBIE_VILLAGER: self::appendRandomDrop($drops, VanillaItems::ROTTEN_FLESH(), 0, 2); if(static::ENTITY_ID === EntityIds::DROWNED && mt_rand(0, 99) < 5){ self::appendRandomDrop($drops, VanillaItems::COPPER_INGOT(), 1, 1); } break;
			case EntityIds::ENDERMAN: self::appendRandomDrop($drops, VanillaItems::ENDER_PEARL(), 0, 1); break;
			case EntityIds::GHAST: self::appendRandomDrop($drops, VanillaItems::GHAST_TEAR(), 0, 1); self::appendRandomDrop($drops, VanillaItems::GUNPOWDER(), 0, 2); break;
			case EntityIds::GLOW_SQUID: self::appendRandomDrop($drops, VanillaItems::GLOW_INK_SAC(), 1, 3); break;
			case EntityIds::GUARDIAN:
			case EntityIds::ELDER_GUARDIAN: self::appendRandomDrop($drops, VanillaItems::PRISMARINE_SHARD(), 0, 2); if(mt_rand(0, 3) === 0){ self::appendRandomDrop($drops, VanillaItems::PRISMARINE_CRYSTALS(), 1, 1); } break;
			case EntityIds::GOAT: self::appendRandomDrop($drops, VanillaItems::RAW_MUTTON(), 0, 2); break;
			case EntityIds::HOGLIN:
			case EntityIds::ZOGLIN: self::appendRandomDrop($drops, VanillaItems::RAW_PORKCHOP(), 1, 3); break;
			case EntityIds::CAMEL:
			case EntityIds::HORSE:
			case EntityIds::LLAMA:
			case EntityIds::TRADER_LLAMA:
			case EntityIds::DONKEY:
			case EntityIds::MULE:
			case EntityIds::SKELETON_HORSE:
			case EntityIds::ZOMBIE_HORSE: self::appendRandomDrop($drops, VanillaItems::LEATHER(), 0, 2); break;
			case EntityIds::IRON_GOLEM: self::appendRandomDrop($drops, VanillaItems::IRON_INGOT(), 3, 5); break;
			case EntityIds::MAGMA_CUBE: self::appendRandomDrop($drops, VanillaItems::MAGMA_CREAM(), 0, 1); break;
			case EntityIds::MOOSHROOM: self::appendRandomDrop($drops, VanillaItems::RAW_BEEF(), 1, 3); self::appendRandomDrop($drops, VanillaItems::LEATHER(), 0, 2); break;
			case EntityIds::PHANTOM: self::appendRandomDrop($drops, VanillaItems::PHANTOM_MEMBRANE(), 0, 1); break;
			case EntityIds::PANDA: self::appendRandomDrop($drops, VanillaItems::BAMBOO(), 0, 1); break;
			case EntityIds::PARROT: self::appendRandomDrop($drops, VanillaItems::FEATHER(), 1, 2); break;
			case EntityIds::PIGLIN:
			case EntityIds::PIGLIN_BRUTE:
			case EntityIds::ZOMBIE_PIGMAN: self::appendRandomDrop($drops, VanillaItems::GOLD_NUGGET(), 0, 2); break;
			case EntityIds::RABBIT: self::appendRandomDrop($drops, VanillaItems::RAW_RABBIT(), 0, 1); self::appendRandomDrop($drops, VanillaItems::RABBIT_HIDE(), 0, 1); if(mt_rand(0, 9) === 0){ self::appendRandomDrop($drops, VanillaItems::RABBIT_FOOT(), 1, 1); } break;
			case EntityIds::SHULKER: self::appendRandomDrop($drops, VanillaItems::SHULKER_SHELL(), 0, 1); break;
			case EntityIds::SLIME: self::appendRandomDrop($drops, VanillaItems::SLIMEBALL(), 0, 2); break;
			case EntityIds::STRIDER: self::appendRandomDrop($drops, VanillaItems::STRING(), 0, 2); break;
			case EntityIds::SPIDER:
			case EntityIds::CAVE_SPIDER: self::appendRandomDrop($drops, VanillaItems::STRING(), 0, 2); if(mt_rand(0, 2) === 0){ self::appendRandomDrop($drops, VanillaItems::SPIDER_EYE(), 1, 1); } break;
			case EntityIds::ZOMBIE_NAUTILUS: self::appendRandomDrop($drops, VanillaItems::NAUTILUS_SHELL(), 0, 1); break;
			case EntityIds::WITHER: self::appendRandomDrop($drops, VanillaItems::NETHER_STAR(), 1, 1); break;
			case EntityIds::EVOCATION_ILLAGER:
			case EntityIds::PILLAGER:
			case EntityIds::VINDICATOR: self::appendRandomDrop($drops, VanillaItems::EMERALD(), 0, 1); break;
			case EntityIds::WITCH: $witchDrops = [VanillaItems::REDSTONE_DUST(), VanillaItems::GLOWSTONE_DUST(), VanillaItems::SUGAR(), VanillaItems::STICK(), VanillaItems::GLASS_BOTTLE()]; $drops[] = $witchDrops[mt_rand(0, count($witchDrops) - 1)]; break;
			case EntityIds::ENDER_DRAGON: break;
			default: break;
		}
		return $drops;
	}
	private static function appendRandomDrop(array &$drops, Item $item, int $minCount, int $maxCount) : void{ $count = mt_rand($minCount, $maxCount); if($count > 0){ $drops[] = $item->setCount($count); } }
	public function getXpDropAmount() : int{ return match(static::ENTITY_ID){ EntityIds::ENDER_DRAGON, EntityIds::WITHER => 50, EntityIds::BLAZE, EntityIds::BOGGED, EntityIds::CAVE_SPIDER, EntityIds::CREEPER, EntityIds::DROWNED, EntityIds::ENDERMAN, EntityIds::EVOCATION_ILLAGER, EntityIds::GHAST, EntityIds::GUARDIAN, EntityIds::MAGMA_CUBE, EntityIds::PHANTOM, EntityIds::PIGLIN, EntityIds::PIGLIN_BRUTE, EntityIds::PILLAGER, EntityIds::RAVAGER, EntityIds::SKELETON, EntityIds::SLIME, EntityIds::SPIDER, EntityIds::VINDICATOR, EntityIds::WITCH, EntityIds::WITHER_SKELETON, EntityIds::ZOMBIE, EntityIds::ZOMBIE_PIGMAN => mt_rand(1, 5), default => mt_rand(1, 3) }; }
}

abstract class GenericAnimalMob extends GenericVanillaMob implements BreedableAnimal{
	use AnimalBreedingTrait;
	protected function initEntity(\pocketmine\nbt\tag\CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initBreedingState($nbt); }
	public function saveNBT() : \pocketmine\nbt\tag\CompoundTag{ return $this->saveBreedingState(parent::saveNBT()); }
	protected function entityBaseTick(int $tickDiff = 1) : bool{ $hasUpdate = parent::entityBaseTick($tickDiff); if($this->isAlive()){ $this->tickBreedingState($tickDiff); } return $hasUpdate; }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $this->syncBreedingNetworkData($properties); }
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return true; }
	protected function tickWandering(int $tickDiff) : void{ if($this->isPanicking() || !$this->tickAnimalGoals($tickDiff)){ parent::tickWandering($tickDiff); } }
}

/** Cats and ocelots: they creep up on their prey, sprint the last blocks, leap and bite, and keep away from strangers. */
abstract class GenericFelineMob extends GenericAnimalMob{
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; isValidCombatTarget as private isValidPrey; }

	private const MAX_SNEAK_RANGE = 15.0;
	private const SPRINT_RANGE = 4.0;
	private const SHY_RANGE = 10.0;

	/** cats never fight back, they run */
	protected function onCombatHurt(\pocketmine\event\entity\EntityDamageEvent $source) : void{}
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return true; }
	protected function hunts() : bool{ return true; }

	protected function isValidCombatTarget(Living $target, bool $keep) : bool{
		return $this->hunts() && $this->isValidPrey($target, $keep) && !(($target instanceof TurtleMob) && (!$target->isBaby() || \pocketmine\entity\ai\MobBehaviours::isInWater($target)));
	}

	private function gait(bool $sneak, bool $sprint) : void{
		if($this->isSneaking() !== $sneak){ $this->setSneaking($sneak); }
		if($this->isSprinting() !== $sprint){ $this->setSprinting($sprint); }
	}

	protected function tickCombat(Living $target, int $tickDiff) : void{
		$d = $target->getPosition()->subtractVector($this->getPosition());
		$distance = sqrt($d->x * $d->x + $d->z * $d->z);
		if($distance < 1.4 && abs($d->y) < 1.5 && $this->meleeCooldown <= 0){
			$this->meleeCooldown = 20;
			$this->swingArm();
			\pocketmine\entity\ai\MobBehaviours::hit($this, $target, $this->meleeDamage());
		}
		if(!$this->isOnGround()){ return; } // in the middle of a leap
		$near = $distance <= self::SPRINT_RANGE;
		$this->gait(!$near && $distance <= self::MAX_SNEAK_RANGE, $near);
		if($distance > 2 && $distance < self::SPRINT_RANGE && mt_rand(1, 5) === 1 && $this->canSeeEntity($target)){
			$this->getNavigator()->stop();
			$this->faceTarget($target);
			$this->setMotion(new \pocketmine\math\Vector3($d->x / $distance * 0.4, 0.4, $d->z / $distance * 0.4));
			return;
		}
		$this->getNavigator()->moveTo($target->getPosition(), $this->getWalkSpeed(true) * ($near ? 1.33 : 0.6), 0.8);
		$this->getNavigator()->tick($tickDiff);
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->hunts() && $this->getCombatTarget() === null && !$this->isPanicking() && $this->getLeashHolder() === null){
			$player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, self::SHY_RANGE);
			if($player !== null && !$this->isBreedingFood($player->getInventory()->getItemInHand())){ $this->startPanic($player->getPosition(), 40); }
		}
		if($this->getCombatTarget() === null){ $this->gait(false, $this->isPanicking()); }
		$this->combatTickWandering($tickDiff);
	}
}

abstract class GenericFreeMotionMob extends GenericVanillaMob{
	/** Where the mob wants to go (blocks per tick); it turns and accelerates towards that smoothly instead of jerking around. */
	private ?\pocketmine\math\Vector3 $heading = null;
	private int $headingTicks = 0;
	private float $steerX = 0.0;
	private float $steerY = 0.0;
	private float $steerZ = 0.0;
	private int $fleeMotionTicks = 0;
	private float $fleeX = 0.0;
	private float $fleeY = 0.08;
	private float $fleeZ = 0.0;
	protected const GRAVITY = 0.0;

	/** Fish keep level with the water around them, everything else watches the ground. */
	protected function swims() : bool{ return false; }
	protected function cruiseSpeed() : float{ return min(0.16, max(0.04, $this->getMovementSpeed())); }

	/**
	 * Accelerates towards a velocity ($ease = share of the difference per tick) and turns the body into the
	 * direction of flight, at most $maxTurn degrees per tick (0 = the caller turns the mob).
	 */
	public function steer(float $x, float $y, float $z, float $ease = 0.1, float $maxTurn = 10.0) : void{
		$this->steerX += ($x - $this->steerX) * $ease;
		$this->steerY += ($y - $this->steerY) * $ease;
		$this->steerZ += ($z - $this->steerZ) * $ease;
		$this->setMotion(new \pocketmine\math\Vector3($this->steerX, $this->steerY, $this->steerZ));
		$flat = sqrt($this->steerX * $this->steerX + $this->steerZ * $this->steerZ);
		if($maxTurn > 0 && $flat > 0.01){
			$pitch = $this->swims() ? -rad2deg(atan2($this->steerY, $flat)) : 0.0;
			$this->setRotation(self::turn($this->getLocation()->yaw, rad2deg(atan2(-$this->steerX, $this->steerZ)), $maxTurn), self::turn($this->getLocation()->pitch, $pitch, $maxTurn));
		}
	}

	/** Hovers on the spot. */
	protected function hover() : void{ $this->steer(0.0, 0.0, 0.0, 0.3, 0.0); }

	/** Turns the body to someone and looks at them. */
	protected function faceEntity(Living $target, float $maxTurn = 20.0) : void{
		[$yaw, $pitch] = $this->anglesTo($target->getEyePos());
		$this->setRotation(self::turn($this->getLocation()->yaw, $yaw, $maxTurn), self::turn($this->getLocation()->pitch, $pitch, $maxTurn));
	}

	/** Pushes from hits stay visible: the mob brakes from there. */
	public function knockBack(float $x, float $z, float $force = self::DEFAULT_KNOCKBACK_FORCE, ?float $verticalLimit = self::DEFAULT_KNOCKBACK_VERTICAL_LIMIT) : void{
		parent::knockBack($x, $z, $force, $verticalLimit);
		$m = $this->getMotion();
		$this->steerX = $m->x; $this->steerY = $m->y; $this->steerZ = $m->z;
	}

	private function pickHeading() : void{
		$this->headingTicks = mt_rand(40, 100);
		if(!$this->isCollided && mt_rand(1, 4) === 1){
			$this->heading = new \pocketmine\math\Vector3(0, 0, 0); // rests for a moment
			$this->headingTicks = mt_rand(20, 60);
			return;
		}
		$yaw = $this->getLocation()->yaw + ($this->isCollided ? mt_rand(90, 270) : mt_rand(-70, 70));
		$speed = $this->cruiseSpeed();
		$dy = mt_rand(-30, 30) / 100 * $speed;
		if(!$this->swims()){
			$pos = $this->getPosition(); $world = $this->getWorld();
			$x = $pos->getFloorX(); $y = $pos->getFloorY(); $z = $pos->getFloorZ();
			$ground = 0;
			while($ground < 12 && $world->isInWorld($x, $y - $ground - 1, $z) && !$world->getBlockAt($x, $y - $ground - 1, $z)->isSolid()){ ++$ground; }
			if($ground < 2){ $dy = $speed * 0.4; }elseif($ground > 8){ $dy = -$speed * 0.4; }
		}
		$this->heading = new \pocketmine\math\Vector3(-sin(deg2rad($yaw)) * $speed, $dy, cos(deg2rad($yaw)) * $speed);
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->fleeMotionTicks > 0){
			$this->fleeMotionTicks = max(0, $this->fleeMotionTicks - $tickDiff);
			$horizontal = min(0.22, max(0.12, $this->getMovementSpeed() * 1.6));
			$this->steer($this->fleeX * $horizontal, $this->fleeY, $this->fleeZ * $horizontal, 0.3, 25.0);
			return;
		}
		if($this->heading === null || ($this->headingTicks -= $tickDiff) <= 0 || $this->isCollided){ $this->pickHeading(); }
		$this->steer($this->heading->x, $this->heading->y, $this->heading->z);
	}
	protected function fleeFromAttacker(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($source->isCancelled() || !($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent)){ return; } $attacker = $source->getDamager(); if($attacker === null){ return; }
		$dx = $this->getPosition()->x - $attacker->getPosition()->x; $dy = $this->getPosition()->y - $attacker->getPosition()->y; $dz = $this->getPosition()->z - $attacker->getPosition()->z; $length = sqrt(($dx * $dx) + ($dy * $dy) + ($dz * $dz)); if($length < 0.0001){ $dx = 1.0; $dy = 0.2; $dz = 0.0; $length = 1.0; }
		$this->fleeX = $dx / $length; $this->fleeY = max($this->swims() ? -0.1 : 0.08, ($dy / $length) * 0.2); $this->fleeZ = $dz / $length; $this->fleeMotionTicks = 60; $this->heading = null;
	}
	protected function isWaterAt(float $x, float $y, float $z) : bool{ $world = $this->getWorld(); $blockX = (int) floor($x); $blockY = (int) floor($y); $blockZ = (int) floor($z); if($blockY < $world->getMinY() || $blockY + 1 >= $world->getMaxY() || !$world->isChunkLoaded($blockX >> 4, $blockZ >> 4)){ return false; } return $world->getBlockAt($blockX, $blockY, $blockZ)->getTypeId() === \pocketmine\block\BlockTypeIds::WATER; }
	/** Keeps a swimmer in the water; on land it falls and flops around. */
	protected function constrainToWater() : void{
		$pos = $this->getPosition(); $motion = $this->getMotion();
		if(!$this->isWaterAt($pos->x, $pos->y, $pos->z)){
			if($this->isOnGround()){
				if(mt_rand(1, 10) === 1){
					$this->steerX = mt_rand(-10, 10) / 100; $this->steerZ = mt_rand(-10, 10) / 100; $this->steerY = 0.35;
					$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::FLOP);
				}else{ $this->steerX = $this->steerZ = 0.0; $this->steerY = -0.08; }
			}else{ $this->steerY = max(-1.0, min($motion->y, $this->steerY) - 0.06); }
			$this->setMotion(new \pocketmine\math\Vector3($this->steerX, $this->steerY, $this->steerZ));
			$this->heading = null;
			return;
		}
		$reach = max(0.5, $this->getSize()->getWidth());
		$length = max(0.001, $motion->length());
		if($this->isWaterAt($pos->x + $motion->x / $length * $reach, $pos->y + $motion->y / $length * $reach, $pos->z + $motion->z / $length * $reach)){ return; }
		$best = null; $bestScore = -1.0e9;
		foreach([[1,0,0],[-1,0,0],[0,1,0],[0,-1,0],[0,0,1],[0,0,-1]] as [$dx, $dy, $dz]){
			if(!$this->isWaterAt($pos->x + $dx, $pos->y + $dy, $pos->z + $dz)){ continue; }
			$score = ($dx * $motion->x) + ($dy * $motion->y) + ($dz * $motion->z) + (mt_rand(0, 100) / 10000);
			if($score > $bestScore){ $bestScore = $score; $best = [$dx, $dy, $dz]; }
		}
		if($best === null){ $this->hover(); return; }
		$speed = max(0.05, $this->cruiseSpeed());
		$this->heading = new \pocketmine\math\Vector3($best[0] * $speed, $best[1] * $speed, $best[2] * $speed);
		$this->headingTicks = mt_rand(20, 60);
		$this->steer($this->heading->x, $this->heading->y, $this->heading->z, 0.4, 20.0);
	}
}

abstract class GenericFlyingAnimalMob extends GenericFreeMotionMob{
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return true; }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive()){ $this->fleeFromAttacker($source); } }
}

abstract class GenericSwimmingAnimalMob extends GenericFreeMotionMob{
	/** BetterPMMP: a water bucket used on a fish, axolotl or tadpole catches it (cod_bucket etc.). */
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$hand = $player->getInventory()->getItemInHand();
		$bucket = \pocketmine\item\FishBucket::bucketFor($this);
		if($bucket === null || !$hand->equals(VanillaItems::WATER_BUCKET(), true, false)){
			return parent::onInteract($player, $clickPos);
		}
		if($player->hasFiniteResources()){
			$hand->pop();
			$player->getInventory()->setItemInHand($hand->isNull() ? $bucket : $hand);
			if(!$hand->isNull()){
				$player->getInventory()->addItem($bucket);
			}
		}else{
			$player->getInventory()->addItem($bucket);
		}
		$this->getWorld()->addSound($this->location, new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::BUCKET_FILL_FISH));
		$this->flagForDespawn();
		return true;
	}
	protected function swims() : bool{ return true; }
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return true; }
	protected function tickWandering(int $tickDiff) : void{ parent::tickWandering($tickDiff); $this->constrainToWater(); }
	public function canBreathe() : bool{ return $this->isUnderwater(); }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive()){ $this->fleeFromAttacker($source); } }
}

abstract class GenericHostileFlyingMob extends GenericFreeMotionMob{
	/** BetterPMMP: nearest survival player within a range. */
	protected function nearestSurvivalPlayer(float $range) : ?Player{ $best = null; $closest = $range * $range; foreach($this->getWorld()->getPlayers() as $player){ if(!$player->isAlive() || $player->isCreative() || $player->isSpectator()){ continue; } $d = $this->getPosition()->distanceSquared($player->getPosition()); if($d < $closest){ $best = $player; $closest = $d; } } return $best; }
	/** BetterPMMP: no solid block between the mob's and the player's eyes. */
	protected function seesPlayer(Player $player) : bool{ $world = $this->getWorld(); $start = $this->getPosition()->add(0, $this->getSize()->getHeight() * 0.8, 0); $end = $player->getEyePos(); if($start->equals($end)){ return true; } foreach(\pocketmine\math\VoxelRayTrace::betweenPoints($start, $end) as $p){ $x = $p->getFloorX(); $z = $p->getFloorZ(); if(!$world->isChunkLoaded($x >> 4, $z >> 4) || $world->getBlockAt($x, $p->getFloorY(), $z)->isSolid()){ return false; } } return true; }
	/** BetterPMMP: shoots a fireball at a player. */
	protected function shootFireball(Player $target, bool $large, float $speed, float $spread = 0.0) : void{
		$eye = $this->getPosition()->add(0, $this->getSize()->getHeight() * 0.6, 0);
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.5, 0)->subtractVector($eye)->normalize();
		if($spread > 0){ $aim = $aim->add(mt_rand(-100, 100) / 100 * $spread, mt_rand(-100, 100) / 100 * $spread, mt_rand(-100, 100) / 100 * $spread)->normalize(); }
		$class = $large ? \pocketmine\entity\projectile\Fireball::class : \pocketmine\entity\projectile\SmallFireball::class;
		$ball = new $class(Location::fromObject($eye->addVector($aim->multiply($large ? 2.5 : 0.8)), $this->getWorld()), $this);
		$ball->setMotion($aim->multiply($speed));
		$ball->spawnToAll();
		$this->getWorld()->broadcastPacketToViewers($eye, \pocketmine\network\mcpe\protocol\LevelSoundEventPacket::create(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SHOOT, $eye, -1, static::ENTITY_ID, false, false, $this->getId(), null));
	}
	protected function tickWandering(int $tickDiff) : void{ $target = $this->findTarget(); if($target === null){ parent::tickWandering($tickDiff); return; } $this->moveTowardTarget($target); }
	protected function findTarget() : ?\pocketmine\player\Player{ $target = null; $closest = 14 * 14; foreach($this->getWorld()->getPlayers() as $player){ if(!$player->isAlive() || $player->isCreative() || $player->isSpectator()){ continue; } $distance = $this->getPosition()->distanceSquared($player->getPosition()); if($distance < $closest){ $target = $player; $closest = $distance; } } return $target; }
	protected function moveTowardTarget(\pocketmine\player\Player $target) : void{ $dx = $target->getPosition()->x - $this->getPosition()->x; $dy = $target->getPosition()->y - $this->getPosition()->y; $dz = $target->getPosition()->z - $this->getPosition()->z; $length = sqrt(($dx * $dx) + ($dy * $dy) + ($dz * $dz)); if($length <= 1.5 && $this->meleeCooldown <= 0){ $this->meleeCooldown = 20; $this->swingArm(); $target->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, 3)); return; } if($length > 0.001){ $this->steer($dx / $length * 0.15, $dy / $length * 0.12, $dz / $length * 0.15, 0.2, 20.0); } }
}

abstract class GenericHostileSwimmingMob extends GenericHostileFlyingMob{ protected function swims() : bool{ return true; } protected function tickWandering(int $tickDiff) : void{ parent::tickWandering($tickDiff); $this->constrainToWater(); } public function canBreathe() : bool{ return $this->isUnderwater(); } }

abstract class GenericHostileMob extends GenericVanillaMob{
	use \pocketmine\entity\ai\CombatAI;
	protected function findTarget(int $tickDiff = 1) : ?Living{ return $this->updateCombatTarget($tickDiff); }
	protected function hasLineOfSight(\pocketmine\math\Vector3 $start, \pocketmine\math\Vector3 $end) : bool{ if($start->equals($end)){ return true; } $world = $this->getWorld(); $startBlock = $start->floor(); $endBlock = $end->floor(); foreach(\pocketmine\math\VoxelRayTrace::betweenPoints($start, $end) as $blockPos){ if($blockPos->equals($startBlock) || $blockPos->equals($endBlock)){ continue; } $x = $blockPos->getFloorX(); $z = $blockPos->getFloorZ(); if(!$world->isChunkLoaded($x >> 4, $z >> 4) || $world->getBlockAt($x, $blockPos->getFloorY(), $z)->isSolid()){ return false; } } return true; }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive()){ $this->onCombatHurt($source); } }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->findTarget($tickDiff);
		if($target === null){ parent::tickWandering($tickDiff); return; }
		$this->tickMelee($target, $tickDiff);
	}
}

abstract class GenericSpiderMob extends GenericHostileMob{
	protected function tickWandering(int $tickDiff) : void{
		if(!$this->canClimbWalls()){ $this->setCanClimbWalls(true); }
		$target = $this->findTarget($tickDiff);
		if($target === null){ parent::tickWandering($tickDiff); return; }
		$this->tickMelee($target, $tickDiff);
		// spiders climb straight up walls that block their way
		if($this->isCollidedHorizontally){ $motion = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3($motion->x, 0.2, $motion->z)); }
	}
}

abstract class GenericCreeperMob extends GenericHostileMob{
	/** BetterPMMP: struck by lightning - charged creeper, double explosion radius */
	protected bool $powered = false;
	public function isPowered() : bool{ return $this->powered; }
	public function setPowered(bool $powered = true) : void{ $this->powered = $powered; $this->networkPropertiesDirty = true; }
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->powered = $nbt->getByte("powered", 0) === 1; }
	public function saveNBT() : CompoundTag{ $nbt = parent::saveNBT(); $nbt->setByte("powered", $this->powered ? 1 : 0); return $nbt; }
	private const FUSE_DURATION_TICKS = 30;
	private int $fuseTicks = -1;
	/** BetterPMMP: lit with flint and steel or by /event - it explodes, whoever is near */
	private bool $lit = false;
	public function ignite() : void{ if(!$this->lit){ $this->lit = true; $this->fuseTicks = max(0, $this->fuseTicks); $this->networkPropertiesDirty = true; } }
	/** Swells like next to a player; goes on only while there is one. */
	public function startFuse() : void{ if($this->fuseTicks < 0){ $this->fuseTicks = 0; $this->networkPropertiesDirty = true; } }
	public function stopFuse() : void{ $this->lit = false; $this->fuseTicks = -1; $this->networkPropertiesDirty = true; }
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if(!$held instanceof \pocketmine\item\FlintSteel || $this->lit){ return parent::onInteract($player, $clickPos); }
		$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\FlintSteelSound());
		if($player->hasFiniteResources()){ $held->applyDamage(1); $player->getInventory()->setItemInHand($held); }
		$this->ignite();
		return true;
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->lit){
			$this->setMotion(new \pocketmine\math\Vector3(0, $this->getMotion()->y, 0));
			$this->fuseTicks += $tickDiff; $this->networkPropertiesDirty = true;
			if($this->fuseTicks >= self::FUSE_DURATION_TICKS){ $this->lit = false; $this->detonate(); }
			return;
		}
		$target = $this->findTarget($tickDiff); if($target === null){ if($this->fuseTicks !== -1){ $this->fuseTicks = -1; $this->networkPropertiesDirty = true; } parent::tickWandering($tickDiff); return; }
		$distanceSquared = $this->getPosition()->distanceSquared($target->getPosition()); $visible = $this->hasLineOfSight($this->getEyePos(), $target->getEyePos());
		if($this->fuseTicks >= 0){ if($distanceSquared > 49 || !$visible){ $this->fuseTicks = -1; $this->networkPropertiesDirty = true; }else{ $this->fuseTicks += $tickDiff; $this->networkPropertiesDirty = true; if($this->fuseTicks >= self::FUSE_DURATION_TICKS){ $this->detonate(); return; } $motion = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $motion->y, 0)); return; } }
		if($distanceSquared <= 9 && $visible){ $this->fuseTicks = 0; $this->networkPropertiesDirty = true; $motion = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $motion->y, 0)); return; }
		parent::tickWandering($tickDiff);
	}
	private function detonate() : void{
		$event = new \pocketmine\event\entity\EntityPreExplodeEvent($this, $this->powered ? 6.0 : 3.0); $event->call(); if($event->isCancelled()){ $this->fuseTicks = -1; $this->networkPropertiesDirty = true; return; }
		$this->flagForDespawn(); $explosion = new \pocketmine\world\Explosion(\pocketmine\world\Position::fromObject($this->getPosition()->add(0, 0.85, 0), $this->getWorld()), $event->getRadius(), $this, $event->getFireChance()); if($event->isBlockBreaking()){ $explosion->explodeA(); } $explosion->explodeB();
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::POWERED, $this->powered); $properties->setGenericFlag(EntityMetadataFlags::IGNITED, $this->fuseTicks >= 0); $properties->setInt(EntityMetadataProperties::FUSE_LENGTH, $this->fuseTicks < 0 ? 0 : max(0, self::FUSE_DURATION_TICKS - $this->fuseTicks)); }
}

abstract class GenericRangedHostileMob extends GenericHostileMob{
	/** BetterPMMP: tipped arrows (bogged: poison, stray: slowness). */
	protected function decorateArrow(\pocketmine\entity\projectile\Arrow $arrow) : void{}
	/** The weapon in the mob's hand decides how it fights: bow, crossbow or (piglins with a sword) melee. */
	protected function heldWeapon() : Item{ return VanillaItems::BOW(); }
	private const CROSSBOW_CHARGE_TICKS = 25;
	private int $strafeTicks = 0;
	private int $strafeDirection = 1;
	private int $drawTicks = 0;
	private bool $charging = false;
	private ?Item $loadedCrossbow = null;
	private int $crossbowTicks = 0;

	/** Archers only show their target while they aim, otherwise the client would play the melee pose. */
	protected function showsCombatTarget() : bool{ return !$this->heldWeapon() instanceof \pocketmine\item\Bow; }
	protected function shownHandItem() : ?Item{ return $this->loadedCrossbow ?? $this->heldWeapon(); }

	private function aim(?Living $target) : void{
		if($this->getTargetEntityId() !== $target?->getId()){ $this->setTargetEntity($target); }
		$this->setHeldFlag(EntityMetadataFlags::FACING_TARGET_TO_RANGE_ATTACK, $target !== null);
	}

	/**
	 * Vanilla RangedBowAttackGoal: with the target in sight and within 15 blocks the bow is drawn for a second
	 * (the client shows the aiming pose while the mob faces a target), then the arrow flies at 1.6 blocks per
	 * tick towards a third of the target's height, aimed higher with distance (0.2 per block) against the
	 * drop, a little inaccurate (less on Hard). Then it waits 2 seconds (1 on Hard) before drawing again.
	 */
	private function tickBowAttack(Living $target, bool $lineOfSight, int $tickDiff) : void{
		$inRange = $lineOfSight && $target->getPosition()->distanceSquared($this->getPosition()) <= 15 * 15;
		$this->aim($inRange ? $target : null);
		if(!$inRange){
			$this->drawTicks = 0;
			return;
		}
		if($this->meleeCooldown > 0 || ($this->drawTicks += $tickDiff) < 20){
			return;
		}
		$this->drawTicks = 0;
		$this->meleeCooldown = $this->getWorld()->getDifficulty() === \pocketmine\world\World::DIFFICULTY_HARD ? 20 : 40;
		if($this->shootArrow($target)){
			$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\BowShootSound());
		}
	}

	private function shootArrow(Living $target) : bool{
		$origin = $this->getEyePos()->subtract(0, 0.1, 0);
		$aimX = $target->getPosition()->x - $origin->x;
		$aimZ = $target->getPosition()->z - $origin->z;
		$distance = sqrt($aimX * $aimX + $aimZ * $aimZ);
		$aimY = $target->getPosition()->y + $target->getSize()->getHeight() / 3 - $origin->y + $distance * 0.2;
		$length = sqrt($aimX * $aimX + $aimY * $aimY + $aimZ * $aimZ);
		if($length < 0.0001){
			return false;
		}
		$inaccuracy = (14 - $this->getWorld()->getDifficulty() * 4) * 0.0075;
		$dir = new \pocketmine\math\Vector3(
			$aimX / $length + self::gaussian() * $inaccuracy,
			$aimY / $length + self::gaussian() * $inaccuracy,
			$aimZ / $length + self::gaussian() * $inaccuracy
		);
		$yaw = rad2deg(atan2(-$dir->x, $dir->z));
		$pitch = rad2deg(-atan2($dir->y, sqrt($dir->x * $dir->x + $dir->z * $dir->z)));
		$arrow = new \pocketmine\entity\projectile\Arrow(new \pocketmine\entity\Location($origin->x, $origin->y, $origin->z, $this->getWorld(), $yaw, $pitch), $this, false);
		$this->decorateArrow($arrow);
		//vanilla base damage 2 (+ a little more on harder difficulties); the hit does about 2 hearts
		$arrow->setBaseDamage(2.0 + $this->getWorld()->getDifficulty() * 0.11);
		$arrow->setMotion($dir->normalize()->multiply(1.6));
		$arrow->setPickupMode(\pocketmine\entity\projectile\Arrow::PICKUP_NONE);
		$arrow->spawnToAll();
		return true;
	}

	/**
	 * Vanilla crossbow users (pillager, piglin): walk up to 8 blocks, draw the crossbow for 1.25 seconds, hold it
	 * loaded for a second or two and shoot. The client shows drawing, holding and shooting from the charge amount
	 * and the loaded item.
	 */
	private function tickCrossbowAttack(Living $target, bool $lineOfSight, float $horizontal, int $tickDiff) : void{
		$navigator = $this->getNavigator();
		$inRange = $lineOfSight && $horizontal <= 8.0;
		if(!$inRange){
			$navigator->moveTo($target->getPosition(), $this->getWalkSpeed(!$this->charging), 2.0);
			$navigator->tick($tickDiff);
		}else{
			$navigator->stop();
		}
		if($this->loadedCrossbow !== null){
			if(($this->crossbowTicks -= $tickDiff) <= 0 && $inRange){
				$this->shootArrow($target);
				$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CROSSBOW_SHOOT);
				$this->unloadCrossbow();
				$this->meleeCooldown = 20;
			}
			return;
		}
		if(!$this->charging){
			if($inRange && $this->meleeCooldown <= 0){
				$this->charging = true;
				$this->crossbowTicks = 0;
				$this->setAnimationFlag(EntityMetadataFlags::CHARGE_ATTACK, true);
				$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CROSSBOW_LOADING_START);
			}
			return;
		}
		$before = $this->crossbowTicks;
		$this->crossbowTicks += $tickDiff;
		if($before < 12 && $this->crossbowTicks >= 12){ $this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CROSSBOW_LOADING_MIDDLE); }
		if($this->crossbowTicks < self::CROSSBOW_CHARGE_TICKS){
			$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, min(126, 1 + (int) ($this->crossbowTicks * 126 / self::CROSSBOW_CHARGE_TICKS)));
			return;
		}
		$this->charging = false;
		$weapon = $this->heldWeapon();
		if($weapon instanceof \pocketmine\item\Crossbow){ $weapon->load(VanillaItems::ARROW()); }
		$this->loadedCrossbow = $weapon;
		$this->crossbowTicks = mt_rand(20, 40);
		$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, 127);
		$this->setAnimationFlag(EntityMetadataFlags::CHARGE_ATTACK, false);
		$this->setAnimationFlag(EntityMetadataFlags::CHARGED, true);
		$this->setAnimationFlag(EntityMetadataFlags::ACTION, true);
		$this->broadcastHandItems();
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CROSSBOW_LOADING_END);
	}

	private function unloadCrossbow() : void{
		if(!$this->charging && $this->loadedCrossbow === null){ return; }
		$this->charging = false;
		$this->crossbowTicks = 0;
		$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, 0);
		$this->setAnimationFlag(EntityMetadataFlags::CHARGE_ATTACK, false);
		$this->setAnimationFlag(EntityMetadataFlags::CHARGED, false);
		$this->setAnimationFlag(EntityMetadataFlags::ACTION, false);
		if($this->loadedCrossbow !== null){
			$this->loadedCrossbow = null;
			$this->broadcastHandItems();
		}
	}

	private static function gaussian() : float{
		$u = max(1e-9, mt_rand() / mt_getrandmax());
		$v = mt_rand() / mt_getrandmax();
		return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
	}

	/** Lowers the weapon (nobody left to shoot at). */
	protected function stopAiming() : void{
		$this->drawTicks = 0;
		$this->unloadCrossbow();
		$this->aim(null);
	}

	protected function tickWandering(int $tickDiff) : void{
		$weapon = $this->heldWeapon();
		$target = $this->findTarget($tickDiff);
		if($target === null){ $this->stopAiming(); parent::tickWandering($tickDiff); return; }
		$crossbow = $weapon instanceof \pocketmine\item\Crossbow;
		if(!$crossbow && !$weapon instanceof \pocketmine\item\Bow){ $this->tickMelee($target, $tickDiff); return; }
		$dx = $target->getPosition()->x - $this->getPosition()->x; $dz = $target->getPosition()->z - $this->getPosition()->z; $horizontal = sqrt(($dx * $dx) + ($dz * $dz));
		$lineOfSight = $this->hasLineOfSight($this->getEyePos(), $target->getEyePos());
		if($crossbow){
			$this->tickCrossbowAttack($target, $lineOfSight, $horizontal, $tickDiff);
			if($lineOfSight){ $this->faceTarget($target); }
			return;
		}
		// RangedBowAttackGoal: close in until within 15 blocks with sight, back off when too close, strafe otherwise
		$navigator = $this->getNavigator();
		if(!$lineOfSight || $horizontal > 12.0){ $navigator->moveTo($target->getPosition(), $this->getWalkSpeed(true), 2.0); $navigator->tick($tickDiff); }
		else{ $navigator->stop(); if($horizontal < 5.0 && $this->isOnGround()){ $this->moveGroundToward(-$dx, -$dz, $this->getWalkSpeed(true)); } elseif($this->isOnGround()){ $this->strafeTicks += $tickDiff; if($this->strafeTicks >= 20){ $this->strafeTicks = 0; if(mt_rand(0, 9) < 3){ $this->strafeDirection = -$this->strafeDirection; } } $this->moveGroundToward(-$dz * $this->strafeDirection, $dx * $this->strafeDirection, $this->getWalkSpeed() * 0.6); } }
		if($lineOfSight){ $this->faceTarget($target); }
		$this->tickBowAttack($target, $lineOfSight, $tickDiff);
	}
}

class AgentMob extends GenericFlyingAnimalMob{
	protected const ENTITY_ID = EntityIds::AGENT;
	protected const DISPLAY_NAME = "Agent";
	protected const SPAWN_EGG_GETTER = "AGENT_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class AllayMob extends GenericFlyingAnimalMob{
	protected const ENTITY_ID = EntityIds::ALLAY;
	protected const DISPLAY_NAME = "Allay";
	protected const SPAWN_EGG_GETTER = "ALLAY_SPAWN_EGG";
	protected const HEIGHT = 0.35;
	protected const WIDTH = 0.6;
	/**
	 * BetterPMMP: give an allay an item and it collects matching dropped items
	 * (up to 32 blocks away) and brings them to you; right-click with an
	 * empty hand takes the item back.
	 */
	private ?Item $allayItem = null;
	private ?string $likedPlayer = null;
	/** @var Item[] */
	private array $collected = [];
	/** dances next to a playing jukebox */
	private bool $dances = false;
	private int $allayScanTicks = 0;
	private ?\pocketmine\entity\object\ItemEntity $allayTarget = null;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$tag = $nbt->getCompoundTag("AllayItem");
		try{ $this->allayItem = $tag === null ? null : Item::nbtDeserialize($tag); }catch(\Throwable){ $this->allayItem = null; }
		if($this->allayItem !== null && $this->allayItem->isNull()){ $this->allayItem = null; }
		$this->likedPlayer = $nbt->getString("LikedPlayer", "") === "" ? null : $nbt->getString("LikedPlayer");
	}
	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		if($this->allayItem !== null){ $nbt->setTag("AllayItem", $this->allayItem->nbtSerialize()); }
		$nbt->setString("LikedPlayer", $this->likedPlayer ?? "");
		return $nbt;
	}
	public function getInteractButtonText(Player $player) : string{
		return $this->allayItem === null ? ($player->getInventory()->getItemInHand()->isNull() ? "" : "action.interact.allay") : ($player->getInventory()->getItemInHand()->isNull() ? "action.interact.allay" : "");
	}
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($this->allayItem === null && !$held->isNull()){
			$this->allayItem = (clone $held)->setCount(1);
			$this->likedPlayer = $player->getName();
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->sendHeldItem();
			return true;
		}
		if($this->allayItem !== null && $held->isNull()){
			$player->getInventory()->setItemInHand($this->allayItem);
			foreach($this->collected as $item){ foreach($player->getInventory()->addItem($item) as $left){ $this->getWorld()->dropItem($player->getPosition(), $left); } }
			$this->allayItem = null;
			$this->likedPlayer = null;
			$this->collected = [];
			$this->sendHeldItem();
			return true;
		}
		return false;
	}
	private function collectedCount() : int{ $n = 0; foreach($this->collected as $item){ $n += $item->getCount(); } return $n; }
	private function sendHeldItem() : void{ $this->broadcastHandItems(); }
	protected function shownHandItem() : ?Item{ return $this->allayItem ?? VanillaItems::AIR(); }
	protected function tickWandering(int $tickDiff) : void{
		$this->dances = $this->dances && $this->ticksLived % 20 !== 0 ? true : ($this->ticksLived % 20 === 0 && \pocketmine\block\tile\Jukebox::isPlayingNear($this->getPosition(), 10.0));
		$this->setAnimationFlag(EntityMetadataFlags::DANCING, $this->dances);
		if($this->allayItem === null){ parent::tickWandering($tickDiff); return; }
		$owner = $this->likedPlayer === null ? null : $this->getWorld()->getServer()->getPlayerExact($this->likedPlayer);
		if($owner !== null && ($owner->getWorld() !== $this->getWorld() || $owner->getPosition()->distanceSquared($this->getPosition()) > 64 * 64)){ $owner = null; }
		$full = $this->collectedCount() >= $this->allayItem->getMaxStackSize();
		// look for matching items
		if(!$full && ($this->allayTarget === null || $this->allayTarget->isFlaggedForDespawn() || $this->allayTarget->isClosed())){
			$this->allayTarget = null;
			if(($this->allayScanTicks -= $tickDiff) <= 0){
				$this->allayScanTicks = 10;
				$item = $this->allayItem;
				$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 32.0, fn(Entity $e) : bool => $e instanceof \pocketmine\entity\object\ItemEntity && !$e->isFlaggedForDespawn() && $e->getPickupDelay() <= 0 && $e->getItem()->equals($item, true, false));
				$this->allayTarget = $found instanceof \pocketmine\entity\object\ItemEntity ? $found : null;
			}
		}
		if(!$full && $this->allayTarget !== null){
			if(\pocketmine\entity\ai\MobBehaviours::flyToward($this, $this->allayTarget->getPosition()->add(0, 0.5, 0), 0.3) < 1.5){
				$stack = $this->allayTarget->getItem();
				$take = min($stack->getCount(), $this->allayItem->getMaxStackSize() - $this->collectedCount());
				$this->collected[] = (clone $stack)->setCount($take);
				if($take >= $stack->getCount()){ $this->allayTarget->flagForDespawn(); }else{ $this->allayTarget->setStackSize($stack->getCount() - $take); }
				$this->allayTarget = null;
			}
			return;
		}
		if($owner === null){ parent::tickWandering($tickDiff); return; }
		$distance = \pocketmine\entity\ai\MobBehaviours::flyToward($this, $owner->getPosition()->add(0, 1.5, 0), $this->collected === [] && $owner->getPosition()->distanceSquared($this->getPosition()) < 36 ? 0.0 : 0.3);
		if($this->collected !== [] && $distance < 3){
			foreach($this->collected as $item){
				$this->getWorld()->dropItem($this->getPosition(), $item, $owner->getPosition()->subtractVector($this->getPosition())->normalize()->multiply(0.2));
			}
			$this->collected = [];
		}
	}
}

class ArmadilloMob extends GenericAnimalMob{
	private int $rolledTicks = 0;
	private int $scuteTicks = 0;
	private string $state = "unrolled";
	private function scute() : ?Item{ return \pocketmine\item\ExtraVanillaItems::get("minecraft:armadillo_scute"); }
	public function isRolledUp() : bool{ return $this->rolledTicks > 0; }
	private function setState(string $state, ?string $sound = null) : void{
		if($this->state === $state){ return; }
		$this->state = $state;
		$this->setSyncedActorProperty("minecraft:armadillo_state", $state);
		if($sound !== null){ $this->playNamedSound($sound); }
	}
	private function rollUp(int $ticks) : void{
		if($this->isOnGround() || $this->rolledTicks > 0){ $this->rolledTicks = max($this->rolledTicks, $ticks); }
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->rolledTicks > 0){ $source->setModifier(-$source->getFinalDamage() / 2, \pocketmine\event\entity\EntityDamageEvent::MODIFIER_ARMOR); }
		parent::attack($source);
		if($this->isAlive() && !$source->isCancelled() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent){ $this->rollUp(200); }
	}
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($held instanceof \pocketmine\item\Brush && !$this->isBaby() && ($scute = $this->scute()) !== null){
			$this->getWorld()->dropItem($this->getPosition()->add(0, 0.5, 0), $scute);
			if($player->hasFiniteResources()){ $held->applyDamage(16); $player->getInventory()->setItemInHand($held); }
			$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::MOB_ARMADILLO_BRUSH));
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && !$this->isBaby()){
			if($this->scuteTicks <= 0){ $this->scuteTicks = mt_rand(6000, 12000); }
			elseif(($this->scuteTicks -= $tickDiff) <= 0 && ($scute = $this->scute()) !== null){ $this->getWorld()->dropItem($this->getPosition(), $scute); $this->playNamedSound("mob.armadillo.scute_drop"); }
		}
		return $update;
	}
	protected function tickWandering(int $tickDiff) : void{
		// a sprinting player or an undead mob nearby makes it roll up
		if($this->ticksLived % 5 === 0){
			foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(7, 2, 7), $this) as $e){
				if(($e instanceof Player && $e->isSprinting() && !$e->isSpectator()) || $e instanceof Zombie || $e instanceof SkeletonMob){ $this->rollUp(100); break; }
			}
		}
		if($this->rolledTicks > 0){
			$this->rolledTicks -= $tickDiff;
			$this->getNavigator()->stop();
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			if($this->rolledTicks <= 0){ $this->rolledTicks = 0; $this->setState("unrolled", "mob.armadillo.unroll_finish"); return; }
			if($this->rolledTicks <= 30){ $this->setState("rolled_up_unrolling", "mob.armadillo.unroll_start"); return; }
			if($this->state === "unrolled" || $this->state === "rolled_up_unrolling"){ $this->setState("rolled_up", "mob.armadillo.roll"); return; }
			if($this->rolledTicks <= 80){
				$phase = $this->rolledTicks % 40;
				if($phase >= 5 && $phase < 10){ $this->setState("rolled_up_peeking", "mob.armadillo.peek"); }else{ $this->setState("rolled_up_relaxing"); }
			}
			return;
		}
		parent::tickWandering($tickDiff);
	}
	protected const ENTITY_ID = EntityIds::ARMADILLO;
	protected const DISPLAY_NAME = "Armadillo";
	protected const SPAWN_EGG_GETTER = "ARMADILLO_SPAWN_EGG";
	protected const HEIGHT = 0.7;
	protected const WIDTH = 0.65;
}

class AxolotlMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::AXOLOTL;
	protected const DISPLAY_NAME = "Axolotl";
	protected const SPAWN_EGG_GETTER = "AXOLOTL_SPAWN_EGG";
	protected const HEIGHT = 0.75;
	protected const WIDTH = 0.42;
	/** BetterPMMP: axolotls hunt fish, squid, drowned and guardians in water, and play dead (regeneration) when badly hurt */
	use \pocketmine\entity\ai\CombatAI { findCombatTarget as private findRevengeTarget; }
	protected function isNeutralMob() : bool{ return true; }
	protected function findCombatTarget() : ?\pocketmine\entity\Living{
		$target = $this->findRevengeTarget();
		if($target !== null || mt_rand(1, 8) !== 1){ return $target; }
		$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 8.0, fn(Entity $e) : bool => $e instanceof \pocketmine\entity\Living && $e->isAlive() && in_array($e::getNetworkTypeId(), [EntityIds::COD, EntityIds::SALMON, EntityIds::TROPICALFISH, EntityIds::PUFFERFISH, EntityIds::SQUID, EntityIds::GLOW_SQUID, EntityIds::DROWNED, EntityIds::GUARDIAN, EntityIds::ELDER_GUARDIAN], true) && \pocketmine\entity\ai\MobBehaviours::isInWater($e));
		return $found instanceof \pocketmine\entity\Living ? $found : null;
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive()){ $this->onCombatHurt($source); $this->onSwimmerHurt(); } }
	/** lies on its back and heals for 10 s; nobody attacks a dead axolotl */
	private int $playDeadTicks = 0;
	public function isPlayingDead() : bool{ return $this->playDeadTicks > 0; }
	/** on land it crawls (it can stay outside the water for a few minutes) */
	protected function constrainToWater() : void{
		$pos = $this->getPosition();
		if($this->isWaterAt($pos->x, $pos->y, $pos->z)){ parent::constrainToWater(); return; }
		$m = $this->getMotion(); $flat = max(0.001, sqrt($m->x * $m->x + $m->z * $m->z));
		$speed = min(0.05, $flat);
		$this->steer($m->x / $flat * $speed, $this->isOnGround() ? ($this->isCollidedHorizontally ? 0.3 : -0.08) : max(-0.6, $m->y - 0.08), $m->z / $flat * $speed, 1.0, 10.0);
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->playDeadTicks > 0){
			$pos = $this->getPosition();
			$this->steer(0.0, $this->isOnGround() ? 0.0 : ($this->isWaterAt($pos->x, $pos->y, $pos->z) ? -0.05 : -0.3), 0.0, 0.3, 0.0);
			if(($this->playDeadTicks -= $tickDiff) <= 0){ $this->playDeadTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::PLAYING_DEAD, false); }
			return;
		}
		$target = $this->updateCombatTarget($tickDiff);
		if($target === null || !\pocketmine\entity\ai\MobBehaviours::isInWater($target)){ parent::tickWandering($tickDiff); return; }
		$distance = \pocketmine\entity\ai\MobBehaviours::flyToward($this, $target->getPosition()->add(0, $target->getSize()->getHeight() / 2, 0), min(0.35, max(0.15, $this->getMovementSpeed())));
		if($distance < 1.8 && $this->meleeCooldown <= 0){ $this->meleeCooldown = 20; $this->broadcastAnimation(new \pocketmine\entity\animation\ArmSwingAnimation($this)); \pocketmine\entity\ai\MobBehaviours::hit($this, $target, $this->meleeDamage()); }
	}
	protected function onSwimmerHurt() : void{
		if($this->playDeadTicks === 0 && \pocketmine\entity\ai\MobBehaviours::isInWater($this) && $this->getHealth() < $this->getMaxHealth() / 2 && mt_rand(1, 3) === 1){ $this->playDeadTicks = 200; $this->setAnimationFlag(EntityMetadataFlags::PLAYING_DEAD, true); $this->combatTarget = null; $this->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::REGENERATION(), 200, 0)); $this->setMotion(new \pocketmine\math\Vector3(0, 0, 0)); }
	}
}

class BatMob extends GenericFlyingAnimalMob{
	protected const ENTITY_ID = EntityIds::BAT;
	protected const DISPLAY_NAME = "Bat";
	protected const SPAWN_EGG_GETTER = "BAT_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.9;
	/** BetterPMMP: bats hang upside down under solid blocks and fly off when a player comes close */
	private bool $resting = false;
	protected function tickWandering(int $tickDiff) : void{
		$pos = $this->getPosition();
		$world = $this->getWorld();
		$ceilingY = (int) floor($pos->y + $this->getSize()->getHeight() + 0.1);
		$ceiling = $ceilingY < $world->getMaxY() && $world->getBlockAt((int) floor($pos->x), $ceilingY, (int) floor($pos->z))->isSolid();
		if($this->resting){
			if(!$ceiling || \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 4.0, true) !== null || mt_rand(1, 400) === 1){
				$this->setResting(false);
			}else{
				$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
				return;
			}
		}elseif($ceiling && mt_rand(1, 80) === 1){
			$this->setResting(true);
			return;
		}
		parent::tickWandering($tickDiff);
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ $this->setResting(false); parent::attack($source); }
	private function setResting(bool $resting) : void{ if($this->resting !== $resting){ $this->resting = $resting; $this->networkPropertiesDirty = true; } }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::RESTING, $this->resting); }
}

class BeeMob extends GenericFlyingAnimalMob{
	protected const ENTITY_ID = EntityIds::BEE;
	protected const DISPLAY_NAME = "Bee";
	protected const SPAWN_EGG_GETTER = "BEE_SPAWN_EGG";
	protected const HEIGHT = 0.55;
	protected const WIDTH = 0.6;

	/** BetterPMMP: vanilla bee - collects nectar from flowers, pollinates crops on the way home, fills its hive with honey, stings when angry (and dies later). */
	private ?\pocketmine\math\Vector3 $hive = null;
	private ?\pocketmine\math\Vector3 $flower = null;
	private bool $nectar = false;
	private int $pollinateTicks = 0;
	private int $searchCooldown = 0;
	private int $angerTicks = 0;
	private ?int $angerTarget = null;
	private bool $stung = false;
	private int $stingDeathTicks = -1;
	private int $attackCooldown = 0;

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setNectar($nbt->getByte("HasNectar", 0) === 1);
		$this->stung = $nbt->getByte("HasStung", 0) === 1;
		if($this->stung){ $this->stingDeathTicks = mt_rand(600, 1200); }
		$hive = $nbt->getListTag("HivePos");
		if($hive !== null && $hive->count() === 3){ $v = $hive->getAllValues(); $this->hive = new \pocketmine\math\Vector3((int) $v[0], (int) $v[1], (int) $v[2]); }
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setByte("HasNectar", $this->nectar ? 1 : 0);
		$nbt->setByte("HasStung", $this->stung ? 1 : 0);
		if($this->hive !== null){ $nbt->setTag("HivePos", new \pocketmine\nbt\tag\ListTag([new \pocketmine\nbt\tag\IntTag((int) $this->hive->x), new \pocketmine\nbt\tag\IntTag((int) $this->hive->y), new \pocketmine\nbt\tag\IntTag((int) $this->hive->z)])); }
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::ANGRY, $this->angerTicks > 0);
		$properties->setInt(EntityMetadataProperties::MARK_VARIANT, $this->stung ? 1 : 0); // without a stinger
	}

	public function hasNectar() : bool{ return $this->nectar; }
	private function setNectar(bool $nectar) : void{ $this->nectar = $nectar; $this->setSyncedActorProperty("minecraft:has_nectar", $nectar); }
	public function getHivePosition() : ?\pocketmine\math\Vector3{ return $this->hive; }
	public function setHivePosition(?\pocketmine\math\Vector3 $pos) : void{ $this->hive = $pos?->floor(); }
	public function isAngry() : bool{ return $this->angerTicks > 0; }

	public function anger(Living $target, int $ticks = 500) : void{
		if($this->stung || ($target instanceof Player && ($target->isCreative() || $target->isSpectator()))){ return; }
		$this->angerTarget = $target->getId();
		$this->angerTicks = $ticks;
		$this->networkPropertiesDirty = true;
	}

	/** Angers every bee within 16 blocks (hive harvested or broken). */
	public static function angerAround(\pocketmine\math\Vector3 $pos, Living $target) : void{
		$world = $target->getWorld();
		foreach($world->getNearbyEntities(new \pocketmine\math\AxisAlignedBB($pos->x - 16, $pos->y - 16, $pos->z - 16, $pos->x + 16, $pos->y + 16, $pos->z + 16)) as $entity){
			if($entity instanceof self){ $entity->anger($target); }
		}
	}

	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		parent::attack($source);
		if(!$source->isCancelled() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Living && $this->isAlive()){
			$this->anger($damager);
			self::angerAround($this->location, $damager);
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->stingDeathTicks > 0 && ($this->stingDeathTicks -= $tickDiff) <= 0 && $this->isAlive()){
			$this->attack(new \pocketmine\event\entity\EntityDamageEvent($this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, 1000));
		}
		if($this->angerTicks > 0 && ($this->angerTicks -= $tickDiff) <= 0){ $this->angerTicks = 0; $this->angerTarget = null; $this->networkPropertiesDirty = true; }
		return $update;
	}

	private function flyTo(\pocketmine\math\Vector3 $target, float $speed) : float{
		$d = $target->subtractVector($this->location);
		$length = $d->length();
		if($length > 0.05){
			$s = min($speed, $length * 0.5) / $length;
			$this->steer($d->x * $s, $d->y * $s, $d->z * $s, 0.25, 20.0);
		}
		return $length;
	}

	protected function tickWandering(int $tickDiff) : void{
		$world = $this->getWorld();
		$this->attackCooldown = max(0, $this->attackCooldown - $tickDiff);
		// angry: chase and sting
		if($this->angerTicks > 0 && $this->angerTarget !== null){
			$target = $world->getEntity($this->angerTarget);
			if($target instanceof Living && $target->isAlive() && $target->getPosition()->distanceSquared($this->location) < 48 * 48 && !($target instanceof Player && ($target->isCreative() || $target->isSpectator()))){
				$distance = $this->flyTo($target->getPosition()->add(0, $target->getSize()->getHeight() * 0.5, 0), 0.3);
				if($distance < 1.4 && $this->attackCooldown === 0 && !$this->stung){
					$this->attackCooldown = 20;
					$this->swingArm();
					$ev = new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, 2);
					$target->attack($ev);
					if(!$ev->isCancelled()){
						$seconds = $world->getDifficulty() >= \pocketmine\world\World::DIFFICULTY_HARD ? 18 : ($world->getDifficulty() === \pocketmine\world\World::DIFFICULTY_NORMAL ? 10 : 0);
						if($seconds > 0){ $target->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::POISON(), $seconds * 20)); }
						$this->stung = true;
						$this->stingDeathTicks = mt_rand(600, 1200);
						$this->angerTicks = 0; $this->angerTarget = null; $this->networkPropertiesDirty = true;
					}
				}
				return;
			}
			$this->angerTicks = 0; $this->angerTarget = null; $this->networkPropertiesDirty = true;
		}
		$this->searchCooldown = max(0, $this->searchCooldown - $tickDiff);
		$hiveBlock = $this->hive !== null && $world->isChunkLoaded($this->hive->getFloorX() >> 4, $this->hive->getFloorZ() >> 4) ? $world->getBlock($this->hive) : null;
		if($this->hive !== null && $hiveBlock !== null && !$hiveBlock instanceof \pocketmine\block\VanillaBeehive){ $this->hive = null; $hiveBlock = null; }
		if($this->hive === null && $this->searchCooldown === 0){
			$this->hive = $this->findBlock(fn(\pocketmine\block\Block $b) : bool => $b instanceof \pocketmine\block\VanillaBeehive, 10, 5);
			$this->searchCooldown = 100;
		}
		$time = $world->getTimeOfDay();
		$goHome = $this->nectar || $time >= \pocketmine\world\World::TIME_NIGHT || $world->getWeather()->isRaining();
		if($goHome && $this->hive !== null){
			if($this->nectar && $this->ticksLived % 30 === 0){ $this->pollinateBelow(); }
			$front = $this->hive->add(0.5, 0.5, 0.5);
			if($this->flyTo($front, 0.18) < 1.6){
				$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
				if($this->nectar && $hiveBlock instanceof \pocketmine\block\VanillaBeehive){
					$hiveBlock->addHoney();
					$world->addSound($this->hive, new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::BLOCK_BEEHIVE_WORK));
					$this->setNectar(false);
				}
			}
			return;
		}
		if(!$this->nectar && !$goHome){
			if($this->flower === null && $this->searchCooldown === 0){
				$this->flower = $this->findBlock(fn(\pocketmine\block\Block $b) : bool => self::isFlower($b), 8, 3);
				$this->searchCooldown = $this->flower === null ? 120 : 20;
			}
			if($this->flower !== null){
				if(!self::isFlower($world->getBlock($this->flower))){ $this->flower = null; parent::tickWandering($tickDiff); return; }
				if($this->flyTo($this->flower->add(0.5, 0.6, 0.5), 0.15) < 0.8){
					$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
					$this->pollinateTicks += $tickDiff;
					if($this->pollinateTicks >= 200){ $this->setNectar(true); $this->flower = null; $this->pollinateTicks = 0; }
				}
				return;
			}
		}
		parent::tickWandering($tickDiff);
	}

	private static function isFlower(\pocketmine\block\Block $block) : bool{
		if($block instanceof \pocketmine\block\Flower){ return true; }
		if($block instanceof \pocketmine\block\DoublePlant){ $id = $block->getTypeId(); return in_array($id, [\pocketmine\block\BlockTypeIds::SUNFLOWER, \pocketmine\block\BlockTypeIds::LILAC, \pocketmine\block\BlockTypeIds::ROSE_BUSH, \pocketmine\block\BlockTypeIds::PEONY], true); }
		if($block instanceof \pocketmine\block\GenericBedrockBlock){ $n = $block->getBedrockName(); return str_contains($n, "petals") || str_contains($n, "wildflowers") || str_contains($n, "eyeblossom") || str_contains($n, "torchflower") || str_contains($n, "pitcher_plant") || str_contains($n, "flowering_azalea"); }
		return in_array($block->getTypeId(), [\pocketmine\block\BlockTypeIds::FLOWERING_AZALEA_LEAVES, \pocketmine\block\BlockTypeIds::TORCHFLOWER, \pocketmine\block\BlockTypeIds::PITCHER_PLANT, \pocketmine\block\BlockTypeIds::PINK_PETALS], true);
	}

	/** Grows one crop below the bee (up to 3 blocks), like vanilla pollination. */
	private function pollinateBelow() : void{
		$world = $this->getWorld();
		for($dy = 1; $dy <= 3; ++$dy){
			$pos = $this->location->subtract(0, $dy, 0)->floor();
			$block = $world->getBlock($pos);
			if($block instanceof \pocketmine\block\Crops && $block->getAge() < \pocketmine\block\Crops::MAX_AGE){
				$world->setBlock($pos, $block->setAge($block->getAge() + 1));
				return;
			}
			if($block->isSolid()){ return; }
		}
	}

	/** @param \Closure(\pocketmine\block\Block) : bool $match */
	private function findBlock(\Closure $match, int $radius, int $height) : ?\pocketmine\math\Vector3{
		$world = $this->getWorld();
		$base = $this->location->floor();
		$best = null; $bestDistance = PHP_INT_MAX;
		for($x = -$radius; $x <= $radius; ++$x){ for($z = -$radius; $z <= $radius; ++$z){
			$bx = $base->getFloorX() + $x; $bz = $base->getFloorZ() + $z;
			if(!$world->isChunkLoaded($bx >> 4, $bz >> 4)){ continue; }
			for($y = -$height; $y <= $height; ++$y){
				$by = $base->getFloorY() + $y;
				if(!$world->isInWorld($bx, $by, $bz)){ continue; }
				$d = $x * $x + $y * $y + $z * $z;
				if($d < $bestDistance && $match($world->getBlockAt($bx, $by, $bz))){ $best = new \pocketmine\math\Vector3($bx, $by, $bz); $bestDistance = $d; }
			}
		} }
		return $best;
	}
}

class BlazeMob extends GenericHostileFlyingMob{
	private int $burstCooldown = 60;
	private int $burstLeft = 0;
	private int $shotDelay = 0;
	private bool $charged = false;
	private int $offsetTicks = 0;
	private float $heightOffset = 0.5;
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent && $source->getChild() instanceof \pocketmine\entity\projectile\Snowball){ $source->setBaseDamage(3); }
		parent::attack($source);
	}
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && $this->ticksLived % 20 === 0 && ($this->isUnderwater() || $this->getWorld()->getWeather()->isRainingAt($this->getPosition()->getFloorX(), (int) ($this->getPosition()->y + 1), $this->getPosition()->getFloorZ()))){
			$this->attack(new \pocketmine\event\entity\EntityDamageEvent($this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, 1));
		}
		return $update;
	}
	private function setCharged(bool $charged) : void{ if($this->charged !== $charged){ $this->charged = $charged; $this->networkPropertiesDirty = true; } }
	/** burns while it is about to shoot */
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::ONFIRE, $this->charged);
		$properties->setGenericFlag(EntityMetadataFlags::CHARGED, $this->charged);
	}
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->nearestSurvivalPlayer(48);
		if($target === null || !$this->seesPlayer($target)){
			$this->burstLeft = 0;
			$this->setCharged(false);
			GenericFreeMotionMob::tickWandering($tickDiff);
			return;
		}
		if(($this->offsetTicks -= $tickDiff) <= 0){ $this->offsetTicks = 100; $this->heightOffset = 0.5 + mt_rand(-300, 300) / 100; }
		$pos = $this->getPosition();
		$d = $target->getPosition()->subtractVector($pos);
		$flat = max(0.1, sqrt($d->x * $d->x + $d->z * $d->z));
		// vanilla: rises until it is above its target, sinks slowly otherwise
		$dy = $target->getEyePos()->y > $pos->y + $this->getEyeHeight() + $this->heightOffset - 2 ? 0.15 : -0.05;
		$pace = $flat > 12 ? 0.15 : ($flat < 5 ? -0.08 : 0.0);
		$this->steer($d->x / $flat * $pace, $dy, $d->z / $flat * $pace, 0.15, 0.0);
		$this->faceEntity($target);
		$this->burstCooldown = max(0, $this->burstCooldown - $tickDiff);
		$this->shotDelay = max(0, $this->shotDelay - $tickDiff);
		if($this->burstLeft === 0 && $this->burstCooldown === 0){ $this->burstLeft = 3; $this->shotDelay = 60; $this->setCharged(true); }
		if($this->burstLeft > 0 && $this->shotDelay === 0){
			$this->shootFireball($target, false, 0.9, 0.05);
			$this->shotDelay = 6;
			if(--$this->burstLeft === 0){ $this->burstCooldown = 100; $this->setCharged(false); }
		}
	}
	public function isFireProof() : bool{ return true; }
	protected const ENTITY_ID = EntityIds::BLAZE;
	protected const DISPLAY_NAME = "Blaze";
	protected const SPAWN_EGG_GETTER = "BLAZE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class BoggedMob extends GenericRangedHostileMob{
	protected function decorateArrow(\pocketmine\entity\projectile\Arrow $arrow) : void{ $arrow->setHitEffect(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::POISON(), 80)); }
	protected const ENTITY_ID = EntityIds::BOGGED;
	protected const DISPLAY_NAME = "Bogged";
	protected const SPAWN_EGG_GETTER = "BOGGED_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

/**
 * BetterPMMP: vanilla breeze - hops around (up to ~3 blocks) and shoots wind
 * charges at players within 16 blocks every 2 s; projectiles bounce off it
 * (only wind charges and melee hurt), no fall damage, drops 1-2 breeze rods.
 */
class BreezeMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::BREEZE;
	protected const DISPLAY_NAME = "Breeze";
	protected const SPAWN_EGG_GETTER = "BREEZE_SPAWN_EGG";
	protected const HEIGHT = 1.77;
	protected const WIDTH = 0.6;
	private int $shootCooldown = 20;
	private int $aimTicks = 0;
	private int $hopCooldown = 20;
	private int $inhaleTicks = 0;
	private bool $leaping = false;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->setMaxHealth(30); if($this->getHealth() > 30){ $this->setHealth(30); } }
	protected function showsCombatTarget() : bool{ return true; }
	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($source->getCause() === \pocketmine\event\entity\EntityDamageEvent::CAUSE_PROJECTILE && $source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent
			&& !$source->getChild() instanceof \pocketmine\entity\projectile\WindCharge){
			$source->cancel(); // arrows, tridents and snowballs are deflected
			$child = $source->getChild();
			if($child !== null){ $m = $child->getMotion(); $child->setMotion(new \pocketmine\math\Vector3(-$m->x * 0.5, 0.3, -$m->z * 0.5)); $this->playNamedSound("mob.breeze.deflect"); }
		}
		parent::attack($source);
	}
	public function getDrops() : array{ return ($rod = \pocketmine\item\ExtraVanillaItems::get("minecraft:breeze_rod")) !== null ? [$rod->setCount(mt_rand(1, 2))] : []; }
	public function getXpDropAmount() : int{ return 10; }
	private function setAiming(bool $aiming) : void{ $this->aimTicks = $aiming ? 1 : 0; $this->setAnimationFlag(EntityMetadataFlags::FACING_TARGET_TO_RANGE_ATTACK, $aiming); }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->findTarget($tickDiff);
		$this->shootCooldown = max(0, $this->shootCooldown - $tickDiff);
		$this->hopCooldown = max(0, $this->hopCooldown - $tickDiff);
		if($this->leaping){
			if($this->isOnGround()){
				$this->leaping = false;
				$this->hopCooldown = 10;
				$this->setAnimationFlag(EntityMetadataFlags::JUMP_GOAL_JUMP, false);
				$this->playNamedSound("mob.breeze.land");
			}
			return;
		}
		if($target === null){
			if($this->aimTicks > 0){ $this->setAiming(false); }
			$this->inhaleTicks = 0;
			GenericVanillaMob::tickWandering($tickDiff);
			return;
		}
		$this->faceTarget($target);
		$this->getNavigator()->stop();
		// 0.75 s of breathing in, shot, 0.2 s of breathing out
		if($this->aimTicks > 0){
			$before = $this->aimTicks;
			$this->aimTicks += $tickDiff;
			if($before <= 15 && $this->aimTicks > 15){ $this->shootAt($target); }
			if($this->aimTicks > 19){ $this->setAiming(false); $this->shootCooldown = 10 + mt_rand(0, 20); }
			return;
		}
		if($this->inhaleTicks > 0){
			if(($this->inhaleTicks += $tickDiff) > 10){ $this->inhaleTicks = 0; $this->leap($target); }
			return;
		}
		$distance = $target->getPosition()->distanceSquared($this->getPosition());
		if($this->shootCooldown === 0 && $distance <= 16 * 16 && $this->isOnGround() && $this->canSeeEntity($target)){
			$this->setAiming(true);
			$this->playNamedSound("mob.breeze.charge");
		}elseif($this->hopCooldown === 0 && $this->isOnGround()){
			$this->inhaleTicks = 1;
			$this->setAnimationFlag(EntityMetadataFlags::JUMP_GOAL_JUMP, true);
			$this->playNamedSound("mob.breeze.inhale");
		}
	}
	private function shootAt(Living $target) : void{
		$eye = $this->getPosition()->add(0, 1.2, 0);
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.5, 0)->subtractVector($eye);
		if($aim->lengthSquared() < 0.01){ return; }
		$charge = new \pocketmine\entity\projectile\BreezeWindCharge(Location::fromObject($eye->addVector($aim->normalize()->multiply(0.8)), $this->getWorld()), $this);
		$charge->setMotion($aim->normalize()->multiply(0.7));
		$charge->spawnToAll();
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SHOOT);
	}
	/** a high leap to a spot 4-8 blocks from the target */
	private function leap(Living $target) : void{
		$angle = deg2rad(mt_rand(0, 359)); $radius = mt_rand(40, 80) / 10;
		$goal = $target->getPosition()->add(cos($angle) * $radius, 0, sin($angle) * $radius);
		$d = $goal->subtractVector($this->getPosition()); $flat = max(0.1, sqrt($d->x * $d->x + $d->z * $d->z));
		$speed = min(0.75, $flat / 16);
		$this->leaping = true;
		$this->setMotion(new \pocketmine\math\Vector3($d->x / $flat * $speed, 0.65 + min(0.35, $flat / 40), $d->z / $flat * $speed));
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::JUMP);
	}
}

class CamelMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	/** BetterPMMP: camels sit down to rest and dash (55 ticks of cooldown) when their rider jumps */
	use \pocketmine\entity\riding\MountableAnimalTrait { tickWandering as private mountTickWandering; syncNetworkData as private syncMount; }
	private bool $sitting = false;
	private int $poseTicks = 0;
	private int $dashCooldown = 0;
	private function setSitting(bool $sitting) : void{
		if($this->sitting === $sitting){ return; }
		$this->sitting = $sitting;
		$this->poseTicks = 0;
		$this->getNavigator()->stop();
		$this->networkPropertiesDirty = true;
		$this->playNamedSound($sitting ? "mob.camel.sit" : "mob.camel.stand");
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		$this->syncMount($properties);
		$properties->setGenericFlag(EntityMetadataFlags::TAMED, true);
		$properties->setGenericFlag(EntityMetadataFlags::SITTING, $this->sitting);
		$properties->setGenericFlag(EntityMetadataFlags::HAS_DASH_COOLDOWN, $this->dashCooldown > 0);
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if(!$source->isCancelled()){ $this->setSitting(false); } }
	protected function tickWandering(int $tickDiff) : void{
		$this->poseTicks += $tickDiff;
		if($this->dashCooldown > 0 && ($this->dashCooldown -= $tickDiff) <= 0){ $this->dashCooldown = 0; $this->networkPropertiesDirty = true; $this->playNamedSound("mob.camel.dash_ready"); }
		$driver = \pocketmine\entity\riding\RidingManager::getDriver($this);
		if($driver !== null){
			$this->setSitting(false);
			if($this->driverJumping && $this->dashCooldown === 0 && $this->isControlledByDriver() && $this->isOnGround()){
				$this->dashCooldown = 55;
				$this->networkPropertiesDirty = true;
				$this->playNamedSound("mob.camel.dash");
				if(!$this->isClientDriven()){
					$yaw = deg2rad($this->driverYaw);
					$this->setMotion(new \pocketmine\math\Vector3(-sin($yaw) * 1.4, 0.45, cos($yaw) * 1.4));
					return;
				}
			}
			$this->mountTickWandering($tickDiff);
			return;
		}
		if($this->sitting){
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			if($this->isPanicking() || $this->getLeashHolder() !== null || $this->getLoveTicks() > 0 || ($this->poseTicks > 400 && mt_rand(1, 400) === 1)){ $this->setSitting(false); }
			return;
		}
		if($this->poseTicks < 40){ $m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0)); return; } // still getting up
		if($this->poseTicks > 400 && mt_rand(1, 800) === 1 && $this->isOnGround() && !$this->isPanicking() && $this->getLeashHolder() === null && $this->getLoveTicks() === 0){ $this->setSitting(true); return; }
		$this->mountTickWandering($tickDiff);
	}
	protected function mountKind() : string{ return "camel"; }
	protected const ENTITY_ID = EntityIds::CAMEL;
	protected const DISPLAY_NAME = "Camel";
	protected const SPAWN_EGG_GETTER = "CAMEL_SPAWN_EGG";
	protected const HEIGHT = 1.7;
	protected const WIDTH = 2.375;
}

class CamelHuskMob extends GenericHostileMob implements \pocketmine\entity\riding\Rideable{
	/** BetterPMMP: undead camel of the desert; spawns carrying a husk (front, with an iron spear) and a parched (back) */
	use \pocketmine\entity\riding\RideableTrait;
	protected const ENTITY_ID = EntityIds::CAMEL_HUSK;
	protected const DISPLAY_NAME = "Camel Husk";
	protected const SPAWN_EGG_GETTER = "CAMEL_HUSK_SPAWN_EGG";
	protected const HEIGHT = 2.375;
	protected const WIDTH = 1.7;
	public function getMaxRiders() : int{ return 2; }
	public function getSeatPosition(int $seat) : \pocketmine\math\Vector3{ return new \pocketmine\math\Vector3(0, 2.6, $seat === 0 ? 0.5 : -0.5); }
	public function isControlledByDriver() : bool{ return false; }
	protected function initEntity(CompoundTag $nbt) : void{ $this->setMaxHealth(32); parent::initEntity($nbt); }
}

class CatMob extends GenericFelineMob implements TameablePet{
	protected function preyIds() : array{ return [EntityIds::RABBIT, EntityIds::TURTLE]; }
	protected function hunts() : bool{ return !$this->isTamed(); }
	protected const ENTITY_ID = EntityIds::CAT;
	use TameableTrait;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initTameable($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveTameable(parent::saveNBT()); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $this->syncTameable($properties); }
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{ return $this->tameableInteract($player) ?? parent::onInteract($player, $clickPos); }
	protected function tickWandering(int $tickDiff) : void{ if(!$this->tickPet($tickDiff)){ parent::tickWandering($tickDiff); } }
	protected function getTamingItems() : array{ return [VanillaItems::RAW_FISH(), VanillaItems::RAW_SALMON()]; }
	protected function getTameChance() : int{ return 3; }
	protected const DISPLAY_NAME = "Cat";
	protected const SPAWN_EGG_GETTER = "CAT_SPAWN_EGG";
	protected const HEIGHT = 0.6;
	protected const WIDTH = 0.7;
}

class CaveSpiderMob extends GenericSpiderMob{
	protected const ENTITY_ID = EntityIds::CAVE_SPIDER;
	protected const DISPLAY_NAME = "CaveSpider";
	protected const SPAWN_EGG_GETTER = "CAVE_SPIDER_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.7;
}

class CodMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::COD;
	protected const DISPLAY_NAME = "Cod";
	protected const SPAWN_EGG_GETTER = "COD_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.3;
}

/**
 * BetterPMMP: vanilla creaking - stands still while any player looks at it,
 * otherwise stalks and hits for 3. One called by a creaking heart cannot be
 * hurt (hits make the heart grow resin) and crumbles at day or when its heart
 * is broken; one from a spawn egg is an ordinary mob.
 */
class CreakingMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::CREAKING;
	protected const DISPLAY_NAME = "Creaking";
	protected const SPAWN_EGG_GETTER = "CREAKING_SPAWN_EGG";
	protected const HEIGHT = 2.7;
	protected const WIDTH = 0.9;
	private ?\pocketmine\math\Vector3 $heart = null;
	private bool $frozen = false;
	private int $hitCooldown = 0;
	private bool $hunting = false;
	private int $crumbleTicks = 0;
	private int $swayTicks = 0;
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::FIRE_IMMUNE, true); }
	public function linkHeart(?\pocketmine\math\Vector3 $heart) : void{ $this->heart = $heart; }
	/** a heart's creaking is not saved: the heart calls a new one */
	public function canSaveWithChunk() : bool{ return $this->heart === null && parent::canSaveWithChunk(); }
	protected function burnsInDaylight() : bool{ return false; }
	private function heartBlock() : ?\pocketmine\block\VanillaCreakingHeart{
		if($this->heart === null){ return null; }
		$block = $this->getWorld()->getBlock($this->heart);
		return $block instanceof \pocketmine\block\VanillaCreakingHeart ? $block : null;
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->heart !== null && $source->getCause() !== \pocketmine\event\entity\EntityDamageEvent::CAUSE_VOID){
			$heart = $this->heartBlock();
			if($heart !== null){
				$source->cancel();
				if($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && $this->hitCooldown === 0){
					$this->hitCooldown = 10;
					$this->swayTicks = 6;
					$this->setSyncedActorProperty("minecraft:creaking_swaying_ticks", 6);
					$this->playNamedSound("mob.creaking.sway");
					$heart->onCreakingHurt();
				}
				return;
			}
		}
		parent::attack($source);
	}
	public function getDrops() : array{ return []; }
	public function getXpDropAmount() : int{ return $this->heart === null ? 5 : 0; }
	private function isWatched() : bool{
		$pos = $this->getPosition()->add(0, 1.5, 0);
		foreach($this->getWorld()->getPlayers() as $player){
			if(!$player->isAlive() || $player->isSpectator() || $player->getPosition()->distanceSquared($pos) > 32 * 32){ continue; }
			$eye = $player->getEyePos();
			$to = $pos->subtractVector($eye);
			$len = $to->length();
			if($len < 0.01){ return true; }
			if($player->getDirectionVector()->dot($to->divide($len)) > 0.8 && $this->canSeeEntity($player)){ return true; }
		}
		return false;
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->hitCooldown = max(0, $this->hitCooldown - $tickDiff);
		if($this->crumbleTicks > 0){
			// its heart is gone: it twitches for 2 s and falls apart
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			$before = $this->crumbleTicks; $this->crumbleTicks -= $tickDiff;
			if($before > 10 && $this->crumbleTicks <= 10){ $this->setSyncedActorProperty("minecraft:creaking_state", "crumbling"); }
			if($this->crumbleTicks <= 0){ $this->heart = null; $this->kill(); }
			return;
		}
		if($this->heart !== null && $this->heartBlock() === null){
			$this->crumbleTicks = 45;
			$this->getNavigator()->stop();
			$this->setSyncedActorProperty("minecraft:creaking_state", "twitching");
			$this->playNamedSound("mob.creaking.twitch");
			return;
		}
		if($this->swayTicks > 0){ $this->swayTicks = max(0, $this->swayTicks - $tickDiff); $this->setSyncedActorProperty("minecraft:creaking_swaying_ticks", $this->swayTicks); }
		$watched = $this->isWatched();
		$hunting = $watched || $this->getCombatTarget() !== null;
		if($hunting !== $this->hunting){ $this->hunting = $hunting; $this->playNamedSound($hunting ? "mob.creaking.activate" : "mob.creaking.deactivate"); }
		if($watched !== $this->frozen){
			$this->frozen = $watched;
			$this->setAnimationFlag(EntityMetadataFlags::BODY_ROTATION_BLOCKED, $watched);
			$this->playNamedSound($watched ? "mob.creaking.freeze" : "mob.creaking.unfreeze");
		}
		$this->setSyncedActorProperty("minecraft:creaking_state", $watched ? "hostile_observed" : ($hunting ? "hostile_unobserved" : "neutral"));
		if($this->frozen){
			$this->getNavigator()->stop();
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			return;
		}
		parent::tickWandering($tickDiff);
	}
}

class CreeperMob extends GenericCreeperMob{
	protected const ENTITY_ID = EntityIds::CREEPER;
	protected const DISPLAY_NAME = "Creeper";
	protected const SPAWN_EGG_GETTER = "CREEPER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class DolphinMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::DOLPHIN;
	protected const DISPLAY_NAME = "Dolphin";
	protected const SPAWN_EGG_GETTER = "DOLPHIN_SPAWN_EGG";
	protected const HEIGHT = 0.9;
	protected const WIDTH = 0.6;
	/** BetterPMMP: dolphins fight back (and their pod with them) */
	use \pocketmine\entity\ai\CombatAI { findCombatTarget as private findRevengeTarget; }
	protected function isNeutralMob() : bool{ return true; }
	protected function findCombatTarget() : ?\pocketmine\entity\Living{
		return $this->findRevengeTarget();
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive()){ $this->onCombatHurt($source); $this->onSwimmerHurt(); } }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->updateCombatTarget($tickDiff);
		if($target === null || !\pocketmine\entity\ai\MobBehaviours::isInWater($target)){ parent::tickWandering($tickDiff); return; }
		$distance = \pocketmine\entity\ai\MobBehaviours::flyToward($this, $target->getPosition()->add(0, $target->getSize()->getHeight() / 2, 0), min(0.35, max(0.15, $this->getMovementSpeed())));
		if($distance < 1.8 && $this->meleeCooldown <= 0){ $this->meleeCooldown = 20; $this->broadcastAnimation(new \pocketmine\entity\animation\ArmSwingAnimation($this)); \pocketmine\entity\ai\MobBehaviours::hit($this, $target, $this->meleeDamage()); }
	}
	protected function onSwimmerHurt() : void{
		$target = $this->getCombatTarget();
		if($target === null){ return; }
		foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(10, 5, 10), $this) as $entity){ if($entity instanceof self && $entity->getCombatTarget() === null){ $entity->angerAt($target); } }
	}
}

class DonkeyMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\MountableAnimalTrait;
	protected function mountKind() : string{ return "horse"; }
	protected const ENTITY_ID = EntityIds::DONKEY;
	protected const DISPLAY_NAME = "Donkey";
	protected const SPAWN_EGG_GETTER = "DONKEY_SPAWN_EGG";
	protected const HEIGHT = 1.4;
	protected const WIDTH = 1.6;
}

class DrownedMob extends GenericHostileMob{
	/** BetterPMMP: vanilla drowned - 15 % carry a trident and throw it from up to 20 blocks (every 2 s); the thrown trident cannot be picked up, 8.5 % drop theirs */
	private bool $hasTrident = false;
	private int $throwCooldown = 40;
	protected function burnsInDaylight() : bool{ return !$this->isUnderwater(); }
	public function canBreathe() : bool{ return true; }
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $tag = $nbt->getTag("BetterPMMPTrident"); $this->hasTrident = $tag instanceof \pocketmine\nbt\tag\ByteTag ? $tag->getValue() === 1 : mt_rand(0, 99) < 15; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPTrident", $this->hasTrident ? 1 : 0); }
	public function hasTrident() : bool{ return $this->hasTrident; }
	public function getDrops() : array{ $drops = parent::getDrops(); if($this->hasTrident && mt_rand(0, 999) < 85){ $drops[] = VanillaItems::TRIDENT()->setDamage(mt_rand(0, 200)); } return $drops; }
	protected function shownHandItem() : ?Item{ return $this->hasTrident ? VanillaItems::TRIDENT() : null; }
	protected function tickWandering(int $tickDiff) : void{
		$this->throwCooldown = max(0, $this->throwCooldown - $tickDiff);
		$target = $this->hasTrident ? $this->findTarget($tickDiff) : null;
		if($target !== null && ($d = $target->getPosition()->subtractVector($this->getPosition()))->lengthSquared() > 9 && $d->lengthSquared() < 20 * 20 && $this->canSeeEntity($target)){
			$this->getNavigator()->stop();
			$this->faceTarget($target);
			$this->setAnimationFlag(EntityMetadataFlags::FACING_TARGET_TO_RANGE_ATTACK, true);
			if($this->throwCooldown === 0){
				$this->throwCooldown = 40;
				$eye = $this->getPosition()->add(0, 1.5, 0);
				$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.6, 0)->subtractVector($eye);
				$flat = sqrt($aim->x * $aim->x + $aim->z * $aim->z);
				$trident = new \pocketmine\entity\projectile\MobTrident(Location::fromObject($eye, $this->getWorld()), VanillaItems::TRIDENT(), $this);
				$trident->setMotion((new \pocketmine\math\Vector3($aim->x, $aim->y + $flat * 0.15, $aim->z))->normalize()->multiply(1.6));
				$trident->spawnToAll();
				$this->swingArm();
				$this->getWorld()->addSound($eye, new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ITEM_TRIDENT_THROW));
			}
			return;
		}
		$this->setAnimationFlag(EntityMetadataFlags::FACING_TARGET_TO_RANGE_ATTACK, false);
		parent::tickWandering($tickDiff);
	}
	protected const ENTITY_ID = EntityIds::DROWNED;
	protected const DISPLAY_NAME = "Drowned";
	protected const SPAWN_EGG_GETTER = "DROWNED_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class EnderDragonMob extends GenericHostileFlyingMob{
	protected const ENTITY_ID = EntityIds::ENDER_DRAGON;
	protected const DISPLAY_NAME = "Ender Dragon";
	protected const SPAWN_EGG_GETTER = "ENDER_DRAGON_SPAWN_EGG";
	protected const HEIGHT = 4.0;
	protected const WIDTH = 13.0;

	private const PHASE_HOLDING = 0;
	private const PHASE_STRAFE = 1;
	private const PHASE_APPROACH = 2;
	private const PHASE_LANDING = 3;
	private const PHASE_TAKEOFF = 4;
	private const PHASE_FLAMING = 5;
	private const PHASE_SCANNING = 6;
	private const PHASE_ATTACKING = 7;
	private const PHASE_CHARGE = 8;
	private const PHASE_DYING = 9;

	/** top of the bedrock pillar in the middle of the exit portal */
	private const PODIUM_Y = 69.0;

	private int $phase = self::PHASE_HOLDING;
	private int $phaseTicks = 0;
	/** 12 points around the island (30 degrees apart, 60 blocks out) */
	private int $waypoint = 0;
	private bool $clockwise = false;
	private ?\pocketmine\math\Vector3 $goal = null;
	private ?Player $prey = null;
	private int $fireballCharge = 0;
	private int $flameCount = 0;
	private float $sittingDamage = 0.0;
	private int $healTicks = 0;
	private int $contactTicks = 0;
	private int $dyingTicks = 0;
	private int $growlTicks = 100;
	private float $wing = 0.0;
	private float $turn = 0.0;
	private float $velX = 0.0;
	private float $velY = 0.0;
	private float $velZ = 0.0;
	private bool $mayDie = false;

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth(200);
		if(!$nbt->getTag("Health")){
			$this->setHealth(200);
		}
		$this->keepMovement = true; // flies through the pillars like vanilla
		$this->waypoint = mt_rand(0, 11);
	}

	public function canSaveWithChunk() : bool{ return true; }
	public function getXpDropAmount() : int{ return 0; }
	public function isFireProof() : bool{ return true; }
	public function canBreathe() : bool{ return true; }
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return false; }
	public function knockBack(float $x, float $z, float $force = self::DEFAULT_KNOCKBACK_FORCE, ?float $verticalLimit = self::DEFAULT_KNOCKBACK_VERTICAL_LIMIT) : void{}

	private function isPerched() : bool{ return $this->phase === self::PHASE_FLAMING || $this->phase === self::PHASE_SCANNING || $this->phase === self::PHASE_ATTACKING; }

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::SITTING, $this->isPerched());
		$properties->setGenericFlag(EntityMetadataFlags::FIRE_IMMUNE, true);
	}

	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		$cause = $source->getCause();
		if($this->phase === self::PHASE_DYING || in_array($cause, [\pocketmine\event\entity\EntityDamageEvent::CAUSE_FALL, \pocketmine\event\entity\EntityDamageEvent::CAUSE_SUFFOCATION, \pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, \pocketmine\event\entity\EntityDamageEvent::CAUSE_FIRE, \pocketmine\event\entity\EntityDamageEvent::CAUSE_FIRE_TICK, \pocketmine\event\entity\EntityDamageEvent::CAUSE_LAVA], true)){
			$source->cancel();
			return;
		}
		// vanilla: explosions only hurt the dragon when they come from players' beds/crystals near it; ignore stray TNT
		if(($cause === \pocketmine\event\entity\EntityDamageEvent::CAUSE_BLOCK_EXPLOSION || $cause === \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_EXPLOSION) && !($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && $source->getDamager() instanceof Player)){
			$source->setBaseDamage($source->getBaseDamage() * 0.25);
		}
		if($this->isPerched() && $source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent && $source->getChild() instanceof \pocketmine\entity\projectile\Arrow){
			$source->getChild()->setOnFire(1); // arrows burn up on a sitting dragon
			$source->cancel();
			return;
		}
		parent::attack($source);
		if(!$source->isCancelled() && $this->isPerched()){
			$this->sittingDamage += $source->getFinalDamage();
			if($this->sittingDamage > 0.25 * $this->getMaxHealth()){
				$this->sittingDamage = 0.0;
				$this->setPhase(self::PHASE_TAKEOFF);
			}
		}
	}

	/** The last hit does not kill it on the spot: the dragon flies back to the portal and dies there. */
	public function setHealth(float $amount) : void{
		if($amount <= 0 && !$this->mayDie && $this->isAlive() && $this->fight() !== null){
			parent::setHealth(1);
			if($this->phase !== self::PHASE_DYING){ $this->setPhase(self::PHASE_DYING); }
			return;
		}
		parent::setHealth($amount);
	}

	private function fight() : ?\pocketmine\world\EndDragonFight{
		return \pocketmine\world\EndDragonFight::isEndWorld($this->getWorld()) ? \pocketmine\world\EndDragonFight::get($this->getWorld()) : null;
	}

	private function setPhase(int $phase) : void{
		$this->phase = $phase;
		$this->phaseTicks = 0;
		$this->goal = null;
		$this->fireballCharge = 0;
		$this->networkPropertiesDirty = true;
		if($this->isPerched()){ $this->velX = $this->velY = $this->velZ = 0.0; $this->turn = 0.0; }
	}

	/** Nearest player on the main island the dragon may attack. */
	private function nearestPlayer(float $range) : ?Player{
		$best = null;
		$bestDistance = $range * $range;
		foreach($this->getWorld()->getPlayers() as $player){
			if(!$player->isAlive() || $player->isCreative() || $player->isSpectator()){
				continue;
			}
			$p = $player->getPosition();
			if($p->x * $p->x + $p->z * $p->z > 75 * 75){
				continue; // the dragon stays over the island (its chunks are kept loaded)
			}
			$distance = $player->getPosition()->distanceSquared($this->getPosition());
			if($distance < $bestDistance){
				$best = $player;
				$bestDistance = $distance;
			}
		}
		return $best;
	}

	private static function wrap(float $angle) : float{
		$angle = fmod($angle, 360.0);
		return $angle >= 180.0 ? $angle - 360.0 : ($angle < -180.0 ? $angle + 360.0 : $angle);
	}

	/** Where the snout points; the dragon's yaw is turned by 180 degrees compared to other mobs. */
	private function heading() : \pocketmine\math\Vector3{ $yaw = deg2rad($this->getLocation()->yaw); return new \pocketmine\math\Vector3(sin($yaw), 0, -cos($yaw)); }
	private function headPosition() : \pocketmine\math\Vector3{ return $this->getPosition()->addVector($this->heading()->multiply(6.5))->add(0, $this->isPerched() ? 0.0 : 1.0, 0); }

	/** One tick of vanilla dragon flight: it always moves the way it looks and swings around in wide arcs. */
	private function flyTowards(\pocketmine\math\Vector3 $goal, float $speed, float $turnFactor = 0.7) : float{
		$pos = $this->getPosition();
		$dx = $goal->x - $pos->x; $dy = $goal->y - $pos->y; $dz = $goal->z - $pos->z;
		$distanceSquared = $dx * $dx + $dy * $dy + $dz * $dz;
		$flat = sqrt($dx * $dx + $dz * $dz);
		$climb = $flat > 0 ? max(-$speed, min($speed, $dy / $flat)) : $dy;
		$this->velY += $climb * 0.01;
		$yaw = self::wrap($this->getLocation()->yaw);
		$rad = deg2rad($yaw);
		$look = new \pocketmine\math\Vector3(sin($rad), $this->velY, -cos($rad)); $look = $look->divide(max(0.001, $look->length()));
		$distance = max(0.001, sqrt($distanceSquared));
		$ahead = max(0.0, (($look->x * $dx + $look->y * $dy + $look->z * $dz) / $distance + 0.5) / 1.5);
		if(abs($dx) > 0.00001 || abs($dz) > 0.00001){
			$wanted = max(-50.0, min(50.0, self::wrap(180.0 - rad2deg(atan2($dx, $dz)) - $yaw)));
			$pace = sqrt($this->velX * $this->velX + $this->velZ * $this->velZ) + 1.0;
			$this->turn = $this->turn * 0.8 + $wanted * ($turnFactor / min($pace, 40.0) / $pace);
			$yaw += $this->turn * 0.1;
		}
		$near = 2.0 / ($distanceSquared + 1.0);
		$push = 0.06 * ($ahead * $near + (1.0 - $near));
		$rad = deg2rad($yaw);
		$this->velX += sin($rad) * $push;
		$this->velZ -= cos($rad) * $push;
		$this->setMotion(new \pocketmine\math\Vector3($this->velX, $this->velY, $this->velZ));
		$length = max(0.001, sqrt($this->velX ** 2 + $this->velY ** 2 + $this->velZ ** 2));
		$keep = 0.8 + 0.15 * (($this->velX * $look->x + $this->velY * $look->y + $this->velZ * $look->z) / $length + 1.0) / 2.0;
		$this->velX *= $keep; $this->velY *= 0.91; $this->velZ *= $keep;
		$this->setRotation($yaw < 0 ? $yaw + 360.0 : $yaw, 0.0);
		return $distanceSquared;
	}

	private function ringPoint(int $index) : \pocketmine\math\Vector3{
		$angle = 2 * M_PI * $index / 12;
		return new \pocketmine\math\Vector3(cos($angle) * 60, 73 + mt_rand(0, 200) / 10, sin($angle) * 60);
	}

	private function nearestRingIndex(\pocketmine\math\Vector3 $to) : int{ return (((int) round(atan2($to->z, $to->x) / (2 * M_PI) * 12)) % 12 + 12) % 12; }

	protected function tickWandering(int $tickDiff) : void{
		if(!$this->isAlive()){
			return;
		}
		$this->phaseTicks += $tickDiff;
		$crystals = $this->fight()?->getPillarCrystals() ?? [];
		$this->tickCrystalHealing($this->phase === self::PHASE_DYING ? [] : $crystals, $tickDiff);
		$this->tickContactDamage($tickDiff);
		$this->tickEffects($tickDiff);
		$pos = $this->getPosition();
		$podium = new \pocketmine\math\Vector3(0.5, self::PODIUM_Y, 0.5);

		switch($this->phase){
			case self::PHASE_HOLDING:
				if($this->goal === null){
					$this->goal = $this->ringPoint($this->waypoint = $this->nearestRingIndex($pos));
				}
				$distance = $this->flyTowards($this->goal, 0.6);
				if($distance < 100 || $distance > 22500 || $this->phaseTicks > 1200){
					// vanilla: landing gets more likely the fewer crystals are left
					$player = $this->nearestPlayer(150);
					if($player !== null && mt_rand(0, count($crystals) + 2) === 0){
						$this->setPhase(self::PHASE_APPROACH);
						break;
					}
					if($player !== null && (mt_rand(0, (int) ($player->getPosition()->distanceSquared($podium) / 512) + 1) === 0 || mt_rand(0, count($crystals) + 1) === 0)){
						$this->prey = $player;
						$this->setPhase(self::PHASE_STRAFE);
						break;
					}
					if(mt_rand(1, 8) === 1){ $this->clockwise = !$this->clockwise; }
					$this->waypoint = ($this->waypoint + ($this->clockwise ? 1 : 11)) % 12;
					$this->goal = $this->ringPoint($this->waypoint);
					$this->phaseTicks = 0;
				}
				break;
			case self::PHASE_STRAFE:
				$target = $this->prey;
				if($target === null || !$this->isPrey($target) || $this->phaseTicks > 600){
					$this->setPhase(self::PHASE_HOLDING);
					break;
				}
				$tp = $target->getPosition();
				$dx = $tp->x - $pos->x; $dz = $tp->z - $pos->z;
				$flat = sqrt($dx * $dx + $dz * $dz);
				$distance = $this->flyTowards(new \pocketmine\math\Vector3($tp->x, $tp->y + 10 + min(0.4 + $flat / 80 - 1, 10), $tp->z), 0.6);
				$heading = $this->heading();
				$facing = $flat < 0.1 ? 1.0 : ($heading->x * $dx + $heading->z * $dz) / $flat;
				if($tp->distanceSquared($pos) < 64 * 64 && $this->seesPlayer($target)){
					$this->fireballCharge += $tickDiff;
					if($this->fireballCharge >= 5 && $facing > 0.985){
						$this->spitFireball($target);
						$this->setPhase(self::PHASE_HOLDING);
					}
				}else{ $this->fireballCharge = max(0, $this->fireballCharge - $tickDiff); }
				break;
			case self::PHASE_APPROACH:
				// turns in from the side opposite of the nearest player
				if($this->goal === null){
					$player = $this->nearestPlayer(150);
					$away = $player === null ? new \pocketmine\math\Vector3(-$pos->x, 0, -$pos->z) : new \pocketmine\math\Vector3(-$player->getPosition()->x, 0, -$player->getPosition()->z);
					$length = max(0.1, sqrt($away->x ** 2 + $away->z ** 2));
					$this->goal = new \pocketmine\math\Vector3($away->x / $length * 40, 83, $away->z / $length * 40);
				}
				if($this->flyTowards($this->goal, 0.6) < 100 || $this->phaseTicks > 400){
					$this->setPhase(self::PHASE_LANDING);
				}
				break;
			case self::PHASE_LANDING:
				$distance = $this->flyTowards($podium, 1.5, 1.4);
				if($distance < 2.5 || $this->phaseTicks > 300){
					$this->flameCount = 0;
					$this->sittingDamage = 0.0;
					$this->setPhase(self::PHASE_SCANNING);
					$this->playGrowl();
				}
				break;
			case self::PHASE_SCANNING:
				$this->settle($podium);
				$player = $this->nearestPlayer(20);
				if($player !== null){
					$dx = $player->getPosition()->x - $pos->x;
					$dz = $player->getPosition()->z - $pos->z;
					$delta = self::wrap(180.0 - rad2deg(atan2($dx, $dz)) - $this->getLocation()->yaw);
					if(abs($delta) > 10){
						$this->turn = $this->turn * 0.8 + max(-50.0, min(50.0, $delta)) * 0.7;
						$this->setRotation($this->getLocation()->yaw + $this->turn * 0.1, 0.0);
					}
					if($this->phaseTicks > 25){ $this->setPhase(self::PHASE_ATTACKING); }
				}elseif($this->phaseTicks >= 100){
					$player = $this->nearestPlayer(150);
					$this->setPhase(self::PHASE_TAKEOFF);
					if($player !== null){
						$this->prey = $player;
						$this->setPhase(self::PHASE_CHARGE);
					}
				}
				break;
			case self::PHASE_ATTACKING:
				$this->settle($podium);
				if($this->phaseTicks % 10 < $tickDiff){ $this->playGrowl(); }
				if($this->phaseTicks >= 40){ $this->setPhase(self::PHASE_FLAMING); }
				break;
			case self::PHASE_FLAMING:
				$this->settle($podium);
				if($this->phaseTicks < 10 && $this->phaseTicks % 2 === 0){ $this->breathParticles(\pocketmine\network\mcpe\protocol\types\ParticleIds::DRAGON_BREATH_FIRE); }
				if($this->phaseTicks - $tickDiff < 10 && $this->phaseTicks >= 10){
					$head = $this->headPosition()->subtract(0, 1, 0);
					$world = $this->getWorld();
					$y = (int) floor($head->y);
					while($y > 50 && !$world->getBlockAt($head->getFloorX(), $y - 1, $head->getFloorZ())->isSolid()){ --$y; }
					$this->spawnBreath(new \pocketmine\math\Vector3($head->x, $y, $head->z), 5.0, 200);
				}
				if($this->phaseTicks >= 200){
					$this->setPhase(++$this->flameCount >= 4 ? self::PHASE_TAKEOFF : self::PHASE_SCANNING);
				}
				break;
			case self::PHASE_CHARGE:
				$target = $this->prey;
				if($target === null || !$this->isPrey($target) || $this->phaseTicks > 200){
					$this->setPhase(self::PHASE_HOLDING);
					break;
				}
				$this->goal ??= $target->getPosition()->add(0, 1, 0);
				$distance = $this->flyTowards($this->goal, 3.0);
				if($distance < 100 || $distance > 22500){
					if(++$this->fireballCharge >= 10){ $this->setPhase(self::PHASE_HOLDING); }
				}
				break;
			case self::PHASE_TAKEOFF:
				if($this->goal === null){ $heading = $this->heading(); $this->goal = new \pocketmine\math\Vector3($heading->x * 40, 90, $heading->z * 40); }
				if($this->flyTowards($this->goal, 1.0) < 100 || $this->phaseTicks > 200){
					$this->setPhase(self::PHASE_HOLDING);
				}
				break;
			case self::PHASE_DYING:
				$distance = $this->flyTowards($podium->add(0, 4, 0), 3.0, 1.4);
				if($this->phaseTicks % 10 < $tickDiff){
					$this->getWorld()->addParticle($pos->add(mt_rand(-40, 40) / 10, 2 + mt_rand(-20, 20) / 10, mt_rand(-40, 40) / 10), new \pocketmine\world\particle\HugeExplodeSeedParticle());
				}
				if($distance < 100 || $distance > 22500 || $this->phaseTicks > 400){
					$this->mayDie = true;
					$this->kill();
				}
				break;
		}
	}

	private function isPrey(Player $player) : bool{
		return $player->isConnected() && $player->isAlive() && !$player->isCreative() && !$player->isSpectator() && $player->getWorld() === $this->getWorld()
			&& $player->getPosition()->x ** 2 + $player->getPosition()->z ** 2 < 100 * 100;
	}

	/** Sits down exactly on the portal pillar. */
	private function settle(\pocketmine\math\Vector3 $podium) : void{
		$d = $podium->subtractVector($this->getPosition());
		$this->setMotion($d->lengthSquared() < 0.01 ? new \pocketmine\math\Vector3(0, 0, 0) : $d->multiply(0.15));
	}

	private function playGrowl() : void{ $this->playNamedSound("mob.enderdragon.growl", 2.5, 0.8 + mt_rand(0, 30) / 100); }

	/** Wing beats, growls and the breath around the snout while landing. */
	private function tickEffects(int $tickDiff) : void{
		$before = cos($this->wing * 2 * M_PI);
		$this->wing += $this->isPerched() ? 0.1 : 0.2 / ($this->getMotion()->length() * 10 + 1) * 2 ** $this->getMotion()->y;
		if(cos($this->wing * 2 * M_PI) <= -0.3 && $before >= -0.3){
			$this->playNamedSound("mob.enderdragon.flap", 5.0, 0.8 + mt_rand(0, 30) / 100);
		}
		if(!$this->isPerched() && ($this->growlTicks -= $tickDiff) <= 0){
			$this->growlTicks = 200 + mt_rand(0, 199);
			$this->playGrowl();
		}
		if($this->phase === self::PHASE_LANDING){ $this->breathParticles(\pocketmine\network\mcpe\protocol\types\ParticleIds::DRAGONS_BREATH); }
	}

	private function breathParticles(int $particle) : void{
		$head = $this->headPosition();
		$packets = [];
		for($i = 0; $i < 8; ++$i){
			$packets[] = \pocketmine\network\mcpe\protocol\LevelEventPacket::standardParticle($particle, 0, $head->add(mt_rand(-10, 10) / 10, mt_rand(-10, 10) / 10, mt_rand(-10, 10) / 10));
		}
		\pocketmine\network\mcpe\NetworkBroadcastUtils::broadcastPackets($this->getViewers(), $packets);
	}

	private function spitFireball(Player $target) : void{
		$from = $this->headPosition();
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.5, 0)->subtractVector($from);
		if($aim->lengthSquared() < 0.01){ return; }
		$aim = $aim->normalize();
		$ball = new \pocketmine\entity\projectile\DragonFireball(Location::fromObject($from->addVector($aim), $this->getWorld(), rad2deg(atan2(-$aim->x, $aim->z)), -rad2deg(atan2($aim->y, sqrt($aim->x ** 2 + $aim->z ** 2)))), $this);
		$ball->setMotion($aim->multiply(1.3));
		$ball->spawnToAll();
		$this->playNamedSound("mob.ghast.fireball", 10.0, 0.9);
	}

	/** End crystals within 32 blocks heal the dragon by 1 health every 10 ticks. */
	private function tickCrystalHealing(array $crystals, int $tickDiff) : void{
		$this->healTicks += $tickDiff;
		if($this->healTicks < 10){
			return;
		}
		$this->healTicks = 0;
		$nearest = null;
		$best = 32.0 * 32.0;
		foreach($crystals as $crystal){
			$distance = $crystal->getPosition()->distanceSquared($this->getPosition());
			if($distance < $best){
				$best = $distance;
				$nearest = $crystal;
			}
		}
		foreach($crystals as $crystal){
			$crystal->setBeamTarget($crystal === $nearest ? $this->getPosition()->floor() : null);
		}
		if($nearest !== null && $this->getHealth() < $this->getMaxHealth()){
			$this->setHealth(min($this->getMaxHealth(), $this->getHealth() + 1));
		}
	}

	/** A crystal that breaks while it heals the dragon hurts it (10 damage). */
	public function onCrystalDestroyed(\pocketmine\entity\object\EndCrystal $crystal, ?Entity $damager) : void{
		if($crystal->getBeamTarget() === null || !$this->isAlive()){ return; }
		$this->attack($damager instanceof Player
			? new \pocketmine\event\entity\EntityDamageByEntityEvent($damager, $this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, 10, [], 0.0)
			: new \pocketmine\event\entity\EntityDamageEvent($this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, 10));
		if($damager instanceof Player && !$this->isPerched() && $this->phase !== self::PHASE_DYING && $this->isPrey($damager)){ $this->prey = $damager; $this->setPhase(self::PHASE_STRAFE); }
	}

	/** Wings knock everything back, the head bites. */
	private function tickContactDamage(int $tickDiff) : void{
		$this->contactTicks += $tickDiff;
		if($this->contactTicks < 5 || $this->isPerched() || $this->phase === self::PHASE_DYING){
			return;
		}
		$this->contactTicks = 0;
		$pos = $this->getPosition();
		$heading = $this->heading();
		$head = $this->headPosition();
		foreach($this->getWorld()->getNearbyEntities(new \pocketmine\math\AxisAlignedBB($pos->x - 9, $pos->y - 3, $pos->z - 9, $pos->x + 9, $pos->y + 7, $pos->z + 9), $this) as $entity){
			if(!$entity instanceof Living || !$entity->isAlive() || $entity instanceof EndermanMob || ($entity instanceof Player && ($entity->isCreative() || $entity->isSpectator()))){
				continue;
			}
			$p = $entity->getPosition();
			$dx = $p->x - $pos->x; $dz = $p->z - $pos->z;
			$forward = $dx * $heading->x + $dz * $heading->z;
			$side = abs($dx * $heading->z - $dz * $heading->x);
			$bitten = $p->add(0, 1, 0)->distanceSquared($head) < 6.25;
			if(!$bitten && ($side > 7 || $forward > 5 || $forward < -4)){
				continue;
			}
			$damage = \pocketmine\entity\ai\MobStats::scaleDamage($bitten ? 10.0 : 5.0, $this->getWorld()->getDifficulty());
			if($damage > 0){
				$entity->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $entity, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage, [], 0.0));
			}
			if($bitten && $this->phase === self::PHASE_CHARGE){ $this->setPhase(self::PHASE_HOLDING); }
			$d = max(0.6, sqrt($dx * $dx + $dz * $dz));
			$entity->setMotion(new \pocketmine\math\Vector3($dx / $d * min(2.0, 4 / $d), 0.4, $dz / $d * min(2.0, 4 / $d)));
		}
		$this->breakBlocks();
	}

	/** Vanilla: the dragon flies through everything that does not belong to the End. */
	private function breakBlocks() : void{
		static $immune = null;
		if($immune === null){
			$immune = [];
			foreach([\pocketmine\block\BlockTypeIds::AIR, \pocketmine\block\BlockTypeIds::BARRIER, \pocketmine\block\BlockTypeIds::BEDROCK, \pocketmine\block\BlockTypeIds::END_PORTAL_FRAME, \pocketmine\block\BlockTypeIds::OBSIDIAN, \pocketmine\block\BlockTypeIds::CRYING_OBSIDIAN,
				\pocketmine\block\BlockTypeIds::END_STONE, \pocketmine\block\BlockTypeIds::IRON_BARS, \pocketmine\block\BlockTypeIds::REINFORCED_DEEPSLATE, \pocketmine\block\BlockTypeIds::FIRE, \pocketmine\block\BlockTypeIds::DRAGON_EGG, \pocketmine\block\BlockTypeIds::TORCH] as $id){ $immune[$id] = true; }
			$immune[VanillaBlocks::END_PORTAL()->getTypeId()] = true;
			foreach(["minecraft:end_gateway", "minecraft:respawn_anchor"] as $name){ $block = \pocketmine\block\ExtraVanillaBlocks::get($name); if($block !== null){ $immune[$block->getTypeId()] = true; } }
		}
		$world = $this->getWorld();
		if(!\pocketmine\world\GameRules::bool($world, "mobgriefing")){ return; }
		foreach([[$this->getPosition(), 2, 3], [$this->headPosition(), 1, 1]] as [$center, $radius, $height]){
			for($x = $center->getFloorX() - $radius; $x <= $center->getFloorX() + $radius; ++$x){ for($z = $center->getFloorZ() - $radius; $z <= $center->getFloorZ() + $radius; ++$z){
				if(!$world->isChunkLoaded($x >> 4, $z >> 4)){ continue; }
				for($y = $center->getFloorY(); $y <= $center->getFloorY() + $height; ++$y){
					if($world->isInWorld($x, $y, $z) && !isset($immune[$world->getBlockAt($x, $y, $z)->getTypeId()])){ $world->setBlockAt($x, $y, $z, VanillaBlocks::AIR()); }
				}
			} }
		}
	}

	/** A lingering cloud of dragon's breath (instant damage, not for the dragon). */
	private function spawnBreath(\pocketmine\math\Vector3 $at, float $radius, int $duration) : void{
		\pocketmine\entity\projectile\DragonFireball::breath($this->getWorld(), $at, $radius, $duration, $this)->spawnToAll();
	}

	protected function onDeath() : void{
		foreach($this->getWorld()->getEntities() as $entity){
			if($entity instanceof \pocketmine\entity\object\EndCrystal){
				$entity->setBeamTarget(null);
			}
		}
		$this->playNamedSound("mob.enderdragon.death", 5.0);
		$this->broadcastAnimation(new \pocketmine\entity\animation\DragonDeathAnimation($this));
		parent::onDeath();
	}

	/** Vanilla death: the dragon rises for 10 seconds while dropping experience, then the portal opens. */
	protected function onDeathUpdate(int $tickDiff) : bool{
		$this->dyingTicks += $tickDiff;
		$this->setMotion(new \pocketmine\math\Vector3(0, 0.1, 0));
		$this->setRotation($this->getLocation()->yaw + 20.0 * $tickDiff, 0.0);
		$fight = $this->fight();
		$total = $fight !== null && $fight->wasPreviouslyKilled() ? 500 : 12000;
		if($this->dyingTicks >= 180){
			$this->getWorld()->addParticle($this->getPosition()->add(mt_rand(-40, 40) / 10, 2 + mt_rand(-20, 20) / 10, mt_rand(-40, 40) / 10), new \pocketmine\world\particle\HugeExplodeSeedParticle());
		}
		if($this->dyingTicks > 150 && $this->dyingTicks % 5 < $tickDiff){
			$this->getWorld()->dropExperience($this->getPosition(), (int) ($total * 0.08));
		}
		if($this->dyingTicks >= 200){
			$this->getWorld()->dropExperience($this->getPosition(), (int) ($total * 0.2));
			$fight?->onDragonKilled($this);
			return true;
		}
		return false;
	}
}

class EndermanMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::ENDERMAN;
	protected const DISPLAY_NAME = "Enderman";
	protected const SPAWN_EGG_GETTER = "ENDERMAN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	private int $waterTicks = 0;
	private bool $screaming = false;
	private int $chaseTeleportTicks = 0;
	/** BetterPMMP: the block an enderman carries (vanilla: picked up nearby, put down somewhere else) */
	private ?\pocketmine\block\Block $carriedBlock = null;

	private const HOLDABLE = [
		\pocketmine\block\BlockTypeIds::GRASS, \pocketmine\block\BlockTypeIds::DIRT, \pocketmine\block\BlockTypeIds::PODZOL,
		\pocketmine\block\BlockTypeIds::MYCELIUM, \pocketmine\block\BlockTypeIds::MUD, \pocketmine\block\BlockTypeIds::MUDDY_MANGROVE_ROOTS,
		\pocketmine\block\BlockTypeIds::SAND, \pocketmine\block\BlockTypeIds::RED_SAND, \pocketmine\block\BlockTypeIds::GRAVEL,
		\pocketmine\block\BlockTypeIds::BROWN_MUSHROOM, \pocketmine\block\BlockTypeIds::RED_MUSHROOM, \pocketmine\block\BlockTypeIds::TNT,
		\pocketmine\block\BlockTypeIds::CACTUS, \pocketmine\block\BlockTypeIds::CLAY, \pocketmine\block\BlockTypeIds::PUMPKIN,
		\pocketmine\block\BlockTypeIds::CARVED_PUMPKIN, \pocketmine\block\BlockTypeIds::MELON, \pocketmine\block\BlockTypeIds::CRIMSON_NYLIUM,
		\pocketmine\block\BlockTypeIds::WARPED_NYLIUM, \pocketmine\block\BlockTypeIds::CRIMSON_ROOTS, \pocketmine\block\BlockTypeIds::WARPED_ROOTS,
		\pocketmine\block\BlockTypeIds::CRIMSON_FUNGUS, \pocketmine\block\BlockTypeIds::WARPED_FUNGUS, \pocketmine\block\BlockTypeIds::DANDELION,
		\pocketmine\block\BlockTypeIds::POPPY, \pocketmine\block\BlockTypeIds::BLUE_ORCHID, \pocketmine\block\BlockTypeIds::ALLIUM,
		\pocketmine\block\BlockTypeIds::AZURE_BLUET, \pocketmine\block\BlockTypeIds::RED_TULIP, \pocketmine\block\BlockTypeIds::ORANGE_TULIP,
		\pocketmine\block\BlockTypeIds::WHITE_TULIP, \pocketmine\block\BlockTypeIds::PINK_TULIP, \pocketmine\block\BlockTypeIds::OXEYE_DAISY,
		\pocketmine\block\BlockTypeIds::CORNFLOWER, \pocketmine\block\BlockTypeIds::LILY_OF_THE_VALLEY, \pocketmine\block\BlockTypeIds::WITHER_ROSE,
		\pocketmine\block\BlockTypeIds::TORCHFLOWER,
	];

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$carried = $nbt->getCompoundTag("carriedBlock");
		if($carried !== null){
			try{
				$data = \pocketmine\world\format\io\GlobalBlockStateHandlers::getUpgrader()->upgradeBlockStateNbt($carried);
				$block = \pocketmine\block\RuntimeBlockStateRegistry::getInstance()->fromStateId(\pocketmine\world\format\io\GlobalBlockStateHandlers::getDeserializer()->deserialize($data));
				if($block->getTypeId() !== \pocketmine\block\BlockTypeIds::AIR){
					$this->carriedBlock = $block;
				}
			}catch(\Throwable){
				//unknown block: the enderman simply carries nothing
			}
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		if($this->carriedBlock !== null){
			try{
				$nbt->setTag("carriedBlock", \pocketmine\world\format\io\GlobalBlockStateHandlers::getSerializer()->serialize($this->carriedBlock->getStateId())->toVanillaNbt());
			}catch(\Throwable){
			}
		}
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::ENDERMAN_HELD_ITEM_ID, $this->carriedBlock === null ? 0 : \pocketmine\network\mcpe\convert\TypeConverter::getInstance()->getBlockTranslator()->internalIdToNetworkId($this->carriedBlock->getStateId()));
	}

	/** Vanilla: an enderman that carries a block never despawns. */
	protected function isPersistentMob() : bool{ return $this->carriedBlock !== null; }

	public function getCarriedBlock() : ?\pocketmine\block\Block{ return $this->carriedBlock; }

	public function getDrops() : array{
		$drops = parent::getDrops();
		if($this->carriedBlock !== null){
			$drops[] = $this->carriedBlock->asItem();
		}
		return $drops;
	}

	/** Vanilla EndermanTakeBlockGoal: 1 in 20 per tick, a random block 2 away, only if the enderman can see it. */
	private function tryTakeBlock() : void{
		$world = $this->getWorld();
		$pos = $this->getPosition();
		$x = (int) floor($pos->x - 2 + mt_rand() / mt_getrandmax() * 4);
		$y = (int) floor($pos->y + mt_rand() / mt_getrandmax() * 3);
		$z = (int) floor($pos->z - 2 + mt_rand() / mt_getrandmax() * 4);
		if(!$world->isInWorld($x, $y, $z) || !$world->isChunkLoaded($x >> 4, $z >> 4)){
			return;
		}
		$block = $world->getBlockAt($x, $y, $z);
		if(!in_array($block->getTypeId(), self::HOLDABLE, true)){
			return;
		}
		//the first block on the line from the body to the block centre must be that block
		$start = new \pocketmine\math\Vector3(floor($pos->x) + 0.5, $y + 0.5, floor($pos->z) + 0.5);
		$end = new \pocketmine\math\Vector3($x + 0.5, $y + 0.5, $z + 0.5);
		if($start->distanceSquared($end) > 0.0001){
			foreach(\pocketmine\math\VoxelRayTrace::betweenPoints($start, $end) as $v){
				if((int) $v->x === $x && (int) $v->y === $y && (int) $v->z === $z){
					break;
				}
				$between = $world->getBlockAt((int) $v->x, (int) $v->y, (int) $v->z);
				if($between->getTypeId() !== \pocketmine\block\BlockTypeIds::AIR && $between->calculateIntercept($start, $end) !== null){
					return;
				}
			}
		}
		$world->setBlockAt($x, $y, $z, VanillaBlocks::AIR());
		$this->carriedBlock = clone $block;
		$this->networkPropertiesDirty = true;
	}

	/** Vanilla EndermanLeaveBlockGoal: 1 in 2000 per tick, on a solid block next to the enderman. */
	private function tryPlaceBlock() : void{
		$carried = $this->carriedBlock;
		if($carried === null){
			return;
		}
		$world = $this->getWorld();
		$pos = $this->getPosition();
		$x = (int) floor($pos->x - 1 + mt_rand() / mt_getrandmax() * 2);
		$y = (int) floor($pos->y + mt_rand() / mt_getrandmax() * 2);
		$z = (int) floor($pos->z - 1 + mt_rand() / mt_getrandmax() * 2);
		if(!$world->isInWorld($x, $y, $z) || !$world->isInWorld($x, $y - 1, $z) || !$world->isChunkLoaded($x >> 4, $z >> 4)){
			return;
		}
		if($world->getBlockAt($x, $y, $z)->getTypeId() !== \pocketmine\block\BlockTypeIds::AIR){
			return;
		}
		$below = $world->getBlockAt($x, $y - 1, $z);
		if($below->getTypeId() === \pocketmine\block\BlockTypeIds::BEDROCK || !$below->isFullCube()){
			return;
		}
		$box = new \pocketmine\math\AxisAlignedBB($x, $y, $z, $x + 1, $y + 1, $z + 1);
		foreach($world->getNearbyEntities($box) as $entity){
			if($entity !== $this){
				return;
			}
		}
		//plants only where they can stay (flowers on dirt, fungus on nylium ...)
		$tx = new \pocketmine\world\BlockTransaction($world);
		if(!$carried->place($tx, $carried->asItem(), $world->getBlockAt($x, $y, $z), $below, \pocketmine\math\Facing::UP, new \pocketmine\math\Vector3(0.5, 1.0, 0.5), null) || !$tx->apply()){
			return;
		}
		$this->carriedBlock = null;
		$this->networkPropertiesDirty = true;
	}

	/** Vanilla: projectiles never hit endermen, they teleport away instead; other damage makes them teleport sometimes. */
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($source->getCause() === \pocketmine\event\entity\EntityDamageEvent::CAUSE_PROJECTILE){
			$source->cancel();
			if($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Living){
				$this->angerAt($damager);
			}
			for($i = 0; $i < 64 && !$this->teleportRandomly(); ++$i){}
			return;
		}
		parent::attack($source);
		if(!$source->isCancelled() && $this->isAlive() && mt_rand(0, 9) < 7){
			for($i = 0; $i < 64 && !$this->teleportRandomly(); ++$i){}
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$result = parent::entityBaseTick($tickDiff);
		if(!$this->isAlive()){
			return $result;
		}
		// water hurts endermen and makes them flee
		if($this->isUnderwater() || $this->getWorld()->getBlock($this->getPosition())->getTypeId() === \pocketmine\block\BlockTypeIds::WATER){
			$this->waterTicks += $tickDiff;
			if($this->waterTicks >= 20){
				$this->waterTicks = 0;
				$this->attack(new \pocketmine\event\entity\EntityDamageEvent($this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, 1));
				for($i = 0; $i < 64 && !$this->teleportRandomly(); ++$i){}
			}
		}
		// chasing: teleport towards a target that is far away or out of reach
		$target = $this->getCombatTarget();
		if(($target !== null) !== $this->screaming){
			// opens its mouth and trembles
			$this->screaming = $target !== null;
			$this->setAnimationFlag(EntityMetadataFlags::ANGRY, $this->screaming);
			if($this->screaming){ $this->playNamedSound("mob.endermen.stare", 2.5); }
		}
		if($target === null && \pocketmine\world\GameRules::bool($this->getWorld(), "mobgriefing")){
			for($i = 0; $i < $tickDiff; ++$i){
				if($this->carriedBlock === null){
					if(mt_rand(0, 19) === 0){
						$this->tryTakeBlock();
					}
				}elseif(mt_rand(0, 1999) === 0){
					$this->tryPlaceBlock();
				}
			}
		}
		if($target !== null && ($this->chaseTeleportTicks += $tickDiff) >= 30){
			$this->chaseTeleportTicks = 0;
			if($target->getPosition()->distanceSquared($this->getPosition()) > 256 && mt_rand(0, 2) === 0){
				for($i = 0; $i < 16 && !$this->teleportTowards($target->getPosition()); ++$i){}
			}
		}
		return $result;
	}

	/** Vanilla teleportRandomly: a spot up to 32 blocks away horizontally and vertically. */
	public function teleportRandomly() : bool{
		$pos = $this->getPosition();
		return $this->teleportTo($pos->x + mt_rand(-32, 32), $pos->y + mt_rand(-32, 32), $pos->z + mt_rand(-32, 32));
	}

	private function teleportTowards(\pocketmine\math\Vector3 $target) : bool{
		$pos = $this->getPosition();
		$dir = $target->subtractVector($pos);
		if($dir->lengthSquared() < 0.01){
			return false;
		}
		$dir = $dir->normalize();
		return $this->teleportTo($pos->x + $dir->x * 16 + mt_rand(-4, 4), $pos->y + mt_rand(-8, 8), $pos->z + $dir->z * 16 + mt_rand(-4, 4));
	}

	/** Moves down to solid ground below the spot and teleports there if 3 blocks of air and no water. */
	private function teleportTo(float $x, float $y, float $z) : bool{
		$world = $this->getWorld();
		$bx = (int) floor($x);
		$bz = (int) floor($z);
		if(!$world->isChunkLoaded($bx >> 4, $bz >> 4)){
			return false;
		}
		$by = (int) floor($y);
		$by = max($world->getMinY() + 1, min($world->getMaxY() - 4, $by));
		while($by > $world->getMinY() + 1 && !$world->getBlockAt($bx, $by - 1, $bz)->isSolid()){
			--$by;
		}
		$floor = $world->getBlockAt($bx, $by - 1, $bz);
		if(!$floor->isSolid()){
			return false;
		}
		for($h = 0; $h < 3; ++$h){
			$b = $world->getBlockAt($bx, $by + $h, $bz);
			if($b->isSolid() || $b instanceof \pocketmine\block\Liquid){
				return false;
			}
		}
		$from = $this->getPosition()->asVector3();
		$world->addSound($from, new \pocketmine\world\sound\EndermanTeleportSound());
		$this->teleport(new \pocketmine\math\Vector3($bx + 0.5, $by, $bz + 0.5));
		$this->getNavigator()->stop();
		$world->addSound($this->getPosition(), new \pocketmine\world\sound\EndermanTeleportSound());
		return true;
	}
}

class EndermiteMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::ENDERMITE;
	protected const DISPLAY_NAME = "Endermite";
	protected const SPAWN_EGG_GETTER = "ENDERMITE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/** BetterPMMP: endermites despawn after 2 minutes unless they have a name */
	private int $lifetime = 0;
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		$this->lifetime += $tickDiff;
		if($this->lifetime >= 2400 && $this->getNameTag() === "" && $this->isAlive()){ $this->flagForDespawn(); }
		return $hasUpdate;
	}
}

class EvokerMob extends GenericHostileMob{
	use RaiderTrait;
	/** spell => [arms raised, ticks until the effect, pause, colour of the particles, sound] */
	private const SPELLS = [
		"summon" => [100, 20, 340, 0xb3b3cc, \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::PREPARE_SUMMON],
		"fangs" => [40, 20, 100, 0x664d59, \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::PREPARE_ATTACK],
		"wololo" => [60, 40, 140, 0xb38033, \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::PREPARE_WOLOLO],
	];
	/** @var array<string, int> */
	private array $spellCooldown = ["summon" => 20, "fangs" => 40, "wololo" => 100];
	private ?string $spell = null;
	private int $castTicks = 0;
	private ?\pocketmine\entity\Sheep $sheep = null;

	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initRaider($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveRaider(parent::saveNBT()); }
	public function getDrops() : array{ return $this->raiderDrops(parent::getDrops()); }

	private function startSpell(string $spell) : void{
		$this->spell = $spell;
		$this->castTicks = 0;
		$this->getNavigator()->stop();
		$this->getNetworkProperties()->setInt(EntityMetadataProperties::EVOKER_SPELL_CASTING_COLOR, \pocketmine\utils\Binary::signInt(0xff000000 | self::SPELLS[$spell][3]));
		$this->setAnimationFlag(EntityMetadataFlags::EVOKER_SPELL, true);
		$this->playMobSound(self::SPELLS[$spell][4]);
	}

	/** @return bool true while casting (stands still) */
	private function tickSpell(?Living $target, int $tickDiff) : bool{
		foreach($this->spellCooldown as $name => $ticks){ $this->spellCooldown[$name] = max(0, $ticks - $tickDiff); }
		if($this->spell === null){ return false; }
		[$duration, $effect, $cooldown] = self::SPELLS[$this->spell];
		$before = $this->castTicks;
		$this->castTicks += $tickDiff;
		$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
		if($target !== null){ $this->faceTarget($target); }
		if($before < $effect && $this->castTicks >= $effect){
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CAST_SPELL);
			match($this->spell){
				"summon" => $this->summonVexes(),
				"fangs" => $target !== null ? $this->summonFangs($target) : null,
				default => $this->sheep !== null && !$this->sheep->isClosed() ? $this->sheep->setColor(\pocketmine\block\utils\DyeColor::RED) : null,
			};
		}
		if($this->castTicks >= $duration){
			$this->spellCooldown[$this->spell] = max(0, $cooldown - $duration);
			$this->spell = null;
			$this->setAnimationFlag(EntityMetadataFlags::EVOKER_SPELL, false);
		}
		return true;
	}

	private function summonVexes() : void{
		for($i = 0; $i < 3; ++$i){
			$vex = new VexMob(Location::fromObject($this->getPosition()->add(mt_rand(-20, 20) / 10, 1 + mt_rand(0, 10) / 10, mt_rand(-20, 20) / 10), $this->getWorld(), $this->getLocation()->yaw, 0.0));
			$vex->setSummoner($this);
			$vex->spawnToAll();
		}
	}

	private function summonFangs(Living $target) : void{
		$pos = $this->getPosition(); $to = $target->getPosition();
		$angle = atan2($to->z - $pos->z, $to->x - $pos->x);
		$top = max($pos->y, $to->y) + 1.0; $bottom = min($pos->y, $to->y);
		if($pos->distanceSquared($to) < 9){
			for($i = 0; $i < 5; ++$i){ $a = $angle + $i * M_PI * 0.4; $this->placeFang($pos->x + cos($a) * 1.5, $pos->z + sin($a) * 1.5, $bottom, $top, $a, 0); }
			for($i = 0; $i < 8; ++$i){ $a = $angle + $i * M_PI * 0.25 + M_PI * 0.4; $this->placeFang($pos->x + cos($a) * 2.5, $pos->z + sin($a) * 2.5, $bottom, $top, $a, 3); }
			return;
		}
		for($i = 0; $i < 16; ++$i){ $d = 1.25 * ($i + 1); $this->placeFang($pos->x + cos($angle) * $d, $pos->z + sin($angle) * $d, $bottom, $top, $angle, $i); }
	}

	private function placeFang(float $x, float $z, float $bottom, float $top, float $angle, int $delay) : void{
		$world = $this->getWorld(); $bx = (int) floor($x); $bz = (int) floor($z);
		if(!$world->isChunkLoaded($bx >> 4, $bz >> 4)){ return; }
		for($y = (int) floor($top); $y >= (int) floor($bottom) - 1; --$y){
			if(!$world->isInWorld($bx, $y - 1, $bz)){ return; }
			if($world->getBlockAt($bx, $y - 1, $bz)->isSolid() && !$world->getBlockAt($bx, $y, $bz)->isFullCube()){
				(new \pocketmine\entity\object\EvocationFang(new Location($x, (float) $y, $z, $world, rad2deg($angle) - 90.0, 0.0), $this, $delay))->spawnToAll();
				return;
			}
		}
	}

	protected function tickWandering(int $tickDiff) : void{
		$target = $this->findTarget($tickDiff);
		if($this->tickSpell($target, $tickDiff)){ return; }
		if($target === null){
			if($this->spellCooldown["wololo"] === 0){
				$this->spellCooldown["wololo"] = 20;
				foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(16, 4, 16), $this) as $entity){
					if($entity instanceof \pocketmine\entity\Sheep && $entity->getColor() === \pocketmine\block\utils\DyeColor::BLUE){ $this->sheep = $entity; $this->startSpell("wololo"); return; }
				}
			}
			if(!$this->tickRaidMarch($tickDiff)){ parent::tickWandering($tickDiff); }
			return;
		}
		$sees = $this->canSeeEntity($target);
		if($sees && $this->spellCooldown["summon"] === 0){
			$vexes = 0;
			foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(16, 16, 16), $this) as $entity){ if($entity instanceof VexMob){ ++$vexes; } }
			if(mt_rand(1, 8) > $vexes){ $this->startSpell("summon"); return; }
			$this->spellCooldown["summon"] = 40;
		}
		if($sees && $this->spellCooldown["fangs"] === 0){ $this->startSpell("fangs"); return; }
		$dx = $target->getPosition()->x - $this->getPosition()->x; $dz = $target->getPosition()->z - $this->getPosition()->z; $distance = sqrt($dx * $dx + $dz * $dz);
		if(!$sees || $distance > 12){ $this->getNavigator()->moveTo($target->getPosition(), $this->getWalkSpeed(true), 8.0); $this->getNavigator()->tick($tickDiff); }
		else{
			$this->getNavigator()->stop();
			if($distance < 8 && $this->isOnGround()){ $this->moveGroundToward(-$dx, -$dz, $this->getWalkSpeed(true)); return; }
		}
		$this->faceTarget($target);
	}
	protected const ENTITY_ID = EntityIds::EVOCATION_ILLAGER;
	protected const DISPLAY_NAME = "Evoker";
	protected const SPAWN_EGG_GETTER = "EVOKER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class FoxMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::FOX;
	protected const DISPLAY_NAME = "Fox";
	protected const SPAWN_EGG_GETTER = "FOX_SPAWN_EGG";
	protected const HEIGHT = 0.7;
	protected const WIDTH = 0.7;
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; attack as private combatAttack; }
	private ?int $restFlag = null;
	private int $restTicks = 0;
	private int $stalkTicks = 0;
	private bool $pouncing = false;
	protected function preyIds() : array{ return [EntityIds::CHICKEN, EntityIds::RABBIT, EntityIds::COD, EntityIds::SALMON, EntityIds::TROPICALFISH]; }
	private function rest(?int $flag, int $ticks = 0) : void{
		if($this->restFlag !== null){ $this->setAnimationFlag($this->restFlag, false); }
		$this->restFlag = $flag;
		$this->restTicks = $ticks;
		if($flag !== null){ $this->setAnimationFlag($flag, true); $this->getNavigator()->stop(); $this->resetHead(); }
	}
	private function setStalking(bool $on) : void{ $this->setAnimationFlag(EntityMetadataFlags::STALKING, $on); if($this->isSneaking() !== $on){ $this->setSneaking($on); } $this->setAnimationFlag(EntityMetadataFlags::INTERESTED, $on); if(!$on){ $this->stalkTicks = 0; } }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ $this->rest(null); $this->combatAttack($source); }
	protected function tickCombat(Living $target, int $tickDiff) : void{
		$d = $target->getPosition()->subtractVector($this->getPosition());
		$distance = sqrt($d->x * $d->x + $d->z * $d->z);
		if($this->pouncing){
			if($distance < 1.5 && $this->meleeCooldown <= 0){ $this->meleeCooldown = 20; $this->swingArm(); $this->playNamedSound("mob.fox.bite"); \pocketmine\entity\ai\MobBehaviours::hit($this, $target, $this->meleeDamage()); }
			if($this->isOnGround()){ $this->pouncing = false; }
			return;
		}
		if($target instanceof Player || $distance > 6 || $distance < 2){ $this->setStalking(false); $this->tickMelee($target, $tickDiff); return; }
		// creeps up, wiggles and jumps
		$this->getNavigator()->stop();
		$this->faceTarget($target);
		$this->setMotion(new \pocketmine\math\Vector3(0, $this->getMotion()->y, 0));
		if($this->stalkTicks === 0){ $this->setStalking(true); }
		if(($this->stalkTicks += $tickDiff) < 40 || !$this->isOnGround()){ return; }
		$this->setStalking(false);
		$this->pouncing = true;
		$this->setMotion(new \pocketmine\math\Vector3($d->x / $distance * min(0.6, $distance * 0.13), 0.55, $d->z / $distance * min(0.6, $distance * 0.13)));
	}
	protected function tickWandering(int $tickDiff) : void{
		$player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 6.0, true);
		$fighting = $this->getCombatTarget() !== null;
		if(!$fighting && $this->stalkTicks > 0){ $this->setStalking(false); }
		if(!$this->isPanicking() && !$fighting && $player !== null){ $this->rest(null); $this->startPanic($player->getPosition(), 40); }
		if($this->restFlag !== null){
			$day = $this->getWorld()->getTimeOfDay() < \pocketmine\world\World::TIME_SUNSET;
			if(($this->restTicks -= $tickDiff) <= 0 || ($this->restFlag === EntityMetadataFlags::SLEEPING && !$day) || $this->getLoveTicks() > 0){ $this->rest(null); }
			else{ $this->setMotion(new \pocketmine\math\Vector3(0, $this->getMotion()->y, 0)); return; }
		}elseif(!$fighting && !$this->isPanicking() && !$this->isBaby() && $this->isOnGround() && $this->getLoveTicks() === 0){
			if(mt_rand(1, 400) === 1 && $this->getWorld()->getTimeOfDay() < \pocketmine\world\World::TIME_SUNSET){ $this->rest(EntityMetadataFlags::SLEEPING, mt_rand(600, 2400)); $this->playNamedSound("mob.fox.sleep"); return; }
			if(mt_rand(1, 600) === 1){ $this->rest(EntityMetadataFlags::SITTING, mt_rand(100, 300)); return; }
		}
		$this->combatTickWandering($tickDiff);
	}
}

class FrogMob extends GenericAnimalMob{
	/** BetterPMMP: vanilla frog - variant from the biome (temperate / cold / warm), leaps, croaks, catches small slimes (slimeball) and magma cubes (froglight of its colour) with its tongue, lays frogspawn on water instead of giving birth */
	private int $variant = -1;
	private int $tongueCooldown = 0;
	private int $tongueTicks = 0;
	private ?Living $prey = null;
	private bool $leaping = false;
	private int $leapCooldown = 100;
	private int $croakTicks = 0;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->variant = $nbt->getInt("Variant", -1);
		if($this->variant < 0){
			$pos = $this->getPosition();
			[$temperature] = \pocketmine\world\weather\Weather::biomeClimate($this->getWorld()->getBiomeId($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
			$this->variant = $temperature < 0.2 ? 1 : ($temperature > 0.9 ? 2 : 0);
		}
	}
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setInt("Variant", $this->variant); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::VARIANT, max(0, $this->variant));
		$properties->setLong(EntityMetadataProperties::TARGET_EID, $this->prey?->getId() ?? -1);
	}
	protected function calculateFallDamage(float $fallDistance) : float{ return parent::calculateFallDamage(max(0.0, $fallDistance - 5.0)); }
	protected function layEggs(\pocketmine\entity\BreedableAnimal $partner) : bool{
		$world = $this->getWorld();
		$spawn = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:frog_spawn");
		$pos = $this->getPosition();
		for($i = 0; $i < 40 && $spawn !== null; ++$i){
			$x = $pos->getFloorX() + mt_rand(-8, 8); $z = $pos->getFloorZ() + mt_rand(-8, 8); $y = $pos->getFloorY() + mt_rand(-2, 1);
			$water = $world->getBlockAt($x, $y, $z);
			if($water instanceof \pocketmine\block\Water && $water->isSource() && $world->getBlockAt($x, $y + 1, $z)->getTypeId() === \pocketmine\block\BlockTypeIds::AIR){
				$world->setBlockAt($x, $y + 1, $z, $spawn);
				$this->playNamedSound("mob.frog.lay_spawn");
				return true;
			}
		}
		return false;
	}
	private function isPrey(Entity $e) : bool{ return $e instanceof SlimeMob && !$e instanceof SulfurCubeMob && $e->isAlive() && $e->getCubeSize() === 1; }
	private function setPrey(?Living $prey) : void{
		$this->prey = $prey;
		$this->tongueTicks = 0;
		$this->networkPropertiesDirty = true;
		$this->setAnimationFlag(EntityMetadataFlags::EAT_MOB, $prey !== null);
	}
	/** half a second: the tongue shoots out, the slime is pulled in and swallowed */
	private function tickTongue(Living $prey, int $tickDiff) : void{
		$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
		if($prey->isClosed() || !$prey->isAlive()){ $this->setPrey(null); return; }
		[$yaw] = $this->anglesTo($prey->getEyePos()); $this->setRotation($yaw, 0.0);
		$before = $this->tongueTicks; $this->tongueTicks += $tickDiff;
		if($before < 6 && $this->tongueTicks >= 6){ $prey->setMotion($this->getPosition()->subtractVector($prey->getPosition())->multiply(0.3)); $this->playNamedSound("mob.frog.eat"); }
		if($this->tongueTicks < 10){ return; }
		$drop = $prey instanceof MagmaCubeMob ? \pocketmine\item\StringToItemParser::getInstance()->parse(match($this->variant){ 1 => "verdant_froglight", 2 => "pearlescent_froglight", default => "ochre_froglight" }) : VanillaItems::SLIMEBALL();
		$pos = $prey->getPosition()->asVector3();
		$prey->flagForDespawn();
		if($drop !== null){ $this->getWorld()->dropItem($pos, $drop); }
		$this->setPrey(null);
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->tongueCooldown = max(0, $this->tongueCooldown - $tickDiff);
		if($this->prey !== null){ $this->tickTongue($this->prey, $tickDiff); return; }
		if($this->leaping){
			if($this->isOnGround() || $this->isUnderwater()){ $this->leaping = false; $this->setAnimationFlag(EntityMetadataFlags::JUMP_GOAL_JUMP, false); }
			return;
		}
		if($this->tongueCooldown === 0 && !$this->isBaby() && $this->isOnGround()){
			$prey = \pocketmine\entity\ai\MobBehaviours::nearest($this, 3.0, fn(Entity $e) : bool => $this->isPrey($e));
			if($prey instanceof Living){
				$this->tongueCooldown = 100;
				$this->getNavigator()->stop();
				$this->setPrey($prey);
				$this->playNamedSound("mob.frog.tongue", 2.0);
				return;
			}
		}
		if($this->croakTicks > 0){
			$this->croakTicks -= $tickDiff;
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			return;
		}
		if($this->isOnGround() && !$this->isPanicking() && $this->getLoveTicks() === 0){
			if(mt_rand(1, 500) === 1){
				$this->getNavigator()->stop();
				$this->croakTicks = 60;
				$this->setAnimationFlag(EntityMetadataFlags::CROAKING, true, 60);
				$this->playNamedSound("mob.frog.ambient");
				return;
			}
			if(($this->leapCooldown -= $tickDiff) <= 0){
				$this->leapCooldown = mt_rand(100, 140);
				$goal = $this->findRandomStandPos(4, 2);
				if($goal !== null){
					$d = $goal->subtractVector($this->getPosition()); $flat = max(0.1, sqrt($d->x * $d->x + $d->z * $d->z));
					$speed = min(0.45, $flat / 9);
					$this->getNavigator()->stop();
					$this->setRotation(rad2deg(atan2(-$d->x, $d->z)), 0.0);
					$this->leaping = true;
					$this->setAnimationFlag(EntityMetadataFlags::JUMP_GOAL_JUMP, true);
					$this->playNamedSound("mob.frog.jump_to_block");
					$this->setMotion(new \pocketmine\math\Vector3($d->x / $flat * $speed, 0.45 + max(0.0, $d->y) * 0.12, $d->z / $flat * $speed));
					return;
				}
			}
		}
		parent::tickWandering($tickDiff);
	}
	protected const ENTITY_ID = EntityIds::FROG;
	protected const DISPLAY_NAME = "Frog";
	protected const SPAWN_EGG_GETTER = "FROG_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.5;
	public function canBreathe() : bool{ return true; }
}

class FrostbiteMob extends GenericHostileMob{
	private bool $thrower = false;
	private bool $rangedMode = false;
	private int $throwCooldown = 20;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth(24); $this->setMovementSpeed(0.21);
		if($nbt->getTag("Health") === null){ $this->setHealth(24); }
		$this->thrower = $nbt->getByte("BetterPMMPThrower", mt_rand(1, 4) === 1 ? 1 : 0) === 1;
		$this->setRangedMode($this->thrower);
	}
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPThrower", $this->thrower ? 1 : 0); }
	private function setRangedMode(bool $ranged) : void{ $this->rangedMode = $ranged; $this->setSyncedActorProperty("minecraft:is_ranged_mode", $ranged); }
	protected function onMeleeHit(Living $target) : void{ parent::onMeleeHit($target); $target->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::SLOWNESS(), 60, 0)); }
	protected function shownOffHandItem() : ?Item{ return $this->thrower ? VanillaBlocks::ICE()->asItem() : null; }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->findTarget($tickDiff);
		if($target === null){ GenericVanillaMob::tickWandering($tickDiff); return; }
		$distance = sqrt($target->getPosition()->distanceSquared($this->getPosition()));
		if($this->thrower){
			if($this->rangedMode && $distance < 3){ $this->setRangedMode(false); }
			elseif(!$this->rangedMode && $distance > 5){ $this->setRangedMode(true); }
		}
		if(!$this->rangedMode){ $this->tickMelee($target, $tickDiff); return; }
		$this->throwCooldown = max(0, $this->throwCooldown - $tickDiff);
		$sees = $this->canSeeEntity($target);
		if($distance > 14 || !$sees){ $this->getNavigator()->moveTo($target->getPosition(), $this->getWalkSpeed(true), 6.0); $this->getNavigator()->tick($tickDiff); }
		else{ $this->getNavigator()->stop(); }
		$this->faceTarget($target);
		if(!$sees || $distance > 16 || $this->throwCooldown > 0){ return; }
		$this->throwCooldown = match($this->getWorld()->getDifficulty()){ \pocketmine\world\World::DIFFICULTY_EASY => 60, \pocketmine\world\World::DIFFICULTY_HARD => mt_rand(15, 30), default => mt_rand(20, 40) };
		$this->swingArm();
		$eye = $this->getEyePos()->subtract(0, 0.1, 0);
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() / 2 + $distance * 0.07, 0)->subtractVector($eye);
		if($aim->lengthSquared() < 0.01){ return; }
		$ball = new \pocketmine\entity\projectile\IceBall(Location::fromObject($eye, $this->getWorld()), $this);
		$ball->setMotion($aim->normalize()->multiply(1.5));
		$ball->spawnToAll();
		$this->getWorld()->addSound($eye, new \pocketmine\world\sound\ThrowSound());
	}
	protected const ENTITY_ID = EntityIds::FROSTBITE;
	protected const DISPLAY_NAME = "Frostbite";
	protected const SPAWN_EGG_GETTER = "FROSTBITE_SPAWN_EGG";
	protected const HEIGHT = 1.9;
	protected const WIDTH = 0.6;
}

class GhastMob extends GenericHostileFlyingMob{
	private int $chargeTicks = -40;
	private ?\pocketmine\math\Vector3 $goal = null;
	private int $goalTicks = 0;
	private function drift(int $tickDiff) : void{
		$pos = $this->getPosition();
		if($this->goal === null || ($this->goalTicks -= $tickDiff) <= 0 || $this->isCollided || $pos->distanceSquared($this->goal) < 1){
			$this->goalTicks = mt_rand(100, 240);
			$world = $this->getWorld();
			$this->goal = $pos->add(mt_rand(-16, 16), mt_rand(-16, 16), mt_rand(-16, 16));
			$y = max($world->getMinY() + 8, min($world->getMaxY() - 12, $this->goal->y));
			$this->goal = new \pocketmine\math\Vector3($this->goal->x, $y, $this->goal->z);
		}
		$d = $this->goal->subtractVector($pos); $length = max(0.1, $d->length());
		$this->steer($d->x / $length * 0.12, $d->y / $length * 0.12, $d->z / $length * 0.12, 0.04, 6.0);
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->drift($tickDiff);
		$target = $this->nearestSurvivalPlayer(64);
		$before = $this->chargeTicks;
		if($target !== null && $this->seesPlayer($target)){
			$this->faceEntity($target);
			$this->chargeTicks += $tickDiff;
			if($before < 0 && $this->chargeTicks >= 0){
				$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, 1);
				$this->playNamedSound("mob.ghast.charge", 10.0);
			}
			if($this->chargeTicks >= 20){
				$this->shootFireball($target, true, 0.6);
				$this->chargeTicks = -40;
				$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, 0);
			}
		}elseif($before >= 0){
			$this->chargeTicks = -40;
			$this->getNetworkProperties()->setByte(EntityMetadataProperties::CHARGE_AMOUNT, 0);
		}
	}
	protected const ENTITY_ID = EntityIds::GHAST;
	protected const DISPLAY_NAME = "Ghast";
	protected const SPAWN_EGG_GETTER = "GHAST_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class GlowSquidMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::GLOW_SQUID;
	protected const DISPLAY_NAME = "Glow Squid";
	protected const SPAWN_EGG_GETTER = "GLOW_SQUID_SPAWN_EGG";
	protected const HEIGHT = 0.8;
	protected const WIDTH = 0.8;
}

class GoatMob extends GenericAnimalMob{
	/** BetterPMMP: vanilla goat - milked with a bucket; now and then it lowers its head, scrapes the ground and rams someone (knockback); it loses one of its two horns when it rams a log, stone, ore or packed ice */
	private int $ramCooldown = 600;
	private int $horns = 2;
	private bool $screamer = false;
	private ?Living $ramTarget = null;
	private int $prepareTicks = 0;
	private ?\pocketmine\math\Vector3 $ramDir = null;
	private int $ramTicks = 0;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->horns = $nbt->getByte("BetterPMMPHorns", 2); $this->screamer = $nbt->getByte("IsScreamingGoat", mt_rand(1, 50) === 1 ? 1 : 0) === 1; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPHorns", $this->horns)->setByte("IsScreamingGoat", $this->screamer ? 1 : 0); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setInt(EntityMetadataProperties::GOAT_HORN_COUNT, $this->isBaby() ? 0 : $this->horns); }
	private function playGoatSound(string $sound) : void{ $this->playNamedSound("mob.goat." . $sound . ($this->screamer ? ".screamer" : "")); }
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if(!$this->isBaby() && $held->getTypeId() === VanillaItems::BUCKET()->getTypeId()){
			if($player->hasFiniteResources()){
				$held->pop(); $player->getInventory()->setItemInHand($held->isNull() ? VanillaItems::MILK_BUCKET() : $held);
				if(!$held->isNull()){ $player->getInventory()->addItem(VanillaItems::MILK_BUCKET()); }
			}
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::MILK);
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}
	private function endRam() : void{
		$this->ramTicks = $this->prepareTicks = 0;
		$this->ramDir = null;
		$this->ramTarget = null;
		$this->ramCooldown = $this->screamer ? mt_rand(100, 300) : mt_rand(600, 6000);
		$this->setAnimationFlag(EntityMetadataFlags::RAM_ATTACK, false);
		$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::STOP_ATTACK); // raises the head again
	}
	protected function tickWandering(int $tickDiff) : void{
		$m = $this->getMotion();
		if($this->ramTarget !== null){
			$target = $this->ramTarget;
			$d = $target->getPosition()->subtractVector($this->getPosition());
			if($target->isClosed() || !$target->isAlive() || $target->getWorld() !== $this->getWorld() || $d->lengthSquared() > 16 * 16){ $this->endRam(); return; }
			$this->getNavigator()->stop();
			$this->setRotation(self::turn($this->getLocation()->yaw, rad2deg(atan2(-$d->x, $d->z)), 20.0), 0.0);
			$this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			if(($this->prepareTicks += $tickDiff) >= 20){
				$this->ramTarget = null;
				$this->ramDir = (new \pocketmine\math\Vector3($d->x, 0, $d->z))->normalize();
				$this->ramTicks = 40;
				$this->setAnimationFlag(EntityMetadataFlags::RAM_ATTACK, true);
			}
			return;
		}
		if($this->ramTicks > 0 && $this->ramDir !== null){
			$dir = $this->ramDir;
			$this->ramTicks -= $tickDiff;
			$this->setMotion(new \pocketmine\math\Vector3($dir->x * 0.4, $m->y, $dir->z * 0.4));
			foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(0.4, 0.2, 0.4), $this) as $e){
				if($e instanceof Living && !$e instanceof GoatMob){
					$e->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $e, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->isBaby() ? 1 : 2));
					$e->knockBack($dir->x, $dir->z, $this->isBaby() ? 0.6 : 1.2);
					$this->playGoatSound("ram_impact");
					$this->endRam();
					return;
				}
			}
			if($this->isCollidedHorizontally){
				$front = $this->getPosition()->addVector($dir)->add(0, 0.5, 0);
				$name = strtolower($this->getWorld()->getBlock($front)->getName());
				if($this->horns > 0 && (str_contains($name, "log") || str_contains($name, "stone") || str_contains($name, "ore") || str_contains($name, "packed ice"))){
					$this->getWorld()->dropItem($front, VanillaItems::GOAT_HORN());
					--$this->horns;
					$this->networkPropertiesDirty = true;
					$this->playNamedSound("mob.goat.horn_break");
				}
				$this->playGoatSound("ram_impact");
				$this->endRam();
			}elseif($this->ramTicks <= 0){ $this->endRam(); }
			return;
		}
		$this->ramCooldown -= $tickDiff;
		if($this->ramCooldown <= 0 && $this->isOnGround() && !$this->isPanicking() && $this->getLoveTicks() === 0){
			$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 7.0, fn(Entity $e) : bool => $e instanceof Living && !$e instanceof GoatMob && !$e instanceof \pocketmine\entity\object\ArmorStand && $e->isAlive()
				&& !($e instanceof Player && ($e->isCreative() || $e->isSpectator())) && $e->getPosition()->distanceSquared($this->getPosition()) > 9 && abs($e->getPosition()->y - $this->getPosition()->y) < 1.5);
			if($found instanceof Living){
				$this->ramTarget = $found;
				$this->prepareTicks = 0;
				$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::ARM_SWING); // lowers the head
				$this->playGoatSound("prepare_ram");
				return;
			}
			$this->ramCooldown = 40;
		}
		parent::tickWandering($tickDiff);
	}
	protected const ENTITY_ID = EntityIds::GOAT;
	protected const DISPLAY_NAME = "Goat";
	protected const SPAWN_EGG_GETTER = "GOAT_SPAWN_EGG";
	protected const HEIGHT = 0.9;
	protected const WIDTH = 1.3;
}

class GuardianMob extends GenericHostileSwimmingMob{
	protected const LASER_CHARGE = 40;
	protected const LASER_DAMAGE = 6;
	/** BetterPMMP: vanilla guardian laser - locks on a visible player within 15 blocks, charges for 2 s (the beam is shown) and then hits; spikes hurt melee attackers */
	private int $laserTicks = 0;
	private int $laserCooldown = 40;
	private ?Player $laserTarget = null;
	private function setLaserTarget(?Player $target) : void{
		if($this->laserTarget !== $target){ $this->laserTarget = $target; $this->laserTicks = 0; $this->networkPropertiesDirty = true; }
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setLong(EntityMetadataProperties::TARGET_EID, $this->laserTarget !== null ? $this->laserTarget->getId() : -1); }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		parent::attack($source);
		if(!$source->isCancelled() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && !$source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent && $this->laserTarget === null && ($d = $source->getDamager()) instanceof Living){
			$d->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $d, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, 2));
		}
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->laserCooldown = max(0, $this->laserCooldown - $tickDiff);
		$target = $this->nearestSurvivalPlayer(15);
		if($target === null || !$this->seesPlayer($target) || $this->laserCooldown > 0){
			$this->setLaserTarget(null);
			GenericFreeMotionMob::tickWandering($tickDiff);
			$this->constrainToWater();
			$this->setAnimationFlag(EntityMetadataFlags::MOVING, $this->getMotion()->lengthSquared() > 0.0004);
			return;
		}
		$this->setLaserTarget($target);
		$this->faceEntity($target);
		$this->hover();
		$this->setAnimationFlag(EntityMetadataFlags::MOVING, false); // the spikes come out while it aims
		if(($this->laserTicks += $tickDiff) >= static::LASER_CHARGE){
			$target->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, static::LASER_DAMAGE));
			$this->setLaserTarget(null);
			$this->laserCooldown = 60;
		}
	}
	protected const ENTITY_ID = EntityIds::GUARDIAN;
	protected const DISPLAY_NAME = "Guardian";
	protected const SPAWN_EGG_GETTER = "GUARDIAN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class ElderGuardianMob extends GuardianMob{
	protected const LASER_CHARGE = 60;
	protected const LASER_DAMAGE = 8;
	private int $curseTicks = 100;
	/** BetterPMMP: every minute the elder guardian gives Mining Fatigue III (5 min) to players within 50 blocks */
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && ($this->curseTicks -= $tickDiff) <= 0){
			$this->curseTicks = 1200;
			foreach($this->getWorld()->getPlayers() as $player){
				if(!$player->isCreative() && !$player->isSpectator() && $player->getPosition()->distanceSquared($this->getPosition()) < 50 * 50){
					$player->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::MINING_FATIGUE(), 6000, 2));
					$player->getNetworkSession()->sendDataPacket(\pocketmine\network\mcpe\protocol\LevelEventPacket::create(\pocketmine\network\mcpe\protocol\types\LevelEvent::GUARDIAN_CURSE, 0, $player->getPosition()));
				}
			}
		}
		return $update;
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::ELDER, true); }
	protected const ENTITY_ID = EntityIds::ELDER_GUARDIAN;
	protected const DISPLAY_NAME = "Elder Guardian";
	protected const SPAWN_EGG_GETTER = "ELDER_GUARDIAN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

/**
 * BetterPMMP: vanilla happy ghast (1.21.90). A ghastling grows up in 20
 * minutes (snowballs speed it up by 10 % and heal it). A grown happy ghast
 * takes a harness (any colour); with it up to four players ride on top and
 * the first one flies it in the looking direction (jump: up). Shears take the
 * harness off again. It follows players holding snowballs and never attacks.
 */
class HappyGhastMob extends GenericFlyingAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\RideableTrait;
	protected const ENTITY_ID = EntityIds::HAPPY_GHAST;
	protected const DISPLAY_NAME = "Happy Ghast";
	protected const SPAWN_EGG_GETTER = "HAPPY_GHAST_SPAWN_EGG";
	protected const HEIGHT = 4.0;
	protected const WIDTH = 4.0;
	protected const GRAVITY = 0.0;
	private const GROW_TICKS = 24000;
	private bool $ghastling = false;
	private int $growTicks = 0;
	private ?Item $harness = null;
	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(4.0, 4.0); }
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth(20);
		$this->setGhastling($nbt->getByte("BetterPMMPGhastling", 0) === 1);
		$this->growTicks = $nbt->getInt("BetterPMMPGrowTicks", $this->ghastling ? self::GROW_TICKS : 0);
		$harness = $nbt->getCompoundTag("BetterPMMPHarness");
		if($harness !== null){ try{ $this->harness = Item::nbtDeserialize($harness); }catch(\Exception){ $this->harness = null; } }
		$this->setPersistent();
	}
	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT()->setByte("BetterPMMPGhastling", $this->ghastling ? 1 : 0)->setInt("BetterPMMPGrowTicks", $this->growTicks);
		if($this->harness !== null){ $nbt->setTag("BetterPMMPHarness", $this->harness->nbtSerialize()); }
		return $nbt;
	}
	public function isGhastling() : bool{ return $this->ghastling; }
	public function setGhastling(bool $baby) : void{
		$this->ghastling = $baby;
		$this->growTicks = $baby ? self::GROW_TICKS : 0;
		$this->setScale($baby ? 0.2375 : 1.0);
		$this->networkPropertiesDirty = true;
	}
	public function getBodyArmor() : Item{ return $this->harness ?? VanillaItems::AIR(); }
	private static function isHarness(Item $item) : bool{ return $item instanceof \pocketmine\item\GenericBedrockItem && str_ends_with($item->getBedrockName(), "_harness"); }
	private static function isSnowball(Item $item) : bool{ return $item->getTypeId() === VanillaItems::SNOWBALL()->getTypeId(); }

	public function getMaxRiders() : int{ return 4; }
	public function getSeatPosition(int $seat) : \pocketmine\math\Vector3{
		return match($seat){ 0 => new \pocketmine\math\Vector3(0, 4.0, 1.0), 1 => new \pocketmine\math\Vector3(1.0, 4.0, 0), 2 => new \pocketmine\math\Vector3(0, 4.0, -1.0), default => new \pocketmine\math\Vector3(-1.0, 4.0, 0) };
	}
	public function isControlledByDriver() : bool{ return $this->harness !== null && \pocketmine\entity\riding\RidingManager::getDriver($this) instanceof Player; }
	public function canBeLeashed() : bool{ return true; }

	public function getInteractButtonText(Player $player) : string{
		$held = $player->getInventory()->getItemInHand();
		if($this->ghastling){ return self::isSnowball($held) ? "action.interact.feed" : ""; }
		if($this->harness === null){ return self::isHarness($held) ? "action.interact.equipharness" : ""; }
		if($held->getTypeId() === VanillaItems::SHEARS()->getTypeId() && count(\pocketmine\entity\riding\RidingManager::getRiders($this)) === 0){ return "action.interact.removeharness"; }
		return \pocketmine\entity\riding\RidingManager::getVehicle($player) === $this ? "" : "action.interact.ride.horse";
	}

	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if(self::isSnowball($held) && ($this->ghastling || $this->getHealth() < $this->getMaxHealth())){
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->heal(new \pocketmine\event\entity\EntityRegainHealthEvent($this, 1, \pocketmine\event\entity\EntityRegainHealthEvent::CAUSE_EATING));
			if($this->ghastling){ $this->growTicks = max(0, $this->growTicks - (int) (self::GROW_TICKS * 0.1)); }
			$this->getWorld()->addParticle($this->getPosition()->add(0, 1, 0), new \pocketmine\world\particle\HappyVillagerParticle());
			return true;
		}
		if($this->ghastling){ return false; }
		if($this->harness === null && self::isHarness($held)){
			$this->harness = (clone $held)->setCount(1);
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->broadcastEquipment();
			$this->networkPropertiesDirty = true;
			return true;
		}
		if($this->harness !== null && $held->getTypeId() === VanillaItems::SHEARS()->getTypeId() && count(\pocketmine\entity\riding\RidingManager::getRiders($this)) === 0){
			$this->getWorld()->dropItem($this->getPosition()->add(0, 1, 0), $this->harness);
			$this->harness = null;
			$this->broadcastEquipment();
			$this->networkPropertiesDirty = true;
			return true;
		}
		if($this->harness !== null && !$player->isSneaking() && \pocketmine\entity\riding\RidingManager::getVehicle($player) !== $this){
			return \pocketmine\entity\riding\RidingManager::mount($player, $this);
		}
		return false;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->ghastling && $this->isAlive() && ($this->growTicks -= $tickDiff) <= 0){
			$this->setGhastling(false);
		}
		return $update;
	}

	protected function cruiseSpeed() : float{ return 0.05; }
	protected function tickWandering(int $tickDiff) : void{
		$this->setSyncedActorProperty("minecraft:can_move", count(\pocketmine\entity\riding\RidingManager::getRiders($this)) === 0 || $this->isControlledByDriver());
		$driver = \pocketmine\entity\riding\RidingManager::getDriver($this);
		if($driver instanceof Player && $this->harness !== null){
			if($this->isClientDriven()){ return; }
			$location = $driver->getLocation();
			if($this->driverForward !== 0.0 || $this->driverStrafe !== 0.0 || $this->driverJumping){
				$dir = $driver->getDirectionVector();
				$yaw = deg2rad($this->driverYaw);
				$speed = 0.18;
				$vx = ($dir->x * $this->driverForward + cos($yaw) * $this->driverStrafe) * $speed;
				$vz = ($dir->z * $this->driverForward + sin($yaw) * $this->driverStrafe) * $speed;
				$vy = $dir->y * $this->driverForward * $speed + ($this->driverJumping ? 0.15 : 0.0);
				$this->steer($vx, $vy, $vz, 0.15, 0.0);
				$this->setRotation(self::turn($this->getLocation()->yaw, $location->getYaw(), 8.0), 0.0);
			}else{
				$this->steer(0.0, 0.0, 0.0, 0.1, 0.0);
			}
			return;
		}
		if(count(\pocketmine\entity\riding\RidingManager::getRiders($this)) > 0){
			$this->hover(); // passengers without a harnessed driver
			return;
		}
		// follow players holding snowballs
		foreach($this->getWorld()->getPlayers() as $player){
			if(self::isSnowball($player->getInventory()->getItemInHand()) && ($d = $player->getPosition()->distance($this->getPosition())) < 16 && $d > 3){
				$to = $player->getPosition()->add(0, 2, 0)->subtractVector($this->getPosition());
				$len = max(0.1, $to->length());
				$this->steer($to->x / $len * 0.09, $to->y / $len * 0.09, $to->z / $len * 0.09, 0.08, 6.0);
				return;
			}
		}
		parent::tickWandering($tickDiff);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::BABY, $this->ghastling);
		$properties->setGenericFlag(EntityMetadataFlags::SADDLED, $this->harness !== null);
		$properties->setGenericFlag(EntityMetadataFlags::CAN_FLY, true);
		$properties->setGenericFlag(EntityMetadataFlags::TAMED, true);
		$properties->setGenericFlag(EntityMetadataFlags::BODY_ROTATION_ALWAYS_FOLLOWS_HEAD, true);
		$properties->setGenericFlag(EntityMetadataFlags::COLLIDABLE, !$this->ghastling);
		$properties->setGenericFlag(EntityMetadataFlags::WASD_CONTROLLED, $this->isControlledByDriver());
	}

	public function getDrops() : array{ return $this->harness !== null ? [$this->harness] : []; }
	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }
}

class HoglinMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::HOGLIN;
	protected const DISPLAY_NAME = "Hoglin";
	protected const SPAWN_EGG_GETTER = "HOGLIN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/** BetterPMMP: hoglins throw their target up, and keep away from warped fungus */
	protected function onMeleeHit(\pocketmine\entity\Living $target) : void{ parent::onMeleeHit($target); $motion = $target->getMotion(); $target->setMotion(new \pocketmine\math\Vector3($motion->x, 0.5, $motion->z)); }
	protected function tickWandering(int $tickDiff) : void{
		if(mt_rand(1, 40) === 1 && ($fungus = $this->findWarpedFungus()) !== null){ $this->startPanic($fungus, 60); }
		if($this->isPanicking()){ \pocketmine\entity\Mob::tickWandering($tickDiff); return; }
		parent::tickWandering($tickDiff);
	}
	private function findWarpedFungus() : ?\pocketmine\math\Vector3{
		$pos = $this->getPosition()->floor(); $world = $this->getWorld();
		for($dx = -7; $dx <= 7; ++$dx){ for($dy = -2; $dy <= 2; ++$dy){ for($dz = -7; $dz <= 7; ++$dz){
			$y = $pos->getFloorY() + $dy;
			if($y >= $world->getMinY() && $y < $world->getMaxY() && $world->getBlockAt($pos->getFloorX() + $dx, $y, $pos->getFloorZ() + $dz)->getTypeId() === \pocketmine\block\BlockTypeIds::WARPED_FUNGUS){ return $pos->add($dx, $dy, $dz); }
		} } }
		return null;
	}
}

class HorseMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\MountableAnimalTrait;
	protected function mountKind() : string{ return "horse"; }
	protected const ENTITY_ID = EntityIds::HORSE;
	protected const DISPLAY_NAME = "Horse";
	protected const SPAWN_EGG_GETTER = "HORSE_SPAWN_EGG";
	protected const HEIGHT = 1.4;
	protected const WIDTH = 1.6;
}

class HuskMob extends GenericHostileMob{
	/** BetterPMMP: vanilla husk - its hits make the target hungry (7 s) */
	protected function onMeleeHit(\pocketmine\entity\Living $target) : void{ parent::onMeleeHit($target); $target->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::HUNGER(), 140)); }
	protected const ENTITY_ID = EntityIds::HUSK;
	/** BetterPMMP: husks of camel husk jockeys carry an iron spear (shown in the hand, dropped with 8.5 %) */
	private bool $hasSpear = false;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->hasSpear = $nbt->getByte("BetterPMMPSpear", 0) === 1; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPSpear", $this->hasSpear ? 1 : 0); }
	public function giveSpear() : void{ $this->hasSpear = true; $this->broadcastHandItems(); }
	protected function shownHandItem() : ?Item{ return $this->hasSpear ? VanillaItems::IRON_SPEAR() : null; }
	public function getDrops() : array{ $drops = parent::getDrops(); if($this->hasSpear && mt_rand(0, 999) < 85){ $drops[] = VanillaItems::IRON_SPEAR()->setDamage(mt_rand(0, 100)); } return $drops; }
	protected const DISPLAY_NAME = "Husk";
	protected const SPAWN_EGG_GETTER = "HUSK_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class IronGolemMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::IRON_GOLEM;
	protected const DISPLAY_NAME = "Iron Golem";
	protected const SPAWN_EGG_GETTER = "IRON_GOLEM_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	private ?Living $golemTarget = null;
	private int $golemScan = 0;
	private int $flowerTicks = 0;
	/** a copper golem takes the poppy and wears it */
	private function giveFlower() : void{
		$golem = \pocketmine\entity\ai\MobBehaviours::nearest($this, 6.0, fn(Entity $e) : bool => $e instanceof CopperGolem && $e->isAlive() && !$e->hasFlower());
		if($golem instanceof CopperGolem){ $golem->setFlower(true); }
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		parent::attack($source);
		if($this->isAlive() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Living && !($damager instanceof Player && ($damager->isCreative() || $damager->isSpectator()))){
			$this->golemTarget = $damager;
		}
	}
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return false; }
	protected function tickWandering(int $tickDiff) : void{
		// vanilla: iron golems attack every hostile mob except creepers within 16 blocks, and whoever hurts them
		$this->golemScan -= $tickDiff;
		if($this->golemTarget !== null && (!$this->golemTarget->isAlive() || $this->golemTarget->isClosed() || $this->golemTarget->getWorld() !== $this->getWorld() || $this->golemTarget->getPosition()->distanceSquared($this->getPosition()) > 32 * 32)){
			$this->golemTarget = null;
		}
		if($this->golemTarget === null && $this->golemScan <= 0){
			$this->golemScan = 10;
			$closest = 16.0 * 16.0;
			foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(16, 8, 16), $this) as $entity){
				if(!($entity instanceof GenericHostileMob || $entity instanceof Zombie) || $entity instanceof CreeperMob || !$entity->isAlive()){
					continue;
				}
				$distance = $this->getPosition()->distanceSquared($entity->getPosition());
				if($distance < $closest){
					$this->golemTarget = $entity;
					$closest = $distance;
				}
			}
		}
		$target = $this->golemTarget;
		if($this->getTargetEntityId() !== $target?->getId()){ $this->setTargetEntity($target); } // raises its arms
		if($target === null){
			if($this->flowerTicks > 0){
				// holds a poppy out to a villager child or a copper golem
				$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
				if(($this->flowerTicks -= $tickDiff) <= 0){ $this->flowerTicks = 0; $this->giveFlower(); $this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::IRON_GOLEM_WITHDRAW_FLOWER); }
				return;
			}
			if(mt_rand(1, 8000) === 1 && $this->getWorld()->getTimeOfDay() < \pocketmine\world\World::TIME_SUNSET){
				$child = \pocketmine\entity\ai\MobBehaviours::nearest($this, 6.0, fn(Entity $e) : bool => ($e instanceof Villager && $e->isAlive() && $e->isBaby()) || ($e instanceof CopperGolem && $e->isAlive() && !$e->hasFlower()));
				if($child instanceof Living){
					[$yaw] = $this->anglesTo($child->getEyePos()); $this->setRotation($yaw, 0.0);
					$this->getNavigator()->stop();
					$this->flowerTicks = 400;
					$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::IRON_GOLEM_OFFER_FLOWER);
					return;
				}
			}
			parent::tickWandering($tickDiff);
			return;
		}
		if($this->flowerTicks > 0){ $this->flowerTicks = 0; $this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::IRON_GOLEM_WITHDRAW_FLOWER); }
		$navigator = $this->getNavigator();
		$navigator->moveTo($target->getPosition(), $this->getWalkSpeed(true), 1.0);
		$navigator->tick($tickDiff);
		$reach = \pocketmine\entity\ai\MobStats::reachSq($this->getSize()->getWidth(), $target->getSize()->getWidth());
		if($this->getPosition()->distanceSquared($target->getPosition()) <= $reach && $this->meleeCooldown <= 0){
			$this->meleeCooldown = 20;
			$this->swingArm();
			$this->playNamedSound("mob.irongolem.throw");
			$damage = 7 + mt_rand(0, 14);
			if($target instanceof Player){
				$damage = \pocketmine\entity\ai\MobStats::scaleDamage($damage, $this->getWorld()->getDifficulty());
			}
			$event = new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage);
			$target->attack($event);
			if(!$event->isCancelled()){ $target->addMotion(0, 0.4, 0); }
		}
	}
}

class LlamaMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::LLAMA;
	protected const DISPLAY_NAME = "Llama";
	protected const SPAWN_EGG_GETTER = "LLAMA_SPAWN_EGG";
	protected const HEIGHT = 0.9;
	protected const WIDTH = 1.87;
	/** BetterPMMP: taming, chest (3 slots per strength), carpet, inventory */
	use \pocketmine\entity\riding\LlamaCarrierTrait;
	/** BetterPMMP: llamas spit at whoever hurt them (1 damage, every 2 s, up to 12 blocks) */
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; }
	private int $spitCooldown = 0;
	protected function tickCombat(\pocketmine\entity\Living $target, int $tickDiff) : void{
		$this->spitCooldown -= $tickDiff;
		$distance = $this->getPosition()->distance($target->getPosition());
		$navigator = $this->getNavigator();
		if($distance > 6){ $navigator->moveTo($target->getPosition(), $this->getWalkSpeed(true), 4.0); $navigator->tick($tickDiff); }else{ $navigator->stop(); }
		$dx = $target->getPosition()->x - $this->getPosition()->x; $dz = $target->getPosition()->z - $this->getPosition()->z;
		if($dx * $dx + $dz * $dz > 0.0001){ $this->setRotation(rad2deg(atan2(-$dx, $dz)), 0.0); }
		if($this->spitCooldown <= 0 && $distance <= 12 && $this->canSeeEntity($target)){
			$this->spitCooldown = 40;
			$eye = $this->getEyePos(); $this->getWorld()->broadcastPacketToViewers($eye, \pocketmine\network\mcpe\protocol\PlaySoundPacket::create("mob.llama.spit", $eye->x, $eye->y, $eye->z, 1.0, 1.0, 0, false, null, null));
			$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.6 + $distance * 0.12, 0)->subtractVector($eye);
			$spit = new \pocketmine\entity\projectile\LlamaSpit(Location::fromObject($eye, $this->getWorld()), $this);
			$spit->setMotion($aim->normalize()->multiply(1.5));
			$spit->spawnToAll();
		}
	}
	/** BetterPMMP: llama caravans - llamas follow a leashed llama (or the llama in front of them), up to 10 in a row */
	private ?int $caravanHead = null;
	private int $caravanScan = 0;
	private function caravanLength(\pocketmine\entity\Living $llama) : int{
		$n = 0;
		while(($llama instanceof LlamaMob || $llama instanceof TraderLlamaMob) && $n < 12){ $id = $llama->caravanHeadId(); if($id === null){ break; } $llama = $this->getWorld()->getEntity($id); ++$n; }
		return $n;
	}
	public function caravanHeadId() : ?int{ return $this->caravanHead; }
	private function hasFollower(\pocketmine\entity\Entity $llama) : bool{
		foreach($this->getWorld()->getNearbyEntities($llama->getBoundingBox()->expandedCopy(10, 4, 10)) as $e){ if(($e instanceof LlamaMob || $e instanceof TraderLlamaMob) && $e !== $this && $e->caravanHeadId() === $llama->getId()){ return true; } }
		return false;
	}
	protected function tickCaravan(int $tickDiff) : bool{
		if($this->getLeashHolder() !== null || $this->isBaby()){ $this->caravanHead = null; return false; }
		$head = $this->caravanHead === null ? null : $this->getWorld()->getEntity($this->caravanHead);
		if(!($head instanceof LlamaMob || $head instanceof TraderLlamaMob) || !$head->isAlive() || $head->getPosition()->distanceSquared($this->getPosition()) > 16 * 16 || ($head->getLeashHolder() === null && $head->caravanHeadId() === null)){
			$this->caravanHead = null;
			if(($this->caravanScan -= $tickDiff) > 0){ return false; }
			$this->caravanScan = 40;
			$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 8.0, fn(Entity $e) : bool => ($e instanceof LlamaMob || $e instanceof TraderLlamaMob) && $e->isAlive() && ($e->getLeashHolder() !== null || $e->caravanHeadId() !== null) && $e->caravanHeadId() !== $this->getId() && !$this->hasFollower($e) && $this->caravanLength($e) < 9);
			if($found === null){ return false; }
			$this->caravanHead = $found->getId();
			$head = $found;
		}
		if($head->getPosition()->distanceSquared($this->getPosition()) > 9){
			$navigator = $this->getNavigator();
			$navigator->moveTo($head->getPosition(), $this->getWalkSpeed(true), 2.0);
			$navigator->tick($tickDiff);
		}
		return true;
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->getCombatTarget() === null && !$this->isPanicking() && $this->tickCaravan($tickDiff)){ return; }
		$this->combatTickWandering($tickDiff);
	}
}

class MooshroomMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::MOOSHROOM;
	protected const DISPLAY_NAME = "Mooshroom";
	protected const SPAWN_EGG_GETTER = "MOOSHROOM_SPAWN_EGG";
	protected const HEIGHT = 1.4;
	protected const WIDTH = 0.9;
	/** BetterPMMP: shears turn a mooshroom into a cow (5 mushrooms), a bowl gives mushroom stew */
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($held instanceof \pocketmine\item\Shears && !$this->isBaby()){
			for($i = 0; $i < 5; ++$i){ $this->getWorld()->dropItem($this->getPosition()->add(0, 1, 0), VanillaBlocks::RED_MUSHROOM()->asItem()); }
			$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CONVERT_MOOSHROOM));
			if($player->hasFiniteResources()){ $held->applyDamage(1); $player->getInventory()->setItemInHand($held); }
			\pocketmine\entity\ai\MobBehaviours::transform($this, Cow::class);
			return true;
		}
		if($held->getTypeId() === VanillaItems::BOWL()->getTypeId() && !$this->isBaby()){
			$stew = VanillaItems::MUSHROOM_STEW();
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			if($held->isNull()){ $player->getInventory()->setItemInHand($stew); }else{ $player->getInventory()->addItem($stew); }
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}
}

class MuleMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\MountableAnimalTrait;
	protected function mountKind() : string{ return "horse"; }
	protected const ENTITY_ID = EntityIds::MULE;
	protected const DISPLAY_NAME = "Mule";
	protected const SPAWN_EGG_GETTER = "MULE_SPAWN_EGG";
	protected const HEIGHT = 1.4;
	protected const WIDTH = 1.6;
}

class NautilusMob extends GenericSwimmingAnimalMob implements \pocketmine\entity\riding\Rideable{
	/** BetterPMMP: tamed with pufferfish, saddled and ridden under water; the rider can breathe there */
	use \pocketmine\entity\riding\MountableAnimalTrait;
	protected function mountKind() : string{ return "nautilus"; }
	public function isBaby() : bool{ return false; }
	protected const ENTITY_ID = EntityIds::NAUTILUS;
	protected const DISPLAY_NAME = "Nautilus";
	protected const SPAWN_EGG_GETTER = "NAUTILUS_SPAWN_EGG";
	protected const HEIGHT = 0.95;
	protected const WIDTH = 0.875;
	protected function initEntity(CompoundTag $nbt) : void{ $this->setMaxHealth(15); parent::initEntity($nbt); }
}

class NpcMob extends GenericAnimalMob{
	/** BetterPMMP: stands still, cannot be hurt in survival, talks through dialogues ({@link \pocketmine\entity\npc\NpcDialogues}) */
	use \pocketmine\entity\npc\NpcTrait;
	protected const ENTITY_ID = EntityIds::NPC;
	protected const DISPLAY_NAME = "NPC";
	protected const SPAWN_EGG_GETTER = "NPC_SPAWN_EGG";
	protected const HEIGHT = 2.1;
	protected const WIDTH = 0.6;
}

class OcelotMob extends GenericFelineMob{
	protected function preyIds() : array{ return [EntityIds::CHICKEN, EntityIds::TURTLE]; }
	protected const ENTITY_ID = EntityIds::OCELOT;
	protected const DISPLAY_NAME = "Ocelot";
	protected const SPAWN_EGG_GETTER = "OCELOT_SPAWN_EGG";
	protected const HEIGHT = 0.6;
	protected const WIDTH = 0.7;
}

class PandaMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::PANDA;
	protected const DISPLAY_NAME = "Panda";
	protected const SPAWN_EGG_GETTER = "PANDA_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/**
	 * BetterPMMP: pandas have a personality (main gene). Aggressive and normal
	 * pandas fight back, worried ones run away and hide from thunderstorms,
	 * lazy ones are slow and lie on their backs, playful ones and children roll
	 * around, weak children sneeze. Pandas sit down to eat bamboo from the ground.
	 */
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; shouldFleeFromAttacker as private combatShouldFlee; attack as private combatAttack; }
	private const GENES = ["normal" => 30, "lazy" => 10, "worried" => 10, "playful" => 10, "brown" => 2, "weak" => 10, "aggressive" => 10];
	private const NONE = 0, SITTING = 1, EATING = 2, LYING = 3, ROLLING = 4, SNEEZING = 5, SCARED = 6;
	private const FLAGS = [
		self::SITTING => [EntityMetadataFlags::SITTING], self::EATING => [EntityMetadataFlags::SITTING, EntityMetadataFlags::EATING], self::LYING => [EntityMetadataFlags::LAYING_DOWN],
		self::ROLLING => [EntityMetadataFlags::ROLLING], self::SNEEZING => [EntityMetadataFlags::SNEEZING], self::SCARED => [EntityMetadataFlags::SITTING, EntityMetadataFlags::SCARED],
	];
	private string $gene = "normal";
	private int $pose = self::NONE;
	private int $poseTicks = 0;
	private int $poseAge = 0;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$gene = $nbt->getString("MainGene", "");
		if(!isset(self::GENES[$gene])){
			$roll = mt_rand(1, array_sum(self::GENES));
			foreach(self::GENES as $name => $weight){ $roll -= $weight; if($roll <= 0){ $gene = $name; break; } }
		}
		$this->gene = $gene;
	}
	public function saveNBT() : CompoundTag{ $nbt = parent::saveNBT(); $nbt->setString("MainGene", $this->gene); return $nbt; }
	public function getGene() : string{ return $this->gene; }
	private const GENE_VARIANT = ["normal" => 0, "lazy" => 1, "worried" => 2, "playful" => 3, "brown" => 4, "weak" => 5, "aggressive" => 6];
	protected function shownHandItem() : ?Item{ return $this->pose === self::EATING ? VanillaBlocks::BAMBOO()->asItem() : VanillaItems::AIR(); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		// the client renders the panda by its main gene (variant); brown and weak look different
		$properties->setInt(EntityMetadataProperties::VARIANT, self::GENE_VARIANT[$this->gene] ?? 0);
		$properties->setInt(EntityMetadataProperties::MARK_VARIANT, self::GENE_VARIANT[$this->gene] ?? 0);
		$sits = $this->pose === self::SITTING || $this->pose === self::EATING || $this->pose === self::SCARED ? 1.0 : 0.0;
		$lies = $this->pose === self::LYING ? 1.0 : 0.0;
		$properties->setFloat(EntityMetadataProperties::SITTING_AMOUNT, $sits);
		$properties->setFloat(EntityMetadataProperties::SITTING_AMOUNT_PREVIOUS, $sits);
		$properties->setFloat(EntityMetadataProperties::LAYING_AMOUNT, $lies);
		$properties->setFloat(EntityMetadataProperties::LAYING_AMOUNT_PREVIOUS, $lies);
		$properties->setInt(EntityMetadataProperties::EAT_COUNTER, $this->pose === self::EATING ? max(1, $this->poseAge) : 0);
	}
	private function setPose(int $pose, int $ticks = 0) : void{
		$wasEating = $this->pose === self::EATING;
		foreach(self::FLAGS[$this->pose] ?? [] as $flag){ $this->setAnimationFlag($flag, false); }
		$this->pose = $pose;
		$this->poseTicks = $ticks;
		$this->poseAge = 0;
		foreach(self::FLAGS[$pose] ?? [] as $flag){ $this->setAnimationFlag($flag, true); }
		if($pose !== self::NONE){ $this->getNavigator()->stop(); }
		$this->networkPropertiesDirty = true;
		if($wasEating !== ($pose === self::EATING)){ $this->broadcastHandItems(); }
	}
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return $this->gene === "worried" || $this->combatShouldFlee($source); }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->gene === "worried"){ \pocketmine\entity\Mob::attack($source); }else{ $this->combatAttack($source); }
		if(!$source->isCancelled() && $this->pose !== self::NONE){ $this->setPose(self::NONE); }
	}
	public function getWalkSpeed(bool $chasing = false) : float{ return parent::getWalkSpeed($chasing) * ($this->gene === "lazy" ? 0.6 : 1.0); }
	private function tickPose(int $tickDiff) : void{
		$before = $this->poseAge;
		$this->poseAge += $tickDiff;
		$this->poseTicks -= $tickDiff;
		$m = $this->getMotion();
		if($this->pose === self::ROLLING){
			if($before === 0 || ($before < 16 && $this->poseAge >= 16)){
				$yaw = deg2rad($this->getLocation()->getYaw()); $push = $this->isBaby() ? 0.1 : 0.2;
				$this->setMotion(new \pocketmine\math\Vector3(-sin($yaw) * $push * 2, 0.27, cos($yaw) * $push * 2));
			}
		}else{ $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0)); }
		if($this->pose === self::EATING){
			$this->networkPropertiesDirty = true;
			if(intdiv($before, 5) !== intdiv($this->poseAge, 5)){
				$this->playNamedSound("mob.panda.eat", 0.6);
				$bamboo = \pocketmine\network\mcpe\convert\TypeConverter::getInstance()->coreItemStackToNet(VanillaBlocks::BAMBOO()->asItem());
				$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::EATING_ITEM, ($bamboo->getId() << 16) | $bamboo->getMeta());
			}
		}
		if($this->pose === self::SNEEZING && $before < 15 && $this->poseAge >= 15){
			$this->playNamedSound("mob.panda.sneeze");
			if(mt_rand(1, 700) === 1){ $this->getWorld()->dropItem($this->getPosition()->add(0, 0.3, 0), VanillaItems::SLIMEBALL()); }
			foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(10, 5, 10), $this) as $e){ if($e instanceof PandaMob && !$e->isBaby() && $e->isOnGround()){ $e->startle(); } }
		}
		if($this->pose === self::SCARED && $this->getWorld()->getWeather()->isThundering()){ return; }
		if($this->poseTicks <= 0){
			if($this->pose === self::EATING){ $this->heal(new \pocketmine\event\entity\EntityRegainHealthEvent($this, 2, \pocketmine\event\entity\EntityRegainHealthEvent::CAUSE_EATING)); }
			$this->setPose(self::NONE);
		}
	}
	/** jumps when a child sneezes */
	public function startle() : void{ if($this->pose === self::NONE){ $m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3($m->x, 0.42, $m->z)); } }
	protected function tickWandering(int $tickDiff) : void{
		if($this->pose !== self::NONE){
			if($this->isPanicking() || $this->getCombatTarget() !== null || $this->getLoveTicks() > 0){ $this->setPose(self::NONE); }
			else{ $this->tickPose($tickDiff); return; }
		}
		if($this->isOnGround() && !$this->isPanicking() && $this->getCombatTarget() === null && $this->getLoveTicks() === 0){
			if($this->gene === "worried" && $this->getWorld()->getWeather()->isThundering()){ $this->setPose(self::SCARED, 20); return; }
			if(mt_rand(1, 20) === 1){
				$bamboo = \pocketmine\entity\ai\MobBehaviours::nearest($this, 1.8, fn(Entity $e) : bool => $e instanceof \pocketmine\entity\object\ItemEntity && !$e->isFlaggedForDespawn() && $e->getItem()->getTypeId() === VanillaBlocks::BAMBOO()->asItem()->getTypeId());
				if($bamboo instanceof \pocketmine\entity\object\ItemEntity){
					$stack = $bamboo->getItem();
					if($stack->getCount() > 1){ $bamboo->setStackSize($stack->getCount() - 1); }else{ $bamboo->flagForDespawn(); }
					$this->setPose(self::EATING, 100);
					return;
				}
			}
			$roll = mt_rand(1, 6000);
			if($this->isBaby() && $roll <= ($this->gene === "weak" ? 12 : 1)){ $this->setPose(self::SNEEZING, 20); $this->playNamedSound("mob.panda.presneeze"); return; }
			if($roll <= 100 && ($this->isBaby() ? $roll <= 12 : $this->gene === "playful" && $roll <= 20)){ $this->setPose(self::ROLLING, 32); return; }
			if($this->gene === "lazy" && $roll <= 15){ $this->setPose(self::LYING, mt_rand(200, 600)); return; }
			if($roll > 5990){ $this->setPose(self::SITTING, mt_rand(100, 400)); return; }
		}
		$this->combatTickWandering($tickDiff);
	}
}

class ParchedMob extends GenericRangedHostileMob{
	/** BetterPMMP: desert skeleton - does not burn in the sun, its arrows give Weakness */
	protected function burnsInDaylight() : bool{ return false; }
	protected function decorateArrow(\pocketmine\entity\projectile\Arrow $arrow) : void{ $arrow->setHitEffect(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::WEAKNESS(), 600)); }
	protected const ENTITY_ID = EntityIds::PARCHED;
	protected const DISPLAY_NAME = "Parched";
	protected const SPAWN_EGG_GETTER = "PARCHED_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class ParrotMob extends GenericFlyingAnimalMob implements TameablePet{
	protected const ENTITY_ID = EntityIds::PARROT;
	use TameableTrait;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initTameable($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveTameable(parent::saveNBT()); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $this->syncTameable($properties); }
	/** BetterPMMP: a tamed, standing parrot hops onto its owner's shoulder (max. 2) and leaves when the owner jumps, falls, swims, flies or sleeps. */
	private ?Player $shoulder = null;
	private int $shoulderCooldown = 0;
	/** dances next to a playing jukebox */
	private bool $dances = false;
	/** @var array<int, int> owner id => parrots on the shoulders */
	private static array $onShoulders = [];
	private function shoulderLink(int $type) : void{
		if($this->shoulder === null){ return; }
		$pk = \pocketmine\network\mcpe\protocol\SetActorLinkPacket::create(new \pocketmine\network\mcpe\protocol\types\entity\EntityLink($this->shoulder->getId(), $this->getId(), $type, true, false, 0.0));
		foreach([$this->shoulder, ...$this->shoulder->getViewers()] as $viewer){ if($viewer->isConnected()){ $viewer->getNetworkSession()->sendDataPacket($pk); } }
	}
	private function leaveShoulder() : void{
		if($this->shoulder === null){ return; }
		$this->shoulderLink(\pocketmine\network\mcpe\protocol\types\entity\EntityLink::TYPE_REMOVE);
		$id = $this->shoulder->getId();
		self::$onShoulders[$id] = max(0, (self::$onShoulders[$id] ?? 1) - 1);
		$this->shoulder = null;
		$this->shoulderCooldown = 100;
		$this->getNetworkProperties()->setGenericFlag(EntityMetadataFlags::RIDING, false);
		$this->networkPropertiesDirty = true;
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->shoulderCooldown = max(0, $this->shoulderCooldown - $tickDiff);
		$owner = $this->shoulder;
		if($owner !== null){
			if(!$owner->isConnected() || !$owner->isAlive() || $owner->getWorld() !== $this->getWorld() || $owner->getFallDistance() > 0.4 || $owner->isUnderwater() || $owner->isFlying() || $owner->isGliding() || $owner->isSleeping() || $this->isSitting()){
				$this->leaveShoulder();
			}else{
				$this->teleport($owner->getPosition()->add(0, 1.4, 0));
				return;
			}
		}
		if($this->isTamed() && !$this->isSitting() && $this->shoulderCooldown === 0 && ($o = $this->getOwner()) !== null && $o->getWorld() === $this->getWorld()
			&& $o->isOnGround() && !$o->isSneaking() && (self::$onShoulders[$o->getId()] ?? 0) < 2 && $o->getPosition()->distanceSquared($this->getPosition()) < 2.5 * 2.5){
			$this->shoulder = $o;
			self::$onShoulders[$o->getId()] = (self::$onShoulders[$o->getId()] ?? 0) + 1;
			$this->getNetworkProperties()->setGenericFlag(EntityMetadataFlags::RIDING, true);
			$this->networkPropertiesDirty = true;
			$this->shoulderLink(\pocketmine\network\mcpe\protocol\types\entity\EntityLink::TYPE_PASSENGER);
			return;
		}
		if($this->ticksLived % 20 === 0){ $this->dances = \pocketmine\block\tile\Jukebox::isPlayingNear($this->getPosition(), 3.5); $this->setAnimationFlag(EntityMetadataFlags::DANCING, $this->dances); }
		if($this->dances){ $this->steer(0.0, $this->isOnGround() ? 0.0 : -0.1, 0.0, 0.3, 0.0); return; }
		if(!$this->tickPet($tickDiff)){ parent::tickWandering($tickDiff); }
	}
	public function spawnTo(Player $player) : void{
		parent::spawnTo($player);
		if($this->shoulder !== null && $player !== $this->shoulder){
			$player->getNetworkSession()->sendDataPacket(\pocketmine\network\mcpe\protocol\SetActorLinkPacket::create(new \pocketmine\network\mcpe\protocol\types\entity\EntityLink($this->shoulder->getId(), $this->getId(), \pocketmine\network\mcpe\protocol\types\entity\EntityLink::TYPE_PASSENGER, true, false, 0.0)));
		}
	}
	protected function onDispose() : void{ $this->leaveShoulder(); parent::onDispose(); }
	/** a parrot on a shoulder cannot be hit by its owner */
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->shoulder !== null && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && $source->getDamager() === $this->shoulder){ $source->cancel(); }
		parent::attack($source);
	}
	protected function getTamingItems() : array{ return [VanillaItems::WHEAT_SEEDS(), VanillaItems::MELON_SEEDS(), VanillaItems::PUMPKIN_SEEDS(), VanillaItems::BEETROOT_SEEDS(), VanillaItems::TORCHFLOWER_SEEDS()]; }
	protected function getTameChance() : int{ return 10; }
	/** a cookie poisons a parrot (vanilla) */
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($held->equals(VanillaItems::COOKIE(), false, false)){
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::POISON(), 20 * 60, 0));
			$this->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($player, $this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, 1000));
			return true;
		}
		return $this->tameableInteract($player) ?? parent::onInteract($player, $clickPos);
	}
	protected const DISPLAY_NAME = "Parrot";
	protected const SPAWN_EGG_GETTER = "PARROT_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.9;
}

class PhantomMob extends GenericHostileFlyingMob{
	/** BetterPMMP: vanilla phantom - circles 10-20 blocks above its target and swoops down to bite (6 damage), then climbs again; burns in daylight */
	private int $swoopCooldown = 100;
	private bool $swooping = false;
	private float $circleAngle = 0.0;
	private int $circleDirection = 1;
	protected function burnsInDaylight() : bool{ return true; }
	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }
	private function endSwoop(int $cooldown) : void{ $this->swooping = false; $this->swoopCooldown = $cooldown; $this->circleDirection = mt_rand(0, 1) * 2 - 1; }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->nearestSurvivalPlayer(64);
		if($target === null){ $this->swooping = false; GenericFreeMotionMob::tickWandering($tickDiff); return; }
		$pos = $this->getPosition();
		$tpos = $target->getPosition();
		if($this->swooping){
			$to = $tpos->add(0, 1.0, 0)->subtractVector($pos);
			$len = max(0.01, $to->length());
			$speed = 0.6;
			$this->steer($to->x / $len * $speed, $to->y / $len * $speed, $to->z / $len * $speed, 0.2, 15.0);
			$this->setRotation($this->getLocation()->yaw, -rad2deg(atan2($to->y, max(0.01, sqrt($to->x * $to->x + $to->z * $to->z)))));
			if($this->getBoundingBox()->expandedCopy(0.3, 0.3, 0.3)->intersectsWith($target->getBoundingBox())){
				if($this->meleeCooldown <= 0){
					$this->meleeCooldown = 20;
					$this->swingArm();
					$this->playNamedSound("mob.phantom.bite");
					\pocketmine\entity\ai\MobBehaviours::hit($this, $target, \pocketmine\entity\ai\MobStats::scaleDamage(6.0, $this->getWorld()->getDifficulty()));
				}
				$this->endSwoop(mt_rand(100, 200));
			}elseif($this->isCollided){ $this->endSwoop(60); }
			return;
		}
		$this->circleAngle += 0.03 * $tickDiff * $this->circleDirection;
		$goal = $tpos->add(cos($this->circleAngle) * 12, 14 + sin($this->circleAngle * 0.7) * 3, sin($this->circleAngle) * 12);
		$to = $goal->subtractVector($pos);
		$len = max(0.1, $to->length());
		$speed = min(0.45, 0.15 + $len * 0.03);
		$this->steer($to->x / $len * $speed, $to->y / $len * $speed, $to->z / $len * $speed, 0.12, 8.0);
		if(($this->swoopCooldown -= $tickDiff) <= 0 && $this->seesPlayer($target)){ $this->swooping = true; $this->playNamedSound("mob.phantom.swoop", 3.0); }
	}
	protected const ENTITY_ID = EntityIds::PHANTOM;
	protected const DISPLAY_NAME = "Phantom";
	protected const SPAWN_EGG_GETTER = "PHANTOM_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class PiglinMob extends GenericRangedHostileMob{
	private int $barterTicks = 0;
	private int $angerTicks = 0;
	private bool $archer = false;
	private ?Player $barterWith = null;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->archer = $nbt->getByte("BetterPMMPCrossbow", mt_rand(0, 1)) === 1; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPCrossbow", $this->archer ? 1 : 0); }
	protected function heldWeapon() : Item{ return $this->archer ? (\pocketmine\item\ExtraVanillaItems::get("minecraft:crossbow") ?? VanillaItems::GOLDEN_SWORD()) : VanillaItems::GOLDEN_SWORD(); }
	protected function shownOffHandItem() : ?Item{ return $this->barterTicks > 0 ? VanillaItems::GOLD_INGOT() : VanillaItems::AIR(); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setInt(EntityMetadataProperties::VARIANT, $this->archer ? 0 : 1); }
	private static function wearsGold(Player $player) : bool{
		foreach($player->getArmorInventory()->getContents() as $item){ if(str_contains(strtolower($item->getVanillaName()), "gold")){ return true; } }
		return false;
	}
	protected function isValidCombatTarget(Living $target, bool $keep) : bool{
		if($target instanceof Player && $this->angerTicks <= 0 && self::wearsGold($target)){ return false; }
		return parent::isValidCombatTarget($target, $keep);
	}
	private function setBartering(int $ticks) : void{
		$this->barterTicks = $ticks;
		$this->setAnimationFlag(EntityMetadataFlags::ADMIRING, $ticks > 0);
		$this->broadcastHandItems();
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		parent::attack($source);
		if($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && $source->getDamager() instanceof Player){ $this->angerTicks = 600; if($this->barterTicks > 0){ $this->setBartering(0); } }
	}
	public function getInteractButtonText(Player $player) : string{
		return $this->barterTicks === 0 && $player->getInventory()->getItemInHand()->getTypeId() === VanillaItems::GOLD_INGOT()->getTypeId() ? "action.interact.barter" : "";
	}
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($this->barterTicks > 0 || $this->angerTicks > 0 || $held->getTypeId() !== VanillaItems::GOLD_INGOT()->getTypeId()){ return parent::onInteract($player, $clickPos); }
		if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
		$this->stopAiming();
		$this->setBartering(120);
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ADMIRE);
		$this->barterWith = $player;
		$this->getNavigator()->stop();
		return true;
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->angerTicks = max(0, $this->angerTicks - $tickDiff);
		if($this->barterTicks > 0){
			$this->getNavigator()->stop();
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			if(($this->barterTicks -= $tickDiff) <= 0){
				$this->setBartering(0);
				$loot = self::barterLoot();
				$to = $this->barterWith !== null && $this->barterWith->isConnected() && $this->barterWith->getWorld() === $this->getWorld() ? $this->barterWith->getPosition()->subtractVector($this->getPosition()) : $this->getDirectionVector();
				$len = max(0.1, $to->length());
				if($loot !== null){ $this->swingArm(); $this->getWorld()->dropItem($this->getPosition()->add(0, 1.2, 0), $loot, new \pocketmine\math\Vector3($to->x / $len * 0.3, 0.25, $to->z / $len * 0.3)); }
				$this->barterWith = null;
			}
			return;
		}
		parent::tickWandering($tickDiff);
	}
	/** vanilla Bedrock piglin bartering table */
	private static function barterLoot() : ?Item{
		$table = [["enchanted_book", 1, 1, 5], ["iron_boots", 1, 1, 8], ["potion", 1, 1, 8], ["splash_potion", 1, 1, 8], ["water_bottle", 1, 1, 10], ["iron_nugget", 10, 36, 10], ["ender_pearl", 2, 4, 10],
			["string", 3, 9, 20], ["nether_quartz", 5, 12, 20], ["obsidian", 1, 1, 40], ["crying_obsidian", 1, 3, 40], ["fire_charge", 1, 1, 40], ["leather", 2, 4, 40], ["soul_sand", 2, 8, 40],
			["nether_brick", 2, 8, 40], ["arrow", 6, 12, 40], ["gravel", 8, 16, 40], ["blackstone", 8, 16, 40]];
		$total = 0; foreach($table as $row){ $total += $row[3]; }
		$roll = mt_rand(1, $total);
		foreach($table as [$name, $min, $max, $weight]){
			if(($roll -= $weight) > 0){ continue; }
			$soulSpeed = \pocketmine\item\enchantment\ExtraEnchantments::get("soul_speed");
			$item = match($name){
				"enchanted_book" => VanillaItems::ENCHANTED_BOOK()->addEnchantment(new \pocketmine\item\enchantment\EnchantmentInstance($soulSpeed, mt_rand(1, 3))),
				"iron_boots" => VanillaItems::IRON_BOOTS()->addEnchantment(new \pocketmine\item\enchantment\EnchantmentInstance($soulSpeed, mt_rand(1, 3))),
				"potion" => VanillaItems::POTION()->setType(\pocketmine\item\PotionType::FIRE_RESISTANCE()),
				"splash_potion" => VanillaItems::SPLASH_POTION()->setType(\pocketmine\item\PotionType::FIRE_RESISTANCE()),
				"water_bottle" => VanillaItems::POTION()->setType(\pocketmine\item\PotionType::WATER()),
				default => \pocketmine\item\StringToItemParser::getInstance()->parse($name),
			};
			return $item?->setCount(mt_rand($min, $max));
		}
		return null;
	}
	protected const ENTITY_ID = EntityIds::PIGLIN;
	protected const DISPLAY_NAME = "Piglin";
	protected const SPAWN_EGG_GETTER = "PIGLIN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class PiglinBruteMob extends GenericHostileMob{
	protected function shownHandItem() : ?Item{ return VanillaItems::GOLDEN_AXE(); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setInt(EntityMetadataProperties::VARIANT, 1); }
	protected const ENTITY_ID = EntityIds::PIGLIN_BRUTE;
	protected const DISPLAY_NAME = "Piglin Brute";
	protected const SPAWN_EGG_GETTER = "PIGLIN_BRUTE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class PillagerMob extends GenericRangedHostileMob{
	use RaiderTrait;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initRaider($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveRaider(parent::saveNBT()); }
	public function getDrops() : array{ return $this->raiderDrops(parent::getDrops()); }
	protected function tickWandering(int $tickDiff) : void{ if($this->getCombatTarget() !== null || !$this->tickRaidMarch($tickDiff)){ parent::tickWandering($tickDiff); } }
	protected const ENTITY_ID = EntityIds::PILLAGER;
	protected const DISPLAY_NAME = "Pillager";
	protected const SPAWN_EGG_GETTER = "PILLAGER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	protected function heldWeapon() : Item{ return \pocketmine\item\ExtraVanillaItems::get("minecraft:crossbow") ?? VanillaItems::BOW(); }
}

class PolarBearMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::POLAR_BEAR;
	protected const DISPLAY_NAME = "Polar Bear";
	protected const SPAWN_EGG_GETTER = "POLAR_BEAR_SPAWN_EGG";
	protected const HEIGHT = 1.3;
	protected const WIDTH = 1.4;
	/** BetterPMMP: polar bears fight back, and attack players that come close to their cubs */
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; }
	protected function preyIds() : array{ return [EntityIds::COD, EntityIds::SALMON]; }
	protected function tickWandering(int $tickDiff) : void{
		if(!$this->isBaby() && $this->getCombatTarget() === null && mt_rand(1, 20) === 1 && \pocketmine\entity\ai\MobBehaviours::nearest($this, 8.0, fn(Entity $e) : bool => $e instanceof self && $e->isBaby()) !== null && ($player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 6.0)) !== null){ $this->angerAt($player); }
		$this->combatTickWandering($tickDiff);
	}
}

class PufferfishMob extends GenericSwimmingAnimalMob{
	private int $puff = 0;
	private int $puffTicks = 0;
	private int $stingCooldown = 0;
	private function setPuff(int $puff) : void{
		if($this->puff === $puff){ return; }
		$this->playNamedSound($puff > $this->puff ? "mob.fish.flop" : "mob.fish.step");
		$this->puff = $puff;
		$this->networkPropertiesDirty = true;
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setByte(EntityMetadataProperties::PUFFERFISH_SIZE, $this->puff);
		$properties->setInt(EntityMetadataProperties::VARIANT, $this->puff);
	}
	protected function tickWandering(int $tickDiff) : void{
		parent::tickWandering($tickDiff);
		$this->stingCooldown = max(0, $this->stingCooldown - $tickDiff);
		$scared = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 2.5);
		$this->puffTicks += $tickDiff;
		if($scared !== null){
			if($this->puff < 2 && $this->puffTicks >= ($this->puff === 0 ? 5 : 40)){ $this->puffTicks = 0; $this->setPuff($this->puff + 1); }
			if($this->puff > 0 && $this->stingCooldown === 0 && $this->getBoundingBox()->expandedCopy(0.3, 0.3, 0.3)->intersectsWith($scared->getBoundingBox())){
				$this->stingCooldown = 20;
				if(\pocketmine\entity\ai\MobBehaviours::hit($this, $scared, 1.0 + $this->puff)){ $scared->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::POISON(), 60 * $this->puff)); }
			}
		}elseif($this->puff > 0 && $this->puffTicks >= 60){ $this->puffTicks = 0; $this->setPuff($this->puff - 1); }
	}
	protected const ENTITY_ID = EntityIds::PUFFERFISH;
	protected const DISPLAY_NAME = "Pufferfish";
	protected const SPAWN_EGG_GETTER = "PUFFERFISH_SPAWN_EGG";
	protected const HEIGHT = 0.7;
	protected const WIDTH = 0.7;
}

class RabbitMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::RABBIT;
	protected const DISPLAY_NAME = "Rabbit";
	protected const SPAWN_EGG_GETTER = "RABBIT_SPAWN_EGG";
	protected const HEIGHT = 0.4;
	protected const WIDTH = 0.5;
	/** BetterPMMP: rabbits hop, run from players without carrots and nibble grown carrots */
	private bool $hopping = false;
	protected function tickWandering(int $tickDiff) : void{
		if(!$this->isPanicking() && ($player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 6.0, true)) !== null && !in_array($player->getInventory()->getItemInHand()->getTypeId(), [VanillaItems::CARROT()->getTypeId(), VanillaItems::GOLDEN_CARROT()->getTypeId(), VanillaBlocks::DANDELION()->asItem()->getTypeId()], true)){ $this->startPanic($player->getPosition(), 40); }
		parent::tickWandering($tickDiff);
		$motion = $this->getMotion();
		if($this->onGround && $motion->x * $motion->x + $motion->z * $motion->z > 0.0004){
			$this->setMotion(new \pocketmine\math\Vector3($motion->x * 1.6, 0.3, $motion->z * 1.6));
			$this->getNetworkProperties()->setByte(EntityMetadataProperties::JUMP_DURATION, 3); // stretches its hind legs
			$this->hopping = true;
		}elseif($this->hopping && $this->onGround){
			$this->hopping = false;
			$this->getNetworkProperties()->setByte(EntityMetadataProperties::JUMP_DURATION, 0);
		}
		if(mt_rand(1, 200) === 1){
			$block = $this->getWorld()->getBlock($this->getPosition());
			if($block instanceof \pocketmine\block\Carrot && $block->getAge() > 0){ $this->getWorld()->setBlock($block->getPosition(), $block->setAge($block->getAge() - 1)); }
		}
	}
}

class RavagerMob extends GenericHostileMob{
	use RaiderTrait;
	private int $biteTicks = 0;
	private int $stunTicks = 0;
	private int $roarTicks = 0;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initRaider($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveRaider(parent::saveNBT()); }
	public function getDrops() : array{ return $this->raiderDrops(parent::getDrops()); }
	private function standStill() : void{ $this->getNavigator()->stop(); $m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0)); }
	private function bitesInReach(Living $target) : bool{
		$reach = 1.95 * 1.5;
		return $target->getPosition()->distanceSquared($this->getPosition()) <= $reach * $reach + $target->getSize()->getWidth();
	}
	protected function tickMelee(Living $target, int $tickDiff) : void{
		if($this->biteTicks > 0){
			$before = $this->biteTicks;
			$this->biteTicks += $tickDiff;
			$this->standStill();
			$this->faceTarget($target);
			if($before < 8 && $this->biteTicks >= 8 && $this->bitesInReach($target)){
				$event = new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->meleeDamage(), [], 1.0);
				$blocking = $target instanceof Player && $target->isBlockingWithShield();
				$target->attack($event);
				if($blocking && $event->isCancelled() && mt_rand(0, 1) === 0){
					$this->biteTicks = 0;
					$this->stunTicks = 40;
					$this->setAnimationFlag(EntityMetadataFlags::DELAYED_ATTACKING, false);
					$this->setAnimationFlag(EntityMetadataFlags::STUNNED, true);
					$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::STUN);
					return;
				}
			}
			if($this->biteTicks > 15){ $this->biteTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::DELAYED_ATTACKING, false); }
			return;
		}
		if($this->bitesInReach($target) && $this->canSeeEntity($target)){
			$this->biteTicks = 1;
			$this->setAnimationFlag(EntityMetadataFlags::DELAYED_ATTACKING, true);
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ATTACK);
			return;
		}
		$this->getNavigator()->moveTo($target->getPosition(), $this->getWalkSpeed(true), 0.8);
		$this->getNavigator()->tick($tickDiff);
		$this->faceTarget($target);
	}
	private function roar() : void{
		$pos = $this->getPosition();
		foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(4, 4, 4), $this) as $entity){
			if(!$entity instanceof Living || !$entity->isAlive() || $entity instanceof RavagerMob || ($entity instanceof Player && ($entity->isCreative() || $entity->isSpectator()))){ continue; }
			if(!in_array($entity::getNetworkTypeId(), [EntityIds::PILLAGER, EntityIds::VINDICATOR, EntityIds::EVOCATION_ILLAGER, EntityIds::WITCH], true)){
				$entity->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $entity, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, 6, [], 0.0));
			}
			$d = $entity->getPosition()->subtractVector($pos); $flat = max(0.1, sqrt($d->x * $d->x + $d->z * $d->z));
			$entity->setMotion(new \pocketmine\math\Vector3($d->x / $flat * 1.2, 0.4, $d->z / $flat * 1.2));
		}
		$this->getWorld()->broadcastPacketToViewers($pos, \pocketmine\network\mcpe\protocol\LevelEventPacket::create(\pocketmine\network\mcpe\protocol\types\LevelEvent::PARTICLE_KNOCKBACK_ROAR, 0, $pos->add(0, 1, 0)));
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->stunTicks > 0){
			$this->standStill();
			if(($this->stunTicks -= $tickDiff) <= 0){
				$this->stunTicks = 0;
				$this->roarTicks = 1;
				$this->setAnimationFlag(EntityMetadataFlags::STUNNED, false);
				$this->setAnimationFlag(EntityMetadataFlags::ROARING, true);
				$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ROAR);
			}
			return;
		}
		if($this->roarTicks > 0){
			$this->standStill();
			$before = $this->roarTicks;
			$this->roarTicks += $tickDiff;
			if($before < 10 && $this->roarTicks >= 10){ $this->roar(); }
			if($this->roarTicks > 20){ $this->roarTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::ROARING, false); }
			return;
		}
		if($this->getCombatTarget() === null && $this->biteTicks > 0){ $this->biteTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::DELAYED_ATTACKING, false); }
		if($this->getCombatTarget() !== null || !$this->tickRaidMarch($tickDiff)){ parent::tickWandering($tickDiff); }
	}
	protected const ENTITY_ID = EntityIds::RAVAGER;
	protected const DISPLAY_NAME = "Ravager";
	protected const SPAWN_EGG_GETTER = "RAVAGER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SalmonMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::SALMON;
	protected const DISPLAY_NAME = "Salmon";
	protected const SPAWN_EGG_GETTER = "SALMON_SPAWN_EGG";
	protected const HEIGHT = 0.7;
	protected const WIDTH = 0.4;
	/** three sizes, like vanilla: 30 small, 50 normal, 15 large */
	private const SIZES = [0.5, 1.0, 1.5];
	private int $salmonSize = 1;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$roll = mt_rand(1, 95);
		$this->salmonSize = max(0, min(2, $nbt->getByte("BetterPMMPSalmonSize", $roll <= 30 ? 0 : ($roll <= 80 ? 1 : 2))));
		$this->setScale(self::SIZES[$this->salmonSize]);
	}
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("BetterPMMPSalmonSize", $this->salmonSize); }
}

class ShulkerMob extends GenericHostileMob{
	/** BetterPMMP: vanilla shulker - stays where it is, shoots homing bullets (4 damage + levitation) at visible players within 16 blocks, takes little damage while closed and teleports away when badly hurt */
	private int $shootCooldown = 40;
	private int $openTicks = 0;
	private bool $peeking = false;
	protected function getInitialGravity() : float{ return 0.0; }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->openTicks <= 0 && $source->getCause() !== \pocketmine\event\entity\EntityDamageEvent::CAUSE_VOID){
			if($source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent && $source->getChild() instanceof \pocketmine\entity\projectile\Arrow){ $source->cancel(); } // arrows bounce off a closed shell
			else{ $source->setModifier(-$source->getFinalDamage() * 0.8, \pocketmine\event\entity\EntityDamageEvent::MODIFIER_ARMOR); }
		}
		parent::attack($source);
		if($this->isAlive() && !$source->isCancelled() && $this->getHealth() < $this->getMaxHealth() / 2 && mt_rand(0, 3) === 0){
			$world = $this->getWorld(); $pos = $this->getPosition();
			for($i = 0; $i < 12; ++$i){
				$x = $pos->getFloorX() + mt_rand(-8, 8); $y = $pos->getFloorY() + mt_rand(-4, 4); $z = $pos->getFloorZ() + mt_rand(-8, 8);
				if($world->isInWorld($x, $y, $z) && $world->isChunkLoaded($x >> 4, $z >> 4) && $world->getBlockAt($x, $y, $z)->getTypeId() === \pocketmine\block\BlockTypeIds::AIR && $world->getBlockAt($x, $y - 1, $z)->isSolid()){
					$this->teleport(new \pocketmine\math\Vector3($x + 0.5, $y, $z + 0.5));
					$world->addSound($pos, new \pocketmine\world\sound\EndermanTeleportSound());
					break;
				}
			}
		}
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setInt(EntityMetadataProperties::SHULKER_PEEK_ID, $this->openTicks > 0 ? ($this->peeking ? 30 : 100) : 0); }
	protected function tickWandering(int $tickDiff) : void{
		$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
		$this->shootCooldown = max(0, $this->shootCooldown - $tickDiff);
		$wasOpen = $this->openTicks > 0;
		$this->openTicks = max(0, $this->openTicks - $tickDiff);
		$target = null;
		foreach($this->getWorld()->getPlayers() as $player){
			if($player->isAlive() && !$player->isCreative() && !$player->isSpectator() && $player->getPosition()->distanceSquared($this->getPosition()) < 16 * 16 && $this->canSeeEntity($player)){ $target = $player; break; }
		}
		if($target !== null){
			$this->openTicks = 30;
			if($this->shootCooldown === 0){
				$this->shootCooldown = mt_rand(20, 110);
				$bullet = new \pocketmine\entity\projectile\ShulkerBullet(Location::fromObject($this->getPosition()->add(0, 0.5, 0), $this->getWorld()), $this);
				$bullet->setTarget($target);
				$bullet->setMotion(new \pocketmine\math\Vector3(0, 0.15, 0));
				$bullet->spawnToAll();
				$this->getWorld()->broadcastPacketToViewers($this->getPosition(), \pocketmine\network\mcpe\protocol\LevelSoundEventPacket::create(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SHOOT, $this->getPosition(), -1, EntityIds::SHULKER, false, false, $this->getId(), null));
			}
		}
		elseif($this->openTicks === 0 && mt_rand(1, 400) === 1){ $this->peeking = true; $this->openTicks = 20 * mt_rand(1, 3); } // looks out for a moment
		if($target !== null && $this->peeking){ $this->peeking = false; $this->networkPropertiesDirty = true; }
		if($wasOpen !== ($this->openTicks > 0)){ $this->networkPropertiesDirty = true; }
	}
	protected const ENTITY_ID = EntityIds::SHULKER;
	protected const DISPLAY_NAME = "Shulker";
	protected const SPAWN_EGG_GETTER = "SHULKER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SilverfishMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::SILVERFISH;
	protected const DISPLAY_NAME = "Silverfish";
	protected const SPAWN_EGG_GETTER = "SILVERFISH_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/** BetterPMMP: hurt silverfish wake the silverfish hidden in infested blocks nearby; idle ones hide in stone */
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		parent::attack($source);
		if(!$source->isCancelled() && $this->isAlive() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent){ $this->wakeOthers(); }
	}
	private function wakeOthers() : void{
		$pos = $this->getPosition()->floor(); $world = $this->getWorld(); $woken = 0;
		for($dx = -5; $dx <= 5 && $woken < 6; ++$dx){ for($dy = -3; $dy <= 3 && $woken < 6; ++$dy){ for($dz = -5; $dz <= 5 && $woken < 6; ++$dz){
			$x = $pos->getFloorX() + $dx; $y = $pos->getFloorY() + $dy; $z = $pos->getFloorZ() + $dz;
			if($y < $world->getMinY() || $y >= $world->getMaxY()){ continue; }
			$block = $world->getBlockAt($x, $y, $z);
			if($block instanceof \pocketmine\block\InfestedStone && mt_rand(0, 1) === 0){
				$world->setBlockAt($x, $y, $z, $block->getImitatedBlock());
				$fish = new self(Location::fromObject(new \pocketmine\math\Vector3($x + 0.5, $y, $z + 0.5), $world)); $fish->spawnToAll(); ++$woken;
			}
		} } }
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->getCombatTarget() === null && mt_rand(1, 400) === 1 && $this->hideInBlock()){ return; }
		parent::tickWandering($tickDiff);
	}
	private function hideInBlock() : bool{
		$world = $this->getWorld(); $pos = $this->getPosition()->floor();
		foreach([[0, -1, 0], [1, 0, 0], [-1, 0, 0], [0, 0, 1], [0, 0, -1]] as [$dx, $dy, $dz]){
			$x = $pos->getFloorX() + $dx; $y = $pos->getFloorY() + $dy; $z = $pos->getFloorZ() + $dz;
			if($y < $world->getMinY() || $y >= $world->getMaxY()){ continue; }
			$infested = match($world->getBlockAt($x, $y, $z)->getTypeId()){
				\pocketmine\block\BlockTypeIds::STONE => VanillaBlocks::INFESTED_STONE(),
				\pocketmine\block\BlockTypeIds::COBBLESTONE => VanillaBlocks::INFESTED_COBBLESTONE(),
				\pocketmine\block\BlockTypeIds::STONE_BRICKS => VanillaBlocks::INFESTED_STONE_BRICK(),
				\pocketmine\block\BlockTypeIds::DEEPSLATE => VanillaBlocks::INFESTED_DEEPSLATE(),
				default => null,
			};
			if($infested !== null){ $world->setBlockAt($x, $y, $z, $infested); $this->flagForDespawn(); return true; }
		}
		return false;
	}
}

class SkeletonMob extends GenericRangedHostileMob{
	protected const ENTITY_ID = EntityIds::SKELETON;
	protected const DISPLAY_NAME = "Skeleton";
	protected const SPAWN_EGG_GETTER = "SKELETON_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SkeletonHorseMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\MountableAnimalTrait {
		initEntity as private initMountable;
		saveNBT as private saveMountable;
	}
	protected function mountKind() : string{ return "skeleton_horse"; }
	protected const ENTITY_ID = EntityIds::SKELETON_HORSE;

	/** BetterPMMP: skeleton trap - left by lightning, turns into four skeleton horsemen when a player comes near */
	private bool $trap = false;
	private int $trapTicks = 0;

	public function makeTrap() : void{
		$this->trap = true;
	}

	public function isTrap() : bool{
		return $this->trap;
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$this->initMountable($nbt);
		$this->trap = $nbt->getByte("SkeletonTrap", 0) === 1;
		$this->trapTicks = $nbt->getInt("SkeletonTrapTime", 0);
	}

	public function saveNBT() : CompoundTag{
		$nbt = $this->saveMountable();
		if($this->trap){
			$nbt->setByte("SkeletonTrap", 1)->setInt("SkeletonTrapTime", $this->trapTicks);
		}
		return $nbt;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if(!$this->trap || !$this->isAlive()){
			return $hasUpdate;
		}
		if(($this->trapTicks += $tickDiff) >= 18000){
			$this->flagForDespawn(); //vanilla: an untriggered trap is gone after 15 minutes
			return $hasUpdate;
		}
		foreach($this->getWorld()->getPlayers() as $player){
			if($player->isSurvival() && $player->getPosition()->distanceSquared($this->getPosition()) <= 100){
				$this->springTrap();
				break;
			}
		}
		return $hasUpdate;
	}

	private function springTrap() : void{
		$this->trap = false;
		$world = $this->getWorld();
		\pocketmine\world\weather\Weather::strike($world, $this->getPosition())->setVisualOnly();
		$horses = [$this];
		for($i = 0; $i < 3; ++$i){
			$horse = new self(\pocketmine\entity\Location::fromObject($this->getPosition()->add(mt_rand(-10, 10) / 10, 0, mt_rand(-10, 10) / 10), $world, mt_rand(0, 359), 0));
			$horse->spawnToAll();
			$horses[] = $horse;
		}
		foreach($horses as $horse){
			$rider = new SkeletonMob(\pocketmine\entity\Location::fromObject($horse->getPosition(), $world, $horse->getLocation()->getYaw(), 0));
			$rider->getArmorInventory()->setHelmet(VanillaItems::IRON_HELMET());
			$rider->spawnToAll();
			\pocketmine\entity\riding\RidingManager::mount($rider, $horse);
		}
	}
	protected const DISPLAY_NAME = "Skeleton Horse";
	protected const SPAWN_EGG_GETTER = "SKELETON_HORSE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SlimeMob extends GenericHostileMob{
	protected const CUBE_BASE_DAMAGE = 0;
	protected const CUBE_SMALL_DROPS = true;
	/** BetterPMMP: vanilla sizes - big (4), medium (2), small (1): health and damage by size, a dying cube splits into 2-4 of the next smaller size */
	private int $cubeSize = 0;
	private int $jumpDelay = 20;
	private float $hopYaw = 0.0;
	private bool $hopping = false;
	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.52, 0.52); }
	/** @return list<int> sizes of naturally spawned cubes */
	protected function spawnSizes() : array{ return [1, 2, 2, 4, 4]; }
	protected function splits() : bool{ return true; }
	/** @return array{int, int} */
	protected function splitCount() : array{ return [2, 4]; }
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$sizes = $this->spawnSizes();
		$this->hopYaw = (float) mt_rand(0, 359);
		$this->setCubeSize($nbt->getByte("Size", $sizes[mt_rand(0, count($sizes) - 1)]), $nbt->getTag("Size") === null);
	}
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("Size", $this->cubeSize); }
	public function getCubeSize() : int{ return $this->cubeSize; }
	public function setCubeSize(int $size, bool $heal = true) : void{
		$this->cubeSize = in_array($size, [1, 2, 4], true) ? $size : 1;
		$this->setScale((float) $this->cubeSize);
		$this->setMaxHealth($this->cubeSize * $this->cubeSize);
		if($heal || $this->getHealth() > $this->getMaxHealth()){ $this->setHealth($this->getMaxHealth()); }
		$this->networkPropertiesDirty = true;
	}
	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }
	/** cubes jump again after 0.5-1.5 s; magma cubes wait four times as long but jump higher */
	protected function jumpDelay() : int{ return mt_rand(10, 30); }
	protected function jumpHeight() : float{ return 0.42; }
	protected function tickWandering(int $tickDiff) : void{
		$target = $this->findTarget($tickDiff);
		if($target !== null){
			$d = $target->getPosition()->subtractVector($this->getPosition());
			$this->hopYaw = rad2deg(atan2(-$d->x, $d->z));
			$this->touch($target);
		}elseif(($goal = $this->hopGoal()) !== null){
			$this->hopYaw = rad2deg(atan2($this->getPosition()->x - $goal->x, $goal->z - $this->getPosition()->z));
		}elseif($this->isOnGround() && mt_rand(1, 60) === 1){
			$this->hopYaw = (float) mt_rand(0, 359);
		}
		$this->setRotation(self::turn($this->getLocation()->yaw, $this->hopYaw, 10.0), 0.0);
		$m = $this->getMotion();
		if(!$this->isOnGround() || $this->isUnderwater()){
			if($this->hopping || $this->isUnderwater()){
				$speed = $this->hopSpeed(); $yaw = deg2rad($this->getLocation()->yaw);
				$this->setMotion(new \pocketmine\math\Vector3(-sin($yaw) * $speed, $this->isUnderwater() ? 0.1 : $m->y, cos($yaw) * $speed));
			}
			return;
		}
		if($this->hopping){
			$this->hopping = false;
			$this->jumpDelay = $target !== null ? intdiv($this->jumpDelay(), 3) : $this->jumpDelay();
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::LAND);
		}
		if(($this->jumpDelay -= $tickDiff) > 0){ $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0)); return; }
		$this->hopping = true;
		$speed = $this->hopSpeed(); $yaw = deg2rad($this->getLocation()->yaw);
		$this->setMotion(new \pocketmine\math\Vector3(-sin($yaw) * $speed, $this->jumpHeight(), cos($yaw) * $speed));
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::JUMP);
	}
	/** A place without an enemy to hop to. */
	protected function hopGoal() : ?\pocketmine\math\Vector3{ return null; }
	private function hopSpeed() : float{ return 0.13 + 0.03 * $this->cubeSize; }
	private function touch(Living $target) : void{
		$damage = $this->meleeDamage();
		if($damage <= 0 || $this->meleeCooldown > 0 || !$this->getBoundingBox()->expandedCopy(0.2, 0.2, 0.2)->intersectsWith($target->getBoundingBox())){ return; }
		$this->meleeCooldown = 10;
		if(\pocketmine\entity\ai\MobBehaviours::hit($this, $target, \pocketmine\entity\ai\MobStats::scaleDamage($damage, $this->getWorld()->getDifficulty()))){
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ATTACK);
		}
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setInt(EntityMetadataProperties::VARIANT, $this->cubeSize); }
	protected function meleeDamage() : float{ return static::CUBE_BASE_DAMAGE + $this->cubeSize - (static::CUBE_BASE_DAMAGE === 0 && $this->cubeSize === 1 ? 1 : 0); }
	public function getXpDropAmount() : int{ return $this->cubeSize; }
	public function getDrops() : array{ return ($this->cubeSize === 1) === static::CUBE_SMALL_DROPS ? parent::getDrops() : []; }
	protected function onDeath() : void{
		parent::onDeath();
		if($this->cubeSize > 1 && $this->splits()){
			[$least, $most] = $this->splitCount();
			for($i = mt_rand($least, $most); $i > 0; --$i){
				$child = new static(Location::fromObject($this->getPosition()->add(mt_rand(-5, 5) / 10 * $this->cubeSize / 2, 0.2, mt_rand(-5, 5) / 10 * $this->cubeSize / 2), $this->getWorld(), mt_rand(0, 359), 0));
				$child->setCubeSize(intdiv($this->cubeSize, 2));
				if($this->getNameTag() !== ""){ $child->setNameTag($this->getNameTag()); }
				$child->spawnToAll();
			}
		}
	}
	protected const ENTITY_ID = EntityIds::SLIME;
	protected const DISPLAY_NAME = "Slime";
	protected const SPAWN_EGG_GETTER = "SLIME_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class MagmaCubeMob extends SlimeMob{
	protected const CUBE_BASE_DAMAGE = 2;
	protected const CUBE_SMALL_DROPS = false;
	public function isFireProof() : bool{ return true; }
	protected function jumpDelay() : int{ return mt_rand(40, 120); }
	protected function jumpHeight() : float{ return 0.42 + $this->getCubeSize() * 0.1; }
	protected const ENTITY_ID = EntityIds::MAGMA_CUBE;
	protected const DISPLAY_NAME = "Magma Cube";
	protected const SPAWN_EGG_GETTER = "MAGMA_CUBE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SnifferMob extends GenericAnimalMob{
	private const IDLE = 0, SCENTING = 1, SEARCHING = 2, DIGGING = 3, RISING = 4, HAPPY = 5;
	private const FLAGS = [
		self::SCENTING => [EntityMetadataFlags::SCENTING, EntityMetadataFlags::TIMER_FLAG_1],
		self::SEARCHING => [EntityMetadataFlags::SEARCHING],
		self::DIGGING => [EntityMetadataFlags::DIGGING],
		self::RISING => [EntityMetadataFlags::RISING, EntityMetadataFlags::TIMER_FLAG_2],
		self::HAPPY => [EntityMetadataFlags::HAPPY, EntityMetadataFlags::TIMER_FLAG_3],
	];
	private int $sniffCooldown = 2400;
	private int $state = self::IDLE;
	private int $stateTicks = 0;
	private ?\pocketmine\math\Vector3 $digSpot = null;
	private function setState(int $state, ?string $sound = null) : void{
		foreach(self::FLAGS[$this->state] ?? [] as $flag){ $this->setAnimationFlag($flag, false); }
		$this->state = $state;
		$this->stateTicks = 0;
		foreach(self::FLAGS[$state] ?? [] as $flag){ $this->setAnimationFlag($flag, true); }
		if($sound !== null){ $this->playNamedSound($sound); }
	}
	private function isDiggable(\pocketmine\math\Vector3 $pos) : bool{
		$world = $this->getWorld(); $y = $pos->getFloorY() - 1;
		if(!$world->isInWorld($pos->getFloorX(), $y, $pos->getFloorZ())){ return false; }
		$name = strtolower($world->getBlockAt($pos->getFloorX(), $y, $pos->getFloorZ())->getName());
		return str_contains($name, "grass") || str_contains($name, "dirt") || str_contains($name, "moss") || str_contains($name, "mud") || str_contains($name, "podzol");
	}
	private function nose() : \pocketmine\math\Vector3{ $yaw = deg2rad($this->getLocation()->yaw); return $this->getPosition()->add(-sin($yaw) * 2.25, 0, cos($yaw) * 2.25); }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{ parent::attack($source); if($this->isAlive() && $this->state !== self::IDLE && !$source->isCancelled()){ $this->setState(self::IDLE); } }
	protected function tickWandering(int $tickDiff) : void{
		if($this->state === self::IDLE){
			if(!$this->isBaby() && ($this->sniffCooldown -= $tickDiff) <= 0 && $this->isOnGround() && !$this->isPanicking()){
				$this->sniffCooldown = mt_rand(8400, 10800);
				$this->setState(self::SCENTING, "mob.sniffer.long_sniff");
				return;
			}
			parent::tickWandering($tickDiff);
			return;
		}
		$this->stateTicks += $tickDiff;
		if($this->state !== self::SEARCHING){ $this->getNavigator()->stop(); $m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0)); }
		switch($this->state){
			case self::SCENTING:
				if($this->stateTicks < 40){ break; }
				$this->digSpot = null;
				for($i = 0; $i < 10 && $this->digSpot === null; ++$i){ $spot = $this->findRandomStandPos(10, 3); if($spot !== null && $this->isDiggable($spot)){ $this->digSpot = $spot; } }
				if($this->digSpot === null){ $this->setState(self::IDLE); }else{ $this->setState(self::SEARCHING, "mob.sniffer.searching"); }
				break;
			case self::SEARCHING:
				if($this->digSpot === null || $this->stateTicks > 600){ $this->setState(self::IDLE); break; }
				$navigator = $this->getNavigator();
				$navigator->moveTo($this->digSpot, $this->getWalkSpeed(true), 1.0);
				$navigator->tick($tickDiff);
				if($this->digSpot->distanceSquared($this->getPosition()) < 2.5){ $this->isDiggable($this->getPosition()) ? $this->setState(self::DIGGING, "mob.sniffer.digging") : $this->setState(self::IDLE); }
				break;
			case self::DIGGING:
				if($this->stateTicks >= 34 && $this->stateTicks % 5 < $tickDiff){
					$nose = $this->nose(); $world = $this->getWorld();
					$block = $world->getBlockAt($nose->getFloorX(), $nose->getFloorY() - 1, $nose->getFloorZ());
					if($block->isSolid()){ $world->addParticle($nose, new \pocketmine\world\particle\TerrainParticle($block)); }
				}
				if($this->stateTicks < 120){ break; }
				$this->getWorld()->dropItem($this->nose()->add(0, 0.3, 0), mt_rand(0, 1) === 0 ? VanillaItems::TORCHFLOWER_SEEDS() : VanillaItems::PITCHER_POD());
				$this->playNamedSound("mob.sniffer.drop_seed");
				$this->setState(self::RISING, "mob.sniffer.stand_up");
				break;
			case self::RISING:
				if($this->stateTicks >= 40){ $this->setState(self::HAPPY, "mob.sniffer.happy"); }
				break;
			case self::HAPPY:
				if($this->stateTicks >= 60){ $this->setState(self::IDLE); }
				break;
		}
	}
	protected const ENTITY_ID = EntityIds::SNIFFER;
	protected const DISPLAY_NAME = "Sniffer";
	protected const SPAWN_EGG_GETTER = "SNIFFER_SPAWN_EGG";
	protected const HEIGHT = 1.9;
	protected const WIDTH = 1.75;
}

class SnowGolemMob extends GenericAnimalMob{
	/** BetterPMMP: vanilla snow golem - throws snowballs at monsters within 10 blocks and leaves a snow trail outside hot biomes */
	private int $throwCooldown = 20;
	private bool $pumpkin = true;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->pumpkin = $nbt->getByte("Pumpkin", 1) === 1; }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setByte("Pumpkin", $this->pumpkin ? 1 : 0); }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::SHEARED, !$this->pumpkin); }
	/** shears take off the pumpkin */
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if(!$this->pumpkin || !$held instanceof \pocketmine\item\Shears){ return parent::onInteract($player, $clickPos); }
		$this->pumpkin = false;
		$this->networkPropertiesDirty = true;
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SHEAR);
		$this->getWorld()->dropItem($this->getPosition()->add(0, 1.6, 0), VanillaBlocks::CARVED_PUMPKIN()->asItem());
		if($player->hasFiniteResources()){ $held->applyDamage(1); $player->getInventory()->setItemInHand($held); }
		return true;
	}
	public function canBeLeashed() : bool{ return true; }
	public function getDrops() : array{ return [VanillaItems::SNOWBALL()->setCount(mt_rand(0, 15))]; }
	protected function tickWandering(int $tickDiff) : void{
		$this->throwCooldown = max(0, $this->throwCooldown - $tickDiff);
		$pos = $this->getPosition();
		$world = $this->getWorld();
		if($this->ticksLived % 10 === 0 && \pocketmine\world\GameRules::bool($world, "mobgriefing")){
			[$temperature] = \pocketmine\world\weather\Weather::biomeClimate($world->getBiomeId($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
			if($temperature < 0.8 && $world->getBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())->getTypeId() === \pocketmine\block\BlockTypeIds::AIR && $world->getBlockAt($pos->getFloorX(), $pos->getFloorY() - 1, $pos->getFloorZ())->isFullCube()){
				$world->setBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), VanillaBlocks::SNOW_LAYER());
			}
		}
		if($this->throwCooldown === 0){
			foreach($world->getNearbyEntities($this->getBoundingBox()->expandedCopy(10, 4, 10), $this) as $e){
				if(($e instanceof GenericHostileMob || $e instanceof GenericHostileFlyingMob || $e instanceof Zombie) && $e->isAlive()){
					$eye = $pos->add(0, 1.6, 0);
					$aim = $e->getPosition()->add(0, $e->getSize()->getHeight() * 0.6, 0)->subtractVector($eye);
					$flat = sqrt($aim->x * $aim->x + $aim->z * $aim->z);
					$ball = new \pocketmine\entity\projectile\Snowball(Location::fromObject($eye, $world), $this);
					$ball->setMotion((new \pocketmine\math\Vector3($aim->x, $aim->y + $flat * 0.1, $aim->z))->normalize()->multiply(1.3));
					$ball->spawnToAll();
					$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SHOOT);
					$this->setRotation(rad2deg(atan2(-$aim->x, $aim->z)), 0.0);
					$this->throwCooldown = 20;
					break;
				}
			}
		}
		parent::tickWandering($tickDiff);
	}
	protected const ENTITY_ID = EntityIds::SNOW_GOLEM;
	protected const DISPLAY_NAME = "Snow Golem";
	protected const SPAWN_EGG_GETTER = "SNOW_GOLEM_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class SpiderMob extends GenericSpiderMob{
	protected const ENTITY_ID = EntityIds::SPIDER;
	protected const DISPLAY_NAME = "Spider";
	protected const SPAWN_EGG_GETTER = "SPIDER_SPAWN_EGG";
	protected const HEIGHT = 0.9;
	protected const WIDTH = 0.9;
}

class StrayMob extends GenericRangedHostileMob{
	protected function decorateArrow(\pocketmine\entity\projectile\Arrow $arrow) : void{ $arrow->setHitEffect(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::SLOWNESS(), 600)); }
	protected const ENTITY_ID = EntityIds::STRAY;
	protected const DISPLAY_NAME = "Stray";
	protected const SPAWN_EGG_GETTER = "STRAY_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class StriderMob extends GenericAnimalMob implements \pocketmine\entity\riding\Rideable{
	use \pocketmine\entity\riding\MountableAnimalTrait;
	protected function mountKind() : string{ return "strider"; }
	protected const ENTITY_ID = EntityIds::STRIDER;
	protected const DISPLAY_NAME = "Strider";
	protected const SPAWN_EGG_GETTER = "STRIDER_SPAWN_EGG";
	protected const HEIGHT = 1.7;
	protected const WIDTH = 1.7;
	/** out of the lava striders freeze: they tremble, turn purple and walk slowly */
	private bool $cold = false;
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && $this->ticksLived % 10 === 0){
			$pos = $this->getPosition(); $world = $this->getWorld();
			$warm = false;
			foreach([0, -1] as $dy){
				$y = $pos->getFloorY() + $dy;
				$warm = $warm || ($world->isInWorld($pos->getFloorX(), $y, $pos->getFloorZ()) && $world->getBlockAt($pos->getFloorX(), $y, $pos->getFloorZ()) instanceof \pocketmine\block\Lava);
			}
			if($warm === $this->cold){ $this->cold = !$warm; $this->setAnimationFlag(EntityMetadataFlags::VIBRATING, $this->cold); }
		}
		return $update;
	}
	public function getWalkSpeed(bool $chasing = false) : float{ return parent::getWalkSpeed($chasing) * ($this->cold ? 0.66 : 1.0); }
}

class SulfurCubeMob extends SlimeMob{
	/** BetterPMMP: big and small, swallows blocks and then behaves like a ball, see the trait */
	use SulfurCubeTrait;
	protected const ENTITY_ID = EntityIds::SULFUR_CUBE;
	protected const DISPLAY_NAME = "Sulfur Cube";
	protected const SPAWN_EGG_GETTER = "SULFUR_CUBE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class TadpoleMob extends GenericSwimmingAnimalMob{
	/** BetterPMMP: tadpoles grow into frogs after 20 minutes (slimeballs: -10 %) and can be caught in a bucket */
	private int $growTicks = 24000;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->growTicks = $nbt->getInt("BetterPMMPGrowTicks", 24000); }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setInt("BetterPMMPGrowTicks", $this->growTicks); }
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($held->getTypeId() === VanillaItems::SLIMEBALL()->getTypeId()){
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->growTicks -= 2400;
			$this->getWorld()->addParticle($this->getPosition(), new \pocketmine\world\particle\HappyVillagerParticle());
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->isAlive() && ($this->growTicks -= $tickDiff) <= 0){
			$frog = new FrogMob(Location::fromObject($this->getPosition(), $this->getWorld(), $this->getLocation()->getYaw(), 0));
			$frog->spawnToAll();
			$this->flagForDespawn();
		}
		return $update;
	}
	protected const ENTITY_ID = EntityIds::TADPOLE;
	protected const DISPLAY_NAME = "Tadpole";
	protected const SPAWN_EGG_GETTER = "TADPOLE_SPAWN_EGG";
	protected const HEIGHT = 0.4;
	protected const WIDTH = 0.5;
}

class TraderLlamaMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::TRADER_LLAMA;
	protected const DISPLAY_NAME = "Trader Llama";
	protected const SPAWN_EGG_GETTER = "TRADER_LLAMA_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/** BetterPMMP: taming, chest (3 slots per strength), carpet, inventory */
	use \pocketmine\entity\riding\LlamaCarrierTrait;
	/** BetterPMMP: llamas spit at whoever hurt them (1 damage, every 2 s, up to 12 blocks) */
	use \pocketmine\entity\ai\AnimalCombatAI { tickWandering as private combatTickWandering; }
	private int $spitCooldown = 0;
	protected function tickCombat(\pocketmine\entity\Living $target, int $tickDiff) : void{
		$this->spitCooldown -= $tickDiff;
		$distance = $this->getPosition()->distance($target->getPosition());
		$navigator = $this->getNavigator();
		if($distance > 6){ $navigator->moveTo($target->getPosition(), $this->getWalkSpeed(true), 4.0); $navigator->tick($tickDiff); }else{ $navigator->stop(); }
		$dx = $target->getPosition()->x - $this->getPosition()->x; $dz = $target->getPosition()->z - $this->getPosition()->z;
		if($dx * $dx + $dz * $dz > 0.0001){ $this->setRotation(rad2deg(atan2(-$dx, $dz)), 0.0); }
		if($this->spitCooldown <= 0 && $distance <= 12 && $this->canSeeEntity($target)){
			$this->spitCooldown = 40;
			$eye = $this->getEyePos(); $this->getWorld()->broadcastPacketToViewers($eye, \pocketmine\network\mcpe\protocol\PlaySoundPacket::create("mob.llama.spit", $eye->x, $eye->y, $eye->z, 1.0, 1.0, 0, false, null, null));
			$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.6 + $distance * 0.12, 0)->subtractVector($eye);
			$spit = new \pocketmine\entity\projectile\LlamaSpit(Location::fromObject($eye, $this->getWorld()), $this);
			$spit->setMotion($aim->normalize()->multiply(1.5));
			$spit->spawnToAll();
		}
	}
	/** BetterPMMP: llama caravans - llamas follow a leashed llama (or the llama in front of them), up to 10 in a row */
	private ?int $caravanHead = null;
	private int $caravanScan = 0;
	private function caravanLength(\pocketmine\entity\Living $llama) : int{
		$n = 0;
		while(($llama instanceof LlamaMob || $llama instanceof TraderLlamaMob) && $n < 12){ $id = $llama->caravanHeadId(); if($id === null){ break; } $llama = $this->getWorld()->getEntity($id); ++$n; }
		return $n;
	}
	public function caravanHeadId() : ?int{ return $this->caravanHead; }
	private function hasFollower(\pocketmine\entity\Entity $llama) : bool{
		foreach($this->getWorld()->getNearbyEntities($llama->getBoundingBox()->expandedCopy(10, 4, 10)) as $e){ if(($e instanceof LlamaMob || $e instanceof TraderLlamaMob) && $e !== $this && $e->caravanHeadId() === $llama->getId()){ return true; } }
		return false;
	}
	protected function tickCaravan(int $tickDiff) : bool{
		if($this->getLeashHolder() !== null || $this->isBaby()){ $this->caravanHead = null; return false; }
		$head = $this->caravanHead === null ? null : $this->getWorld()->getEntity($this->caravanHead);
		if(!($head instanceof LlamaMob || $head instanceof TraderLlamaMob) || !$head->isAlive() || $head->getPosition()->distanceSquared($this->getPosition()) > 16 * 16 || ($head->getLeashHolder() === null && $head->caravanHeadId() === null)){
			$this->caravanHead = null;
			if(($this->caravanScan -= $tickDiff) > 0){ return false; }
			$this->caravanScan = 40;
			$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 8.0, fn(Entity $e) : bool => ($e instanceof LlamaMob || $e instanceof TraderLlamaMob) && $e->isAlive() && ($e->getLeashHolder() !== null || $e->caravanHeadId() !== null) && $e->caravanHeadId() !== $this->getId() && !$this->hasFollower($e) && $this->caravanLength($e) < 9);
			if($found === null){ return false; }
			$this->caravanHead = $found->getId();
			$head = $found;
		}
		if($head->getPosition()->distanceSquared($this->getPosition()) > 9){
			$navigator = $this->getNavigator();
			$navigator->moveTo($head->getPosition(), $this->getWalkSpeed(true), 2.0);
			$navigator->tick($tickDiff);
		}
		return true;
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->getCombatTarget() === null && !$this->isPanicking() && $this->tickCaravan($tickDiff)){ return; }
		$this->combatTickWandering($tickDiff);
	}
}

class TropicalFishMob extends GenericSwimmingAnimalMob{
	protected const ENTITY_ID = EntityIds::TROPICALFISH;
	protected const DISPLAY_NAME = "Tropical Fish";
	protected const SPAWN_EGG_GETTER = "TROPICAL_FISH_SPAWN_EGG";
	protected const HEIGHT = 0.5;
	protected const WIDTH = 0.4;
}

class TurtleMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::TURTLE;
	protected const DISPLAY_NAME = "Turtle";
	protected const SPAWN_EGG_GETTER = "TURTLE_SPAWN_EGG";
	protected const HEIGHT = 1.2;
	protected const WIDTH = 0.4;
	/** BetterPMMP: a bred turtle carries eggs and lays 1-4 of them on sand */
	private bool $hasEgg = false;
	private int $eggTicks = 0;
	private int $layTicks = 0;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->hasEgg = $nbt->getByte("HasEgg", 0) === 1; }
	public function saveNBT() : CompoundTag{ $nbt = parent::saveNBT(); $nbt->setByte("HasEgg", $this->hasEgg ? 1 : 0); return $nbt; }
	protected function layEggs(\pocketmine\entity\BreedableAnimal $partner) : bool{ $this->hasEgg = true; $this->eggTicks = 0; $this->networkPropertiesDirty = true; return true; }
	protected function tickWandering(int $tickDiff) : void{
		if($this->layTicks > 0){
			// digs with its flippers for 10 s, then the eggs lie there
			$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
			$this->layTicks -= $tickDiff;
			if($this->layTicks % 20 < $tickDiff){ $this->getWorld()->addParticle($this->getPosition(), new \pocketmine\world\particle\TerrainParticle(VanillaBlocks::SAND())); }
			if($this->layTicks <= 0){ $this->layTicks = 0; $this->setAnimationFlag(EntityMetadataFlags::LAYING_EGG, false); $this->placeEggs(); }
			return;
		}
		parent::tickWandering($tickDiff);
		if(!$this->hasEgg){ return; }
		$this->eggTicks += $tickDiff;
		$pos = $this->getPosition()->floor(); $world = $this->getWorld();
		if($this->eggTicks < 200 || !$this->onGround || $pos->getFloorY() - 1 < $world->getMinY()){ return; }
		$below = $world->getBlockAt($pos->getFloorX(), $pos->getFloorY() - 1, $pos->getFloorZ())->getTypeId();
		$here = $world->getBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		if(($below === \pocketmine\block\BlockTypeIds::SAND || $below === \pocketmine\block\BlockTypeIds::RED_SAND) && $here->getTypeId() === \pocketmine\block\BlockTypeIds::AIR){
			$this->layTicks = 200;
			$this->getNavigator()->stop();
			$this->setAnimationFlag(EntityMetadataFlags::LAYING_EGG, true);
		}
	}
	private function placeEggs() : void{
		$pos = $this->getPosition()->floor(); $world = $this->getWorld();
		$egg = \pocketmine\block\ExtraVanillaBlocks::get("minecraft:turtle_egg");
		if($egg !== null && $world->getBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())->getTypeId() === \pocketmine\block\BlockTypeIds::AIR){
			$world->setBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $egg->withProperties(["turtle_egg_count" => ["one_egg", "two_egg", "three_egg", "four_egg"][mt_rand(0, 3)]]));
			$world->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::LAY_EGG));
			$this->hasEgg = false;
			$this->networkPropertiesDirty = true;
		}
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::PREGNANT, $this->hasEgg); }
	public function canBreathe() : bool{ return true; }
	/** baby turtles are drawn tiny but keep a box you can hit */
	protected function getInitialSizeInfo() : EntitySizeInfo{ return $this->isBaby() ? new EntitySizeInfo(1.333333, 4.0) : parent::getInitialSizeInfo(); }
}

class VexMob extends GenericHostileFlyingMob{
	protected const ENTITY_ID = EntityIds::VEX;
	protected const DISPLAY_NAME = "Vex";
	protected const SPAWN_EGG_GETTER = "VEX_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	private int $lifeTicks = 0;
	private ?EvokerMob $summoner = null;
	private ?\pocketmine\math\Vector3 $home = null;
	private ?\pocketmine\math\Vector3 $goal = null;
	private int $chargeTicks = 0;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->keepMovement = true; $this->lifeTicks = $nbt->getInt("LifeTicks", 20 * (30 + mt_rand(0, 89))); }
	public function saveNBT() : CompoundTag{ $nbt = parent::saveNBT(); $nbt->setInt("LifeTicks", $this->lifeTicks); return $nbt; }
	public function setSummoner(EvokerMob $evoker) : void{ $this->summoner = $evoker; }
	protected function onDispose() : void{ $this->summoner = null; parent::onDispose(); }
	protected function shownHandItem() : ?Item{ return VanillaItems::IRON_SWORD(); }
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if($this->isAlive()){ $before = $this->lifeTicks; $this->lifeTicks -= $tickDiff; if($this->lifeTicks <= 0 && intdiv(-$before, 20) !== intdiv(-$this->lifeTicks, 20)){ $this->attack(new \pocketmine\event\entity\EntityDamageEvent($this, \pocketmine\event\entity\EntityDamageEvent::CAUSE_STARVATION, 1)); } }
		return $hasUpdate;
	}
	private function endCharge() : void{
		$this->chargeTicks = 0;
		$this->goal = null;
		$this->setAnimationFlag(EntityMetadataFlags::CHARGE_ATTACK, false);
		$this->setTargetEntity(null);
	}
	protected function tickWandering(int $tickDiff) : void{
		if($this->summoner !== null && ($this->summoner->isClosed() || !$this->summoner->isAlive())){ $this->summoner = null; }
		$this->home = $this->summoner?->getPosition()->asVector3() ?? $this->home ?? $this->getPosition()->asVector3();
		$target = $this->nearestSurvivalPlayer(24);
		$pos = $this->getPosition();
		if($this->chargeTicks > 0){
			$this->chargeTicks -= $tickDiff;
			if($target === null || $this->chargeTicks <= 0){ $this->endCharge(); return; }
			if($this->getBoundingBox()->expandedCopy(0.3, 0.3, 0.3)->intersectsWith($target->getBoundingBox())){
				$damage = \pocketmine\entity\ai\MobStats::scaleDamage(9.0, $this->getWorld()->getDifficulty());
				if($damage > 0){ $this->swingArm(); $target->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage)); }
				$this->endCharge();
				return;
			}
			$d = $target->getEyePos()->subtractVector($pos); $length = max(0.1, $d->length());
			$this->steer($d->x / $length * 0.5, $d->y / $length * 0.5, $d->z / $length * 0.5, 0.2, 30.0);
			return;
		}
		if($target !== null && mt_rand(1, 7) === 1 && $pos->distanceSquared($target->getPosition()) > 4){
			$this->chargeTicks = 80;
			$this->setTargetEntity($target);
			$this->setAnimationFlag(EntityMetadataFlags::CHARGE_ATTACK, true);
			$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::CHARGE);
			return;
		}
		if($this->goal === null || $pos->distanceSquared($this->goal) < 1){
			if(mt_rand(1, 7) === 1){ $this->goal = $this->home->add(mt_rand(-7, 7) + 0.5, mt_rand(-2, 5) + 0.5, mt_rand(-7, 7) + 0.5); }
			else{ $m = $this->getMotion(); $this->setMotion($m->multiply(0.9)); }
			return;
		}
		$d = $this->goal->subtractVector($pos); $length = max(0.1, $d->length()); $speed = min(0.2, $length * 0.1);
		$this->steer($d->x / $length * $speed, $d->y / $length * $speed, $d->z / $length * $speed);
	}
}

class VindicatorMob extends GenericHostileMob{
	use RaiderTrait;
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->initRaider($nbt); }
	public function saveNBT() : CompoundTag{ return $this->saveRaider(parent::saveNBT()); }
	public function getDrops() : array{ return $this->raiderDrops(parent::getDrops()); }
	protected function shownHandItem() : ?Item{ return VanillaItems::IRON_AXE(); }
	protected function tickWandering(int $tickDiff) : void{
		if($this->getCombatTarget() !== null || !$this->tickRaidMarch($tickDiff)){ parent::tickWandering($tickDiff); }
		$this->setHeldFlag(EntityMetadataFlags::ANGRY, $this->getCombatTarget() !== null); // raises the axe
	}
	protected const ENTITY_ID = EntityIds::VINDICATOR;
	protected const DISPLAY_NAME = "Vindicator";
	protected const SPAWN_EGG_GETTER = "VINDICATOR_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class WanderingTraderMob extends GenericAnimalMob implements \pocketmine\entity\trade\Trader{
	protected const ENTITY_ID = EntityIds::WANDERING_TRADER;
	protected const DISPLAY_NAME = "Wandering Trader";
	protected const SPAWN_EGG_GETTER = "WANDERING_TRADER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;

	/** Vanilla wandering trader offers: [item, count, emeralds, max uses]. */
	private const COMMON = [
		["sea_pickle", 1, 2, 5], ["slime_ball", 1, 4, 5], ["glowstone", 1, 2, 5], ["nautilus_shell", 1, 5, 5],
		["fern", 1, 1, 12], ["sugar_cane", 1, 1, 8], ["pumpkin", 1, 1, 4], ["kelp", 1, 3, 12], ["cactus", 1, 3, 8],
		["dandelion", 1, 1, 12], ["poppy", 1, 1, 12], ["blue_orchid", 1, 1, 8], ["allium", 1, 1, 12], ["azure_bluet", 1, 1, 12],
		["red_tulip", 1, 1, 12], ["orange_tulip", 1, 1, 12], ["white_tulip", 1, 1, 12], ["pink_tulip", 1, 1, 12],
		["oxeye_daisy", 1, 1, 12], ["cornflower", 1, 1, 12], ["lily_of_the_valley", 1, 1, 7], ["wheat_seeds", 1, 1, 12],
		["beetroot_seeds", 1, 1, 12], ["pumpkin_seeds", 1, 1, 12], ["melon_seeds", 1, 1, 12], ["acacia_sapling", 1, 5, 8],
		["birch_sapling", 1, 5, 8], ["dark_oak_sapling", 1, 5, 8], ["jungle_sapling", 1, 5, 8], ["oak_sapling", 1, 5, 8],
		["spruce_sapling", 1, 5, 8], ["cherry_sapling", 1, 5, 8], ["mangrove_propagule", 1, 5, 8], ["red_dye", 3, 1, 12],
		["white_dye", 3, 1, 12], ["blue_dye", 3, 1, 12], ["pink_dye", 3, 1, 12], ["black_dye", 3, 1, 12], ["green_dye", 3, 1, 12],
		["light_gray_dye", 3, 1, 12], ["magenta_dye", 3, 1, 12], ["yellow_dye", 3, 1, 12], ["gray_dye", 3, 1, 12],
		["purple_dye", 3, 1, 12], ["light_blue_dye", 3, 1, 12], ["lime_dye", 3, 1, 12], ["orange_dye", 3, 1, 12],
		["brown_dye", 3, 1, 12], ["cyan_dye", 3, 1, 12], ["brain_coral_block", 1, 3, 8], ["bubble_coral_block", 1, 3, 8],
		["fire_coral_block", 1, 3, 8], ["horn_coral_block", 1, 3, 8], ["tube_coral_block", 1, 3, 8], ["vines", 1, 1, 12],
		["brown_mushroom", 1, 1, 12], ["red_mushroom", 1, 1, 12], ["lily_pad", 2, 1, 5], ["small_dripleaf", 2, 1, 5],
		["sand", 8, 1, 8], ["red_sand", 4, 1, 6], ["pointed_dripstone", 2, 1, 5], ["rooted_dirt", 2, 1, 5], ["moss_block", 2, 1, 5],
	];
	private const RARE = [
		["tropical_fish_bucket", 1, 5, 4], ["pufferfish_bucket", 1, 5, 4], ["packed_ice", 1, 3, 6], ["blue_ice", 1, 6, 6],
		["gunpowder", 1, 1, 8], ["podzol", 3, 3, 6],
	];

	/** @var \pocketmine\entity\trade\TradeOffer[] */
	private array $offers = [];
	private ?Player $tradingPlayer = null;
	private int $lifeTicks = 0;

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		foreach($nbt->getListTag("BetterPMMPOffers") ?? [] as $tag){
			if($tag instanceof CompoundTag && ($offer = \pocketmine\entity\trade\TradeOffer::fromNbt($tag)) !== null){
				$this->offers[] = $offer;
			}
		}
		$this->lifeTicks = $nbt->getInt("BetterPMMPLife", 0);
		if(count($this->offers) === 0){
			$this->rollOffers();
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$list = new \pocketmine\nbt\tag\ListTag();
		foreach($this->offers as $i => $offer){
			$list->push($offer->toNbt($i + 1));
		}
		$nbt->setTag("BetterPMMPOffers", $list);
		$nbt->setInt("BetterPMMPLife", $this->lifeTicks);
		return $nbt;
	}

	private function rollOffers() : void{
		$parser = \pocketmine\item\StringToItemParser::getInstance();
		$emerald = VanillaItems::EMERALD();
		$pick = function(array $table, int $count) use ($parser, $emerald) : void{
			$keys = array_keys($table);
			shuffle($keys);
			$added = 0;
			foreach($keys as $key){
				if($added >= $count){
					break;
				}
				[$name, $amount, $price, $uses] = $table[$key];
				$item = $parser->parse($name);
				if($item === null){
					continue;
				}
				$this->offers[] = new \pocketmine\entity\trade\TradeOffer((clone $emerald)->setCount($price), null, $item->setCount($amount), $uses, 1, 0);
				++$added;
			}
		};
		$pick(self::COMMON, 5);
		$pick(self::RARE, 1);
	}

	public function getOffers() : array{ return $this->offers; }
	public function getLevel() : int{ return 0; }
	public function isBaby() : bool{ return false; }

	public function setTradingPlayer(?Player $player) : void{
		$this->tradingPlayer = $player;
		$this->networkPropertiesDirty = true;
		$this->sendData(null);
	}

	public function onTrade(Player $player, \pocketmine\entity\trade\TradeOffer $offer, int $times) : void{
		foreach($this->getWorld()->getPlayers() as $viewer){
			$window = $viewer->getCurrentWindow();
			if($window instanceof \pocketmine\inventory\TradeInventory && $window->getVillager() === $this){
				$viewer->getNetworkSession()->getInvManager()?->syncTradeWindow($window);
			}
		}
	}

	public function getInteractButtonText(Player $player) : string{
		return "action.interact.trade";
	}

	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		if(!$this->isAlive() || ($this->tradingPlayer !== null && $this->tradingPlayer !== $player && $this->tradingPlayer->isConnected())){
			return false;
		}
		$this->getNavigator()->stop();
		$this->tradingPlayer = $player;
		$this->networkPropertiesDirty = true;
		$this->sendData(null);
		$player->setCurrentWindow(new \pocketmine\inventory\TradeInventory($this));
		return true;
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->tradingPlayer !== null && $this->tradingPlayer->isConnected()){
			$this->getNavigator()->stop();
			return;
		}
		parent::tickWandering($tickDiff);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$result = parent::entityBaseTick($tickDiff);
		// vanilla: the trader leaves after 40-60 minutes
		if(($this->lifeTicks += $tickDiff) >= 48000 && $this->tradingPlayer === null){
			$this->flagForDespawn();
		}
		return $result;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setLong(EntityMetadataProperties::TRADING_PLAYER_EID, $this->tradingPlayer !== null && $this->tradingPlayer->isConnected() ? $this->tradingPlayer->getId() : -1);
	}
}

class WardenMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::WARDEN;
	protected const DISPLAY_NAME = "Warden";
	protected const SPAWN_EGG_GETTER = "WARDEN_SPAWN_EGG";
	protected const HEIGHT = 2.9;
	protected const WIDTH = 0.9;
	/** pose flag => length in ticks */
	private const POSES = [EntityMetadataFlags::EMERGING => 140, EntityMetadataFlags::DIGGING => 110, EntityMetadataFlags::ROARING => 84, EntityMetadataFlags::SNIFFING => 83, EntityMetadataFlags::SONIC_BOOM => 60];
	private ?int $pose = null;
	private int $poseTicks = 0;
	private int $sniffCooldown = 100;
	private int $boomCooldown = 100;
	private int $idleTicks = 0;
	private int $heartbeatTicks = 0;
	private ?int $roaredAt = null;

	/** Digs itself out of the ground (called by a sculk shrieker). */
	public function emerge() : void{ $this->startPose(EntityMetadataFlags::EMERGING); $this->playNamedSound("mob.warden.emerge", 5.0); }

	private function startPose(int $flag) : void{
		$this->endPose();
		$this->pose = $flag;
		$this->poseTicks = 0;
		$this->getNavigator()->stop();
		$this->setAnimationFlag($flag, true);
	}
	private function endPose() : void{
		if($this->pose !== null){ $this->setAnimationFlag($this->pose, false); $this->pose = null; }
	}
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if(($this->pose === EntityMetadataFlags::EMERGING || $this->pose === EntityMetadataFlags::DIGGING) && $source->getCause() !== \pocketmine\event\entity\EntityDamageEvent::CAUSE_VOID){ $source->cancel(); return; }
		parent::attack($source);
	}
	/** the warden is blind: it does not notice who sneaks */
	protected function isValidCombatTarget(Living $target, bool $keep) : bool{
		if(!$keep && $target instanceof Player && $target->isSneaking() && $target->getPosition()->distanceSquared($this->getPosition()) > 9){ return false; }
		return parent::isValidCombatTarget($target, $keep);
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::HEARTBEAT_INTERVAL_TICKS, $this->heartbeatInterval());
	}
	private function heartbeatInterval() : int{ return $this->getCombatTarget() !== null ? 10 : 40; }

	private function sonicBoom(Living $target) : void{
		$from = $this->getPosition()->add(0, 1.6, 0);
		$to = $target->getEyePos()->subtractVector($from);
		$length = max(0.1, $to->length());
		$dir = $to->divide($length);
		$world = $this->getWorld();
		for($i = 1; $i < (int) floor($length) + 7; ++$i){ $world->addParticle($from->addVector($dir->multiply($i)), new \pocketmine\world\particle\SonicExplosionParticle()); }
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SONIC_BOOM);
		$event = new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $target, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC, 10, [], 0.0);
		$target->attack($event);
		if(!$event->isCancelled()){ $target->setMotion(new \pocketmine\math\Vector3($dir->x * 1.6, 0.5, $dir->z * 1.6)); }
	}

	/** @return bool true while the warden stands in a pose */
	private function tickPose(?Living $target, int $tickDiff) : bool{
		if($this->pose === null){ return false; }
		$before = $this->poseTicks;
		$this->poseTicks += $tickDiff;
		$reached = fn(int $tick) : bool => $before < $tick && $this->poseTicks >= $tick;
		$m = $this->getMotion(); $this->setMotion(new \pocketmine\math\Vector3(0, $m->y, 0));
		if($this->pose === EntityMetadataFlags::ROARING){
			if($target !== null){ $this->faceTarget($target); }
			if($reached(25)){ $this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::ROAR); }
		}elseif($this->pose === EntityMetadataFlags::SONIC_BOOM){
			if($target === null){ $this->endPose(); return true; }
			if($this->poseTicks <= 34){ $this->faceTarget($target); }
			if($reached(34) && $target->getPosition()->distanceSquared($this->getPosition()) <= 20 * 20){ $this->sonicBoom($target); }
		}
		if($this->poseTicks >= self::POSES[$this->pose]){
			$pose = $this->pose;
			if($pose === EntityMetadataFlags::DIGGING){ $this->flagForDespawn(); return true; }
			$this->endPose();
			if($pose === EntityMetadataFlags::SONIC_BOOM){ $this->boomCooldown = 40; }
			elseif($pose === EntityMetadataFlags::ROARING){ $this->boomCooldown = 100; }
			elseif($pose === EntityMetadataFlags::SNIFFING && ($found = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 6.0)) !== null){ $this->angerAt($found); }
		}
		return true;
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->pose === EntityMetadataFlags::EMERGING || $this->pose === EntityMetadataFlags::DIGGING){ $this->tickPose(null, $tickDiff); return; }
		$before = $this->heartbeatInterval();
		$target = $this->findTarget($tickDiff);
		if($this->heartbeatInterval() !== $before){ $this->networkPropertiesDirty = true; }
		if(($this->heartbeatTicks += $tickDiff) >= $this->heartbeatInterval()){ $this->heartbeatTicks = 0; $this->playNamedSound("mob.warden.heartbeat"); }
		$this->boomCooldown = max(0, $this->boomCooldown - $tickDiff);
		$this->sniffCooldown = max(0, $this->sniffCooldown - $tickDiff);
		if($target !== null && $target->getId() !== $this->roaredAt){
			$this->roaredAt = $target->getId();
			$this->startPose(EntityMetadataFlags::ROARING); // roars at every new enemy first
		}
		if($this->tickPose($target, $tickDiff)){ return; }
		if($target !== null){
			$this->idleTicks = 0;
			$d = $target->getPosition()->subtractVector($this->getPosition());
			if($this->boomCooldown === 0 && $d->x * $d->x + $d->z * $d->z > 9 && $d->x * $d->x + $d->z * $d->z <= 15 * 15 && abs($d->y) <= 20){
				$this->startPose(EntityMetadataFlags::SONIC_BOOM);
				$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::SONIC_CHARGE);
				return;
			}
			$this->tickMelee($target, $tickDiff);
			return;
		}
		$this->roaredAt = null;
		if(($this->idleTicks += $tickDiff) >= 1200 && $this->isOnGround()){
			if($this->getNameTag() === ""){ $this->startPose(EntityMetadataFlags::DIGGING); $this->playNamedSound("mob.warden.dig", 5.0); return; }
			$this->idleTicks = 0;
		}
		if($this->sniffCooldown === 0 && $this->isOnGround()){
			$this->sniffCooldown = 83 + mt_rand(100, 200);
			$this->startPose(EntityMetadataFlags::SNIFFING);
			$this->playNamedSound("mob.warden.sniff", 5.0);
			return;
		}
		GenericVanillaMob::tickWandering($tickDiff);
	}
}

/**
 * BetterPMMP: vanilla witch - keeps 6-8 blocks away and throws a splash
 * potion every 3 s (slowness at range, poison while the target is healthy,
 * weakness up close, otherwise harming), drinks healing when hurt, fire
 * resistance when burning and water breathing under water, and takes only
 * 15 % of magic damage.
 */
class WitchMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::WITCH;
	protected const DISPLAY_NAME = "Witch";
	protected const SPAWN_EGG_GETTER = "WITCH_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	private int $throwCooldown = 40;
	/** BetterPMMP: the witch holds the potion for 1.6 s while it drinks */
	private int $drinkTicks = 0;
	private ?\pocketmine\item\PotionType $drinking = null;
	protected function shownHandItem() : ?Item{ return $this->drinking !== null ? VanillaItems::POTION()->setType($this->drinking) : VanillaItems::AIR(); }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($source->getCause() === \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC){
			$source->setModifier(-$source->getFinalDamage() * 0.85, \pocketmine\event\entity\EntityDamageEvent::MODIFIER_RESISTANCE);
		}
		parent::attack($source);
	}
	private function startDrinking(\pocketmine\item\PotionType $type) : void{
		$this->drinking = $type;
		$this->drinkTicks = 32;
		$this->broadcastHandItems();
		$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::WITCH_DRINK_POTION);
		$this->playMobSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::DRINK);
	}
	private function finishDrinking(\pocketmine\item\PotionType $type) : void{
		foreach($type->getEffects() as $effect){ $this->getEffects()->add($effect); }
		if($type === \pocketmine\item\PotionType::HEALING()){ $this->heal(new \pocketmine\event\entity\EntityRegainHealthEvent($this, 4, \pocketmine\event\entity\EntityRegainHealthEvent::CAUSE_MAGIC)); }
		$this->drinking = null;
		$this->broadcastHandItems();
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->throwCooldown = max(0, $this->throwCooldown - $tickDiff);
		if(mt_rand(1, 1333) === 1){ $this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::WITCH_SPELL_PARTICLES); }
		$target = $this->findTarget($tickDiff);
		if($this->drinking !== null){
			if(($this->drinkTicks -= $tickDiff) <= 0){ $this->finishDrinking($this->drinking); }
		}else{
			$effects = $this->getEffects();
			if($this->isUnderwater() && !$effects->has(\pocketmine\entity\effect\VanillaEffects::WATER_BREATHING())){ if(mt_rand(1, 7) === 1){ $this->startDrinking(\pocketmine\item\PotionType::WATER_BREATHING()); } }
			elseif($this->isOnFire() && !$effects->has(\pocketmine\entity\effect\VanillaEffects::FIRE_RESISTANCE())){ if(mt_rand(1, 7) === 1){ $this->startDrinking(\pocketmine\item\PotionType::FIRE_RESISTANCE()); } }
			elseif($this->getHealth() < $this->getMaxHealth() && mt_rand(1, 20) === 1){ $this->startDrinking(\pocketmine\item\PotionType::HEALING()); }
			elseif($target !== null && $target->getPosition()->distanceSquared($this->getPosition()) > 121 && !$effects->has(\pocketmine\entity\effect\VanillaEffects::SPEED()) && mt_rand(1, 2) === 1){ $this->startDrinking(\pocketmine\item\PotionType::SWIFTNESS()); }
		}
		if($target === null){ GenericVanillaMob::tickWandering($tickDiff); return; }
		$d = $target->getPosition()->subtractVector($this->getPosition());
		$horizontal = sqrt($d->x * $d->x + $d->z * $d->z);
		if($horizontal > 8 || !$this->canSeeEntity($target)){
			$this->getNavigator()->moveTo($target->getPosition(), $this->getWalkSpeed(true) * ($this->drinking !== null ? 0.75 : 1.0), 6.0);
			$this->getNavigator()->tick($tickDiff);
		}else{
			$this->getNavigator()->stop();
		}
		$this->faceTarget($target);
		if($this->drinking !== null || $this->throwCooldown > 0 || $horizontal > 10 || !$this->canSeeEntity($target)){ return; }
		$this->throwCooldown = 60;
		$effects = $target->getEffects();
		$type = match(true){
			$horizontal >= 8 && !$effects->has(\pocketmine\entity\effect\VanillaEffects::SLOWNESS()) => \pocketmine\item\PotionType::SLOWNESS(),
			$target->getHealth() >= 8 && !$effects->has(\pocketmine\entity\effect\VanillaEffects::POISON()) => \pocketmine\item\PotionType::POISON(),
			$horizontal <= 3 && !$effects->has(\pocketmine\entity\effect\VanillaEffects::WEAKNESS()) && mt_rand(0, 3) === 0 => \pocketmine\item\PotionType::WEAKNESS(),
			default => \pocketmine\item\PotionType::HARMING(),
		};
		$eye = $this->getPosition()->add(0, 1.4, 0);
		$aim = new \pocketmine\math\Vector3($d->x, $target->getPosition()->y + 1.1 - $eye->y + $horizontal * 0.2, $d->z);
		$potion = new \pocketmine\entity\projectile\SplashPotion(Location::fromObject($eye, $this->getWorld()), $this, $type);
		$potion->setMotion($aim->normalize()->multiply(0.75));
		$potion->spawnToAll();
		$this->swingArm();
		$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::WITCH_THROW_POTION);
		$this->playNamedSound("mob.witch.throw");
	}
}

class WitherMob extends GenericHostileFlyingMob{
	protected const ENTITY_ID = EntityIds::WITHER;
	protected const DISPLAY_NAME = "Wither";
	protected const SPAWN_EGG_GETTER = "WITHER_SPAWN_EGG";
	protected const HEIGHT = 3.0;
	protected const WIDTH = 1.0;

	/** Bedrock: the Wither charges for about 10 seconds after being summoned. */
	public const SUMMON_CHARGE_TICKS = 220;
	private const TAG_CHARGE = "BetterPMMPWitherCharge";

	private int $chargeTicks = 0;
	private int $regenTicks = 0;
	private int $bossBarTicks = 0;
	private int $breakTicks = 0;
	private ?BossBarTracker $bossBar = null;
	/** @var array{?Living, ?Living, ?Living} what the main, right and left head look at */
	private array $headTargets = [null, null, null];
	/** @var array{int, int, int} ticks until each head shoots again */
	private array $headTicks = [40, 20, 30];

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth(600); //Bedrock Edition value
		$this->chargeTicks = $nbt->getInt(self::TAG_CHARGE, 0);
		if($this->chargeTicks <= 0 && $nbt->getTag("Health") === null){
			$this->setHealth(600);
		}
		$this->bossBar = new BossBarTracker($this, "Wither", BossBarColor::PURPLE, BossBarOverlay::PROGRESS, 64);
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setInt(self::TAG_CHARGE, $this->chargeTicks);
		return $nbt;
	}

	/** Starts the summoning charge: invulnerable, health fills up, then a big explosion. */
	public function startCharging() : void{
		$this->chargeTicks = self::SUMMON_CHARGE_TICKS;
		$this->setHealth(1);
		$this->networkPropertiesDirty = true;
	}

	public function isCharging() : bool{ return $this->chargeTicks > 0; }
	public function isFireProof() : bool{ return true; }
	public function canBreathe() : bool{ return true; }
	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }

	/** Below half of its health arrows bounce off. */
	private function isArmored() : bool{ return $this->getHealth() <= $this->getMaxHealth() / 2; }

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::WITHER_INVULNERABLE_TICKS, max(0, $this->chargeTicks));
		$properties->setShort(EntityMetadataProperties::WITHER_AERIAL_ATTACK, $this->isArmored() && $this->chargeTicks <= 0 ? 0 : 1); // 0 = the client shows the armor
		foreach([EntityMetadataProperties::WITHER_TARGET_1, EntityMetadataProperties::WITHER_TARGET_2, EntityMetadataProperties::WITHER_TARGET_3] as $head => $key){
			$properties->setLong($key, $this->headTargets[$head]?->getId() ?? 0);
		}
	}

	private static function isUndead(Entity $entity) : bool{
		return in_array($entity::getNetworkTypeId(), [EntityIds::WITHER, EntityIds::ZOMBIE, EntityIds::HUSK, EntityIds::DROWNED, EntityIds::ZOMBIE_VILLAGER, EntityIds::ZOMBIE_VILLAGER_V2, EntityIds::ZOMBIE_PIGMAN, EntityIds::ZOGLIN, EntityIds::ZOMBIE_HORSE,
			EntityIds::ZOMBIE_NAUTILUS, EntityIds::CAMEL_HUSK, EntityIds::SKELETON, EntityIds::STRAY, EntityIds::BOGGED, EntityIds::PARCHED, EntityIds::WITHER_SKELETON, EntityIds::SKELETON_HORSE, EntityIds::PHANTOM, EntityIds::GHAST], true);
	}

	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		$void = $source->getCause() === \pocketmine\event\entity\EntityDamageEvent::CAUSE_VOID;
		if(!$void && ($this->chargeTicks > 0 || in_array($source->getCause(), [\pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, \pocketmine\event\entity\EntityDamageEvent::CAUSE_SUFFOCATION], true)
			|| ($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && $source->getDamager() instanceof WitherMob)
			|| ($this->isArmored() && $source instanceof \pocketmine\event\entity\EntityDamageByChildEntityEvent && $source->getCause() === \pocketmine\event\entity\EntityDamageEvent::CAUSE_PROJECTILE))){
			$source->cancel();
		}
		$armored = $this->isArmored();
		parent::attack($source);
		if($source->isCancelled() || !$this->isAlive()){ return; }
		if($armored !== $this->isArmored()){ $this->networkPropertiesDirty = true; }
		if($this->breakTicks <= 0){ $this->breakTicks = 20; }
		if($source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Living && $this->isPrey($damager)){ $this->setHeadTarget(0, $damager); }
	}

	private function isPrey(?Living $target, float $range = 32.0) : bool{
		return $target !== null && $target !== $this && $target->isAlive() && !$target->isClosed() && $target->getWorld() === $this->getWorld() && !self::isUndead($target)
			&& !($target instanceof Player && ($target->isCreative() || $target->isSpectator()))
			&& $target->getPosition()->distanceSquared($this->getPosition()) <= $range * $range;
	}

	private function setHeadTarget(int $head, ?Living $target) : void{
		if($this->headTargets[$head] !== $target){
			$this->headTargets[$head] = $target;
			$this->networkPropertiesDirty = true;
		}
	}

	private function findPrey(bool $random) : ?Living{
		$best = $this->nearestSurvivalPlayer(32);
		if($best !== null && !$random && $this->seesPlayer($best)){ return $best; }
		$found = [];
		foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(20, 8, 20), $this) as $entity){
			if($entity instanceof Living && !$entity instanceof \pocketmine\entity\object\ArmorStand && $this->isPrey($entity, 20)){ $found[] = $entity; }
		}
		return $found === [] ? $best : $found[mt_rand(0, count($found) - 1)];
	}

	/** Where a head sits: 0 in the middle, 1 right, 2 left. */
	private function headPosition(int $head) : \pocketmine\math\Vector3{
		if($head === 0){ return $this->getPosition()->add(0, 3.0, 0); }
		$yaw = deg2rad($this->getLocation()->yaw + 180.0 * ($head - 1));
		return $this->getPosition()->add(cos($yaw) * 1.3, 2.2, sin($yaw) * 1.3);
	}

	private function shootSkull(int $head, Living $target, bool $dangerous) : void{
		$from = $this->headPosition($head);
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() * 0.5, 0)->subtractVector($from);
		if($aim->lengthSquared() < 0.01){ return; }
		$aim = $aim->normalize();
		$location = Location::fromObject($from->addVector($aim->multiply(0.5)), $this->getWorld(), rad2deg(atan2(-$aim->x, $aim->z)), -rad2deg(atan2($aim->y, sqrt($aim->x * $aim->x + $aim->z * $aim->z))));
		$skull = $dangerous ? new \pocketmine\entity\projectile\DangerousWitherSkull($location, $this) : new \pocketmine\entity\projectile\WitherSkull($location, $this);
		$skull->setMotion($aim->multiply($dangerous ? 0.6 : 1.0));
		$skull->spawnToAll();
		$this->playNamedSound("mob.wither.shoot", 3.0);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$result = parent::entityBaseTick($tickDiff);
		if(($this->bossBarTicks += $tickDiff) >= 10){
			$this->bossBarTicks = 0;
			$this->bossBar?->sync();
		}
		if(!$this->isAlive()){
			return $result;
		}
		if($this->chargeTicks > 0){
			$this->chargeTicks -= $tickDiff;
			$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
			$this->setHealth(min($this->getMaxHealth(), max(1, $this->getMaxHealth() * (1 - max(0, $this->chargeTicks) / self::SUMMON_CHARGE_TICKS))));
			$this->networkPropertiesDirty = true;
			if($this->chargeTicks <= 0){
				$this->chargeTicks = 0;
				$this->setHealth($this->getMaxHealth());
				$this->playNamedSound("mob.wither.spawn", 4.0);
				$explosion = new Explosion(Position::fromObject($this->getPosition()->add(0, 1.5, 0), $this->getWorld()), 7, $this);
				$explosion->explodeA();
				$explosion->explodeB();
			}
			return true;
		}
		//natural regeneration: 1 health per second
		if(($this->regenTicks += $tickDiff) >= 20){
			$this->regenTicks = 0;
			if($this->getHealth() < $this->getMaxHealth()){
				$armored = $this->isArmored();
				$this->setHealth(min($this->getMaxHealth(), $this->getHealth() + 1));
				if($armored !== $this->isArmored()){ $this->networkPropertiesDirty = true; }
			}
		}
		if($this->breakTicks > 0 && ($this->breakTicks -= $tickDiff) <= 0){ $this->breakBlocks(); }
		return true;
	}

	/** Vanilla: a second after it was hurt the wither breaks the blocks it touches. */
	private function breakBlocks() : void{
		$this->breakTicks = 0;
		$world = $this->getWorld();
		if(!\pocketmine\world\GameRules::bool($world, "mobgriefing")){ return; }
		$pos = $this->getPosition();
		$broken = false;
		for($x = $pos->getFloorX() - 1; $x <= $pos->getFloorX() + 1; ++$x){ for($z = $pos->getFloorZ() - 1; $z <= $pos->getFloorZ() + 1; ++$z){ for($y = $pos->getFloorY(); $y <= $pos->getFloorY() + 3; ++$y){
			if(!$world->isInWorld($x, $y, $z)){ continue; }
			$block = $world->getBlockAt($x, $y, $z);
			if($block->getTypeId() === \pocketmine\block\BlockTypeIds::AIR || $block instanceof \pocketmine\block\Liquid || !$block->getBreakInfo()->isBreakable()){ continue; }
			$world->useBreakOn(new \pocketmine\math\Vector3($x, $y, $z));
			$broken = true;
		} } }
		if($broken){ $this->playNamedSound("mob.wither.break_block"); }
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->chargeTicks > 0){
			return;
		}
		$difficulty = $this->getWorld()->getDifficulty();
		foreach([0, 1, 2] as $head){
			$target = $this->headTargets[$head];
			if(!$this->isPrey($target, 48)){ $target = null; }
			$this->headTicks[$head] -= $tickDiff;
			if($this->headTicks[$head] <= 0){
				if($target === null || ($head > 0 && mt_rand(1, 6) === 1)){ $target = $this->findPrey($head > 0); }
				$this->headTicks[$head] = $head === 0 ? 40 : mt_rand(20, 40);
				if($target !== null && $target->getPosition()->distanceSquared($this->getPosition()) <= 30 * 30 && $this->canSeeFrom($target)){
					$this->shootSkull($head, $target, $head === 0 ? mt_rand(1, 1000) === 1 : ($difficulty >= \pocketmine\world\World::DIFFICULTY_NORMAL && mt_rand(1, 10) === 1));
				}
			}
			$this->setHeadTarget($head, $target);
		}
		$target = $this->headTargets[0];
		if($target === null){ GenericFreeMotionMob::tickWandering($tickDiff); return; }
		$pos = $this->getPosition();
		$to = $target->getPosition();
		$dx = $to->x - $pos->x; $dz = $to->z - $pos->z;
		$flat = max(0.01, sqrt($dx * $dx + $dz * $dz));
		$height = $this->isArmored() ? 0.0 : 5.0;
		$speed = $flat > 3 ? 0.3 : 0.0;
		$this->steer($dx / $flat * $speed, max(-0.25, min(0.3, ($to->y + $height - $pos->y) * 0.12)), $dz / $flat * $speed, 0.1, 0.0);
		$this->faceEntity($target, 15.0);
	}

	private function canSeeFrom(Living $target) : bool{
		$world = $this->getWorld();
		foreach(\pocketmine\math\VoxelRayTrace::betweenPoints($this->headPosition(0), $target->getEyePos()) as $p){
			$x = $p->getFloorX(); $z = $p->getFloorZ();
			if(!$world->isChunkLoaded($x >> 4, $z >> 4) || $world->getBlockAt($x, $p->getFloorY(), $z)->isFullCube()){ return false; }
		}
		return true;
	}

	protected function onDeath() : void{
		$this->bossBar?->hideAll();
		parent::onDeath();
	}

	protected function onDispose() : void{
		$this->bossBar?->hideAll();
		$this->headTargets = [null, null, null];
		parent::onDispose();
	}
}

class WitherSkeletonMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::WITHER_SKELETON;
	protected const DISPLAY_NAME = "Wither Skeleton";
	protected const SPAWN_EGG_GETTER = "WITHER_SKELETON_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	protected function shownHandItem() : ?Item{ return VanillaItems::STONE_SWORD(); }
}

class WolfMob extends GenericAnimalMob implements TameablePet{
	/** BetterPMMP: wolf armor (64 durability) takes the damage instead of the wolf; scutes repair it, the owner removes it with shears */
	private ?Item $wolfArmor = null;
	private int $wolfArmorDurability = 0;
	public function getBodyArmor() : Item{ return $this->wolfArmor ?? VanillaItems::AIR(); }
	private static function isWolfArmor(Item $item) : bool{ return $item instanceof \pocketmine\item\GenericBedrockItem && $item->getBedrockName() === "minecraft:wolf_armor"; }
	private static function isScute(Item $item) : bool{ return $item instanceof \pocketmine\item\GenericBedrockItem && $item->getBedrockName() === "minecraft:armadillo_scute"; }
	private function wolfArmorInteract(Player $player) : bool{
		if(!$this->isTamed() || !$this->isOwnedBy($player)){ return false; }
		$held = $player->getInventory()->getItemInHand();
		if($this->wolfArmor === null && self::isWolfArmor($held) && !$this->isBaby()){
			$this->wolfArmor = (clone $held)->setCount(1);
			$this->wolfArmorDurability = 64 - $held->getNamedTag()->getInt("BetterPMMPDamage", 0);
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			$this->broadcastEquipment();
			return true;
		}
		if($this->wolfArmor !== null && self::isScute($held) && $this->wolfArmorDurability < 64){
			$this->wolfArmorDurability = min(64, $this->wolfArmorDurability + 8);
			if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
			return true;
		}
		if($this->wolfArmor !== null && $held->getTypeId() === VanillaItems::SHEARS()->getTypeId()){
			$armor = $this->wolfArmor;
			$tag = $armor->getNamedTag(); $tag->setInt("BetterPMMPDamage", 64 - $this->wolfArmorDurability); $armor->setNamedTag($tag);
			$this->getWorld()->dropItem($this->getPosition(), $armor);
			$this->wolfArmor = null;
			$this->broadcastEquipment();
			return true;
		}
		return false;
	}
	protected const ENTITY_ID = EntityIds::WOLF;
	use TameableTrait;
	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt); $this->initTameable($nbt);
		$armor = $nbt->getCompoundTag("BetterPMMPWolfArmor");
		if($armor !== null){ try{ $this->wolfArmor = Item::nbtDeserialize($armor); $this->wolfArmorDurability = $nbt->getInt("BetterPMMPWolfArmorDurability", 64); }catch(\Exception){ $this->wolfArmor = null; } }
	}
	public function saveNBT() : CompoundTag{
		$nbt = $this->saveTameable(parent::saveNBT());
		if($this->wolfArmor !== null){ $nbt->setTag("BetterPMMPWolfArmor", $this->wolfArmor->nbtSerialize()); $nbt->setInt("BetterPMMPWolfArmorDurability", $this->wolfArmorDurability); }
		return $nbt;
	}
	public function getDrops() : array{ $drops = parent::getDrops(); if($this->wolfArmor !== null){ $drops[] = $this->wolfArmor; } return $drops; }
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $this->syncTameable($properties); }
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{ return $this->wolfArmorInteract($player) || ($this->tameableInteract($player) ?? parent::onInteract($player, $clickPos)); }
	protected function getTamingItems() : array{ return [VanillaItems::BONE()]; }
	protected function getTameChance() : int{ return 3; }
	protected function getTamedMaxHealth() : int{ return 40; }
	protected function petAttackDamage() : float{ return 4.0; }
	protected function usesCollar() : bool{ return true; }
	/** wild wolves fight back instead of fleeing */
	protected function shouldFleeFromAttacker(\pocketmine\event\entity\EntityDamageByEntityEvent $source) : bool{ return false; }
	public function attack(\pocketmine\event\entity\EntityDamageEvent $source) : void{
		if($this->isSitting() && !$source->isCancelled() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent){ $this->setSitting(false); }
		if($this->wolfArmor !== null && !$source->isCancelled() && !in_array($source->getCause(), [\pocketmine\event\entity\EntityDamageEvent::CAUSE_STARVATION, \pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, \pocketmine\event\entity\EntityDamageEvent::CAUSE_VOID, \pocketmine\event\entity\EntityDamageEvent::CAUSE_MAGIC], true)){
			// the armor takes the hit
			$this->wolfArmorDurability -= max(1, (int) ceil($source->getFinalDamage()));
			$source->cancel();
			if($this->wolfArmorDurability <= 0){
				$this->wolfArmor = null;
				$this->broadcastEquipment();
				$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\ItemBreakSound());
			}
		}
		parent::attack($source);
		if($this->isAlive() && $source instanceof \pocketmine\event\entity\EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Living){
			if($this->isTamed() && $damager instanceof Player && $this->isOwnedBy($damager)){ return; }
			$this->angryAt = $damager; $this->angryTicks = 400;
			$this->setAnimationFlag(EntityMetadataFlags::ANGRY, true);
		}
	}
	private ?Living $angryAt = null;
	private int $angryTicks = 0;
	private int $biteCooldown = 0;
	private bool $wet = false;
	private int $shakeTicks = 0;
	/** out of the water a wolf shakes its fur dry */
	private function tickWetFur(int $tickDiff) : void{
		if(\pocketmine\entity\ai\MobBehaviours::isInWater($this)){
			$this->wet = true;
			if($this->shakeTicks > 0){ $this->shakeTicks = 0; $this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::SHAKE_WETNESS_STOP); }
		}elseif($this->shakeTicks > 0){
			if(($this->shakeTicks -= $tickDiff) <= 0){ $this->shakeTicks = 0; $this->wet = false; }
		}elseif($this->wet && $this->isOnGround() && !$this->getNavigator()->isMoving()){
			$this->shakeTicks = 40;
			$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::SHAKE_WET);
			$this->playNamedSound("mob.wolf.shake");
		}
	}
	protected function tickWandering(int $tickDiff) : void{
		$this->biteCooldown = max(0, $this->biteCooldown - $tickDiff);
		$this->tickWetFur($tickDiff);
		if($this->ticksLived % 10 === 0){
			// tilts its head when someone nearby holds a bone (or meat once it is tame)
			$player = $this->angryAt === null ? \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 8.0) : null;
			$item = $player?->getInventory()->getItemInHand();
			$this->setAnimationFlag(EntityMetadataFlags::INTERESTED, $item !== null && ($item->getTypeId() === VanillaItems::BONE()->getTypeId() || ($this->isTamed() && $this->isBreedingFood($item))));
		}
		if($this->angryAt !== null && !$this->isSitting()){
			$t = $this->angryAt;
			if(($this->angryTicks -= $tickDiff) <= 0 || !$t->isAlive() || $t->isClosed() || $t->getWorld() !== $this->getWorld() || ($t instanceof Player && ($t->isCreative() || $t->isSpectator()))){ $this->angryAt = null; $this->setAnimationFlag(EntityMetadataFlags::ANGRY, false); }
			else{
				if($t->getPosition()->distanceSquared($this->getPosition()) < 2.5 * 2.5 && $this->biteCooldown === 0){ $this->biteCooldown = 20; $this->swingArm(); $t->attack(new \pocketmine\event\entity\EntityDamageByEntityEvent($this, $t, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->isTamed() ? 4 : 3)); }
				$this->getNavigator()->moveTo($t->getPosition(), $this->getWalkSpeed(true), 1.2); $this->getNavigator()->tick($tickDiff);
				return;
			}
		}
		if(!$this->tickPet($tickDiff)){ parent::tickWandering($tickDiff); }
	}
	protected const DISPLAY_NAME = "Wolf";
	protected const SPAWN_EGG_GETTER = "WOLF_SPAWN_EGG";
	protected const HEIGHT = 0.6;
	protected const WIDTH = 0.85;
}

class ZoglinMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::ZOGLIN;
	protected const DISPLAY_NAME = "Zoglin";
	protected const SPAWN_EGG_GETTER = "ZOGLIN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	/** BetterPMMP: zoglins attack every mob except creepers, ghasts and other zoglins, and throw their target up */
	protected function findCombatTarget() : ?\pocketmine\entity\Living{
		$target = parent::findCombatTarget();
		if($target !== null){ return $target; }
		$found = \pocketmine\entity\ai\MobBehaviours::nearest($this, 16.0, fn(Entity $e) : bool => $e instanceof \pocketmine\entity\Living && !$e instanceof Player && $e->isAlive() && !in_array($e::getNetworkTypeId(), [EntityIds::ZOGLIN, EntityIds::CREEPER, EntityIds::GHAST], true));
		return $found instanceof \pocketmine\entity\Living ? $found : null;
	}
	protected function onMeleeHit(\pocketmine\entity\Living $target) : void{ parent::onMeleeHit($target); $motion = $target->getMotion(); $target->setMotion(new \pocketmine\math\Vector3($motion->x, 0.5, $motion->z)); }
}

class ZombieHorseMob extends GenericAnimalMob{
	protected const ENTITY_ID = EntityIds::ZOMBIE_HORSE;
	protected const DISPLAY_NAME = "Zombie Horse";
	protected const SPAWN_EGG_GETTER = "ZOMBIE_HORSE_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

class ZombieNautilusMob extends GenericHostileSwimmingMob implements \pocketmine\entity\riding\Rideable{
	/** BetterPMMP: undead nautilus, spawns with a drowned on it (zombie nautilus jockey); the drowned steers it */
	use \pocketmine\entity\riding\RideableTrait;
	protected const ENTITY_ID = EntityIds::ZOMBIE_NAUTILUS;
	protected const DISPLAY_NAME = "Zombie Nautilus";
	protected const SPAWN_EGG_GETTER = "ZOMBIE_NAUTILUS_SPAWN_EGG";
	protected const HEIGHT = 0.95;
	protected const WIDTH = 0.875;
	public function getMaxRiders() : int{ return 1; }
	public function getSeatPosition(int $seat) : \pocketmine\math\Vector3{ return new \pocketmine\math\Vector3(0, 1.1, 0); }
	public function isControlledByDriver() : bool{ return false; }
	protected function initEntity(CompoundTag $nbt) : void{ $this->setMaxHealth(15); parent::initEntity($nbt); }
}

class ZombiePigmanMob extends GenericHostileMob{
	protected const ENTITY_ID = EntityIds::ZOMBIE_PIGMAN;
	protected const DISPLAY_NAME = "Zombie Pigman";
	protected const SPAWN_EGG_GETTER = "ZOMBIE_PIGMAN_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
	protected function shownHandItem() : ?Item{ return VanillaItems::GOLDEN_SWORD(); }
	protected function tickWandering(int $tickDiff) : void{ parent::tickWandering($tickDiff); $this->setAnimationFlag(EntityMetadataFlags::ANGRY, $this->getCombatTarget() !== null); }
}

class ZombieVillagerMob extends GenericHostileMob{
	/** BetterPMMP: vanilla cure - a zombie villager with Weakness that is fed a golden apple shakes for 3-5 minutes and turns into a villager */
	private int $cureTicks = 0;
	/** @phpstan-var \WeakReference<Player>|null */
	private ?\WeakReference $curedBy = null;
	protected function burnsInDaylight() : bool{ return true; }
	protected function initEntity(CompoundTag $nbt) : void{ parent::initEntity($nbt); $this->cureTicks = $nbt->getInt("BetterPMMPCureTicks", 0); if($this->cureTicks > 0){ $this->setPersistent(); } }
	public function saveNBT() : CompoundTag{ return parent::saveNBT()->setInt("BetterPMMPCureTicks", $this->cureTicks); }
	public function isCuring() : bool{ return $this->cureTicks > 0; }
	public function getInteractButtonText(Player $player) : string{
		return $this->cureTicks === 0 && $this->getEffects()->has(\pocketmine\entity\effect\VanillaEffects::WEAKNESS()) && $player->getInventory()->getItemInHand()->getTypeId() === VanillaItems::GOLDEN_APPLE()->getTypeId() ? "action.interact.cure" : "";
	}
	public function onInteract(Player $player, \pocketmine\math\Vector3 $clickPos) : bool{
		$held = $player->getInventory()->getItemInHand();
		if($this->cureTicks > 0 || $held->getTypeId() !== VanillaItems::GOLDEN_APPLE()->getTypeId() || !$this->getEffects()->has(\pocketmine\entity\effect\VanillaEffects::WEAKNESS())){ return parent::onInteract($player, $clickPos); }
		if($player->hasFiniteResources()){ $held->pop(); $player->getInventory()->setItemInHand($held); }
		$this->cureTicks = mt_rand(3600, 6000);
		$this->curedBy = \WeakReference::create($player);
		$this->setPersistent();
		$this->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::STRENGTH(), $this->cureTicks, 0));
		$this->networkPropertiesDirty = true;
		$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::REMEDY));
		return true;
	}
	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if($this->cureTicks > 0 && $this->isAlive() && ($this->cureTicks -= $tickDiff) <= 0){
			$villager = new Villager(Location::fromObject($this->getPosition(), $this->getWorld(), $this->getLocation()->getYaw(), 0));
			$villager->spawnToAll();
			$doctor = $this->curedBy?->get();
			if($doctor !== null && $doctor->isOnline()){
				\pocketmine\achievement\Achievements::earn($doctor, "zombie_doctor");
			}
			$villager->getEffects()->add(new \pocketmine\entity\effect\EffectInstance(\pocketmine\entity\effect\VanillaEffects::NAUSEA(), 200, 0));
			$this->getWorld()->addSound($this->getPosition(), new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::UNFECT));
			$this->flagForDespawn();
		}
		return $update;
	}
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{ parent::syncNetworkData($properties); $properties->setGenericFlag(EntityMetadataFlags::CONVERTING, $this->cureTicks > 0); $properties->setGenericFlag(EntityMetadataFlags::VIBRATING, $this->cureTicks > 0); }
	protected const ENTITY_ID = EntityIds::ZOMBIE_VILLAGER;
	protected const DISPLAY_NAME = "Zombie Villager";
	protected const SPAWN_EGG_GETTER = "ZOMBIE_VILLAGER_SPAWN_EGG";
	protected const HEIGHT = 1.8;
	protected const WIDTH = 0.6;
}

final class VanillaMobTypes{
	/** @return list<array{class: class-string<Entity>, id: string, egg: string, name: string, getter: string}> */
	public static function additional() : array{ return [
		["class" => AgentMob::class, "id" => EntityIds::AGENT, "egg" => "agent_spawn_egg", "name" => "Agent", "getter" => "AGENT_SPAWN_EGG"],
		["class" => AllayMob::class, "id" => EntityIds::ALLAY, "egg" => "allay_spawn_egg", "name" => "Allay", "getter" => "ALLAY_SPAWN_EGG"],
		["class" => ArmadilloMob::class, "id" => EntityIds::ARMADILLO, "egg" => "armadillo_spawn_egg", "name" => "Armadillo", "getter" => "ARMADILLO_SPAWN_EGG"],
		["class" => AxolotlMob::class, "id" => EntityIds::AXOLOTL, "egg" => "axolotl_spawn_egg", "name" => "Axolotl", "getter" => "AXOLOTL_SPAWN_EGG"],
		["class" => BatMob::class, "id" => EntityIds::BAT, "egg" => "bat_spawn_egg", "name" => "Bat", "getter" => "BAT_SPAWN_EGG"],
		["class" => BeeMob::class, "id" => EntityIds::BEE, "egg" => "bee_spawn_egg", "name" => "Bee", "getter" => "BEE_SPAWN_EGG"],
		["class" => BlazeMob::class, "id" => EntityIds::BLAZE, "egg" => "blaze_spawn_egg", "name" => "Blaze", "getter" => "BLAZE_SPAWN_EGG"],
		["class" => BoggedMob::class, "id" => EntityIds::BOGGED, "egg" => "bogged_spawn_egg", "name" => "Bogged", "getter" => "BOGGED_SPAWN_EGG"],
		["class" => BreezeMob::class, "id" => EntityIds::BREEZE, "egg" => "breeze_spawn_egg", "name" => "Breeze", "getter" => "BREEZE_SPAWN_EGG"],
		["class" => CamelMob::class, "id" => EntityIds::CAMEL, "egg" => "camel_spawn_egg", "name" => "Camel", "getter" => "CAMEL_SPAWN_EGG"],
		["class" => CamelHuskMob::class, "id" => EntityIds::CAMEL_HUSK, "egg" => "camel_husk_spawn_egg", "name" => "Camel Husk", "getter" => "CAMEL_HUSK_SPAWN_EGG"],
		["class" => CatMob::class, "id" => EntityIds::CAT, "egg" => "cat_spawn_egg", "name" => "Cat", "getter" => "CAT_SPAWN_EGG"],
		["class" => CaveSpiderMob::class, "id" => EntityIds::CAVE_SPIDER, "egg" => "cave_spider_spawn_egg", "name" => "CaveSpider", "getter" => "CAVE_SPIDER_SPAWN_EGG"],
		["class" => CodMob::class, "id" => EntityIds::COD, "egg" => "cod_spawn_egg", "name" => "Cod", "getter" => "COD_SPAWN_EGG"],
		["class" => CreakingMob::class, "id" => EntityIds::CREAKING, "egg" => "creaking_spawn_egg", "name" => "Creaking", "getter" => "CREAKING_SPAWN_EGG"],
		["class" => CreeperMob::class, "id" => EntityIds::CREEPER, "egg" => "creeper_spawn_egg", "name" => "Creeper", "getter" => "CREEPER_SPAWN_EGG"],
		["class" => DolphinMob::class, "id" => EntityIds::DOLPHIN, "egg" => "dolphin_spawn_egg", "name" => "Dolphin", "getter" => "DOLPHIN_SPAWN_EGG"],
		["class" => DonkeyMob::class, "id" => EntityIds::DONKEY, "egg" => "donkey_spawn_egg", "name" => "Donkey", "getter" => "DONKEY_SPAWN_EGG"],
		["class" => DrownedMob::class, "id" => EntityIds::DROWNED, "egg" => "drowned_spawn_egg", "name" => "Drowned", "getter" => "DROWNED_SPAWN_EGG"],
		["class" => ElderGuardianMob::class, "id" => EntityIds::ELDER_GUARDIAN, "egg" => "elder_guardian_spawn_egg", "name" => "Elder Guardian", "getter" => "ELDER_GUARDIAN_SPAWN_EGG"],
		["class" => EnderDragonMob::class, "id" => EntityIds::ENDER_DRAGON, "egg" => "ender_dragon_spawn_egg", "name" => "Ender Dragon", "getter" => "ENDER_DRAGON_SPAWN_EGG"],
		["class" => EndermanMob::class, "id" => EntityIds::ENDERMAN, "egg" => "enderman_spawn_egg", "name" => "Enderman", "getter" => "ENDERMAN_SPAWN_EGG"],
		["class" => EndermiteMob::class, "id" => EntityIds::ENDERMITE, "egg" => "endermite_spawn_egg", "name" => "Endermite", "getter" => "ENDERMITE_SPAWN_EGG"],
		["class" => EvokerMob::class, "id" => EntityIds::EVOCATION_ILLAGER, "egg" => "evoker_spawn_egg", "name" => "Evoker", "getter" => "EVOKER_SPAWN_EGG"],
		["class" => FoxMob::class, "id" => EntityIds::FOX, "egg" => "fox_spawn_egg", "name" => "Fox", "getter" => "FOX_SPAWN_EGG"],
		["class" => FrogMob::class, "id" => EntityIds::FROG, "egg" => "frog_spawn_egg", "name" => "Frog", "getter" => "FROG_SPAWN_EGG"],
		["class" => FrostbiteMob::class, "id" => EntityIds::FROSTBITE, "egg" => "frostbite_spawn_egg", "name" => "Frostbite", "getter" => "FROSTBITE_SPAWN_EGG"],
		["class" => GhastMob::class, "id" => EntityIds::GHAST, "egg" => "ghast_spawn_egg", "name" => "Ghast", "getter" => "GHAST_SPAWN_EGG"],
		["class" => GlowSquidMob::class, "id" => EntityIds::GLOW_SQUID, "egg" => "glow_squid_spawn_egg", "name" => "Glow Squid", "getter" => "GLOW_SQUID_SPAWN_EGG"],
		["class" => GoatMob::class, "id" => EntityIds::GOAT, "egg" => "goat_spawn_egg", "name" => "Goat", "getter" => "GOAT_SPAWN_EGG"],
		["class" => GuardianMob::class, "id" => EntityIds::GUARDIAN, "egg" => "guardian_spawn_egg", "name" => "Guardian", "getter" => "GUARDIAN_SPAWN_EGG"],
		["class" => HappyGhastMob::class, "id" => EntityIds::HAPPY_GHAST, "egg" => "happy_ghast_spawn_egg", "name" => "Happy Ghast", "getter" => "HAPPY_GHAST_SPAWN_EGG"],
		["class" => HoglinMob::class, "id" => EntityIds::HOGLIN, "egg" => "hoglin_spawn_egg", "name" => "Hoglin", "getter" => "HOGLIN_SPAWN_EGG"],
		["class" => HorseMob::class, "id" => EntityIds::HORSE, "egg" => "horse_spawn_egg", "name" => "Horse", "getter" => "HORSE_SPAWN_EGG"],
		["class" => HuskMob::class, "id" => EntityIds::HUSK, "egg" => "husk_spawn_egg", "name" => "Husk", "getter" => "HUSK_SPAWN_EGG"],
		["class" => IronGolemMob::class, "id" => EntityIds::IRON_GOLEM, "egg" => "iron_golem_spawn_egg", "name" => "Iron Golem", "getter" => "IRON_GOLEM_SPAWN_EGG"],
		["class" => LlamaMob::class, "id" => EntityIds::LLAMA, "egg" => "llama_spawn_egg", "name" => "Llama", "getter" => "LLAMA_SPAWN_EGG"],
		["class" => MagmaCubeMob::class, "id" => EntityIds::MAGMA_CUBE, "egg" => "magma_cube_spawn_egg", "name" => "Magma Cube", "getter" => "MAGMA_CUBE_SPAWN_EGG"],
		["class" => MooshroomMob::class, "id" => EntityIds::MOOSHROOM, "egg" => "mooshroom_spawn_egg", "name" => "Mooshroom", "getter" => "MOOSHROOM_SPAWN_EGG"],
		["class" => MuleMob::class, "id" => EntityIds::MULE, "egg" => "mule_spawn_egg", "name" => "Mule", "getter" => "MULE_SPAWN_EGG"],
		["class" => NautilusMob::class, "id" => EntityIds::NAUTILUS, "egg" => "nautilus_spawn_egg", "name" => "Nautilus", "getter" => "NAUTILUS_SPAWN_EGG"],
		["class" => NpcMob::class, "id" => EntityIds::NPC, "egg" => "npc_spawn_egg", "name" => "Npc", "getter" => "NPC_SPAWN_EGG"],
		["class" => OcelotMob::class, "id" => EntityIds::OCELOT, "egg" => "ocelot_spawn_egg", "name" => "Ocelot", "getter" => "OCELOT_SPAWN_EGG"],
		["class" => PandaMob::class, "id" => EntityIds::PANDA, "egg" => "panda_spawn_egg", "name" => "Panda", "getter" => "PANDA_SPAWN_EGG"],
		["class" => ParchedMob::class, "id" => EntityIds::PARCHED, "egg" => "parched_spawn_egg", "name" => "Parched", "getter" => "PARCHED_SPAWN_EGG"],
		["class" => ParrotMob::class, "id" => EntityIds::PARROT, "egg" => "parrot_spawn_egg", "name" => "Parrot", "getter" => "PARROT_SPAWN_EGG"],
		["class" => PhantomMob::class, "id" => EntityIds::PHANTOM, "egg" => "phantom_spawn_egg", "name" => "Phantom", "getter" => "PHANTOM_SPAWN_EGG"],
		["class" => PiglinMob::class, "id" => EntityIds::PIGLIN, "egg" => "piglin_spawn_egg", "name" => "Piglin", "getter" => "PIGLIN_SPAWN_EGG"],
		["class" => PiglinBruteMob::class, "id" => EntityIds::PIGLIN_BRUTE, "egg" => "piglin_brute_spawn_egg", "name" => "Piglin Brute", "getter" => "PIGLIN_BRUTE_SPAWN_EGG"],
		["class" => PillagerMob::class, "id" => EntityIds::PILLAGER, "egg" => "pillager_spawn_egg", "name" => "Pillager", "getter" => "PILLAGER_SPAWN_EGG"],
		["class" => PolarBearMob::class, "id" => EntityIds::POLAR_BEAR, "egg" => "polar_bear_spawn_egg", "name" => "Polar Bear", "getter" => "POLAR_BEAR_SPAWN_EGG"],
		["class" => PufferfishMob::class, "id" => EntityIds::PUFFERFISH, "egg" => "pufferfish_spawn_egg", "name" => "Pufferfish", "getter" => "PUFFERFISH_SPAWN_EGG"],
		["class" => RabbitMob::class, "id" => EntityIds::RABBIT, "egg" => "rabbit_spawn_egg", "name" => "Rabbit", "getter" => "RABBIT_SPAWN_EGG"],
		["class" => RavagerMob::class, "id" => EntityIds::RAVAGER, "egg" => "ravager_spawn_egg", "name" => "Ravager", "getter" => "RAVAGER_SPAWN_EGG"],
		["class" => SalmonMob::class, "id" => EntityIds::SALMON, "egg" => "salmon_spawn_egg", "name" => "Salmon", "getter" => "SALMON_SPAWN_EGG"],
		["class" => ShulkerMob::class, "id" => EntityIds::SHULKER, "egg" => "shulker_spawn_egg", "name" => "Shulker", "getter" => "SHULKER_SPAWN_EGG"],
		["class" => SilverfishMob::class, "id" => EntityIds::SILVERFISH, "egg" => "silverfish_spawn_egg", "name" => "Silverfish", "getter" => "SILVERFISH_SPAWN_EGG"],
		["class" => SkeletonMob::class, "id" => EntityIds::SKELETON, "egg" => "skeleton_spawn_egg", "name" => "Skeleton", "getter" => "SKELETON_SPAWN_EGG"],
		["class" => SkeletonHorseMob::class, "id" => EntityIds::SKELETON_HORSE, "egg" => "skeleton_horse_spawn_egg", "name" => "Skeleton Horse", "getter" => "SKELETON_HORSE_SPAWN_EGG"],
		["class" => SlimeMob::class, "id" => EntityIds::SLIME, "egg" => "slime_spawn_egg", "name" => "Slime", "getter" => "SLIME_SPAWN_EGG"],
		["class" => SnifferMob::class, "id" => EntityIds::SNIFFER, "egg" => "sniffer_spawn_egg", "name" => "Sniffer", "getter" => "SNIFFER_SPAWN_EGG"],
		["class" => SnowGolemMob::class, "id" => EntityIds::SNOW_GOLEM, "egg" => "snow_golem_spawn_egg", "name" => "Snow Golem", "getter" => "SNOW_GOLEM_SPAWN_EGG"],
		["class" => SpiderMob::class, "id" => EntityIds::SPIDER, "egg" => "spider_spawn_egg", "name" => "Spider", "getter" => "SPIDER_SPAWN_EGG"],
		["class" => StrayMob::class, "id" => EntityIds::STRAY, "egg" => "stray_spawn_egg", "name" => "Stray", "getter" => "STRAY_SPAWN_EGG"],
		["class" => StriderMob::class, "id" => EntityIds::STRIDER, "egg" => "strider_spawn_egg", "name" => "Strider", "getter" => "STRIDER_SPAWN_EGG"],
		["class" => SulfurCubeMob::class, "id" => EntityIds::SULFUR_CUBE, "egg" => "sulfur_cube_spawn_egg", "name" => "Sulfur Cube", "getter" => "SULFUR_CUBE_SPAWN_EGG"],
		["class" => TadpoleMob::class, "id" => EntityIds::TADPOLE, "egg" => "tadpole_spawn_egg", "name" => "Tadpole", "getter" => "TADPOLE_SPAWN_EGG"],
		["class" => TraderLlamaMob::class, "id" => EntityIds::TRADER_LLAMA, "egg" => "trader_llama_spawn_egg", "name" => "Trader Llama", "getter" => "TRADER_LLAMA_SPAWN_EGG"],
		["class" => TropicalFishMob::class, "id" => EntityIds::TROPICALFISH, "egg" => "tropical_fish_spawn_egg", "name" => "Tropical Fish", "getter" => "TROPICAL_FISH_SPAWN_EGG"],
		["class" => TurtleMob::class, "id" => EntityIds::TURTLE, "egg" => "turtle_spawn_egg", "name" => "Turtle", "getter" => "TURTLE_SPAWN_EGG"],
		["class" => VexMob::class, "id" => EntityIds::VEX, "egg" => "vex_spawn_egg", "name" => "Vex", "getter" => "VEX_SPAWN_EGG"],
		["class" => VindicatorMob::class, "id" => EntityIds::VINDICATOR, "egg" => "vindicator_spawn_egg", "name" => "Vindicator", "getter" => "VINDICATOR_SPAWN_EGG"],
		["class" => WanderingTraderMob::class, "id" => EntityIds::WANDERING_TRADER, "egg" => "wandering_trader_spawn_egg", "name" => "Wandering Trader", "getter" => "WANDERING_TRADER_SPAWN_EGG"],
		["class" => WardenMob::class, "id" => EntityIds::WARDEN, "egg" => "warden_spawn_egg", "name" => "Warden", "getter" => "WARDEN_SPAWN_EGG"],
		["class" => WitchMob::class, "id" => EntityIds::WITCH, "egg" => "witch_spawn_egg", "name" => "Witch", "getter" => "WITCH_SPAWN_EGG"],
		["class" => WitherMob::class, "id" => EntityIds::WITHER, "egg" => "wither_spawn_egg", "name" => "Wither", "getter" => "WITHER_SPAWN_EGG"],
		["class" => WitherSkeletonMob::class, "id" => EntityIds::WITHER_SKELETON, "egg" => "wither_skeleton_spawn_egg", "name" => "Wither Skeleton", "getter" => "WITHER_SKELETON_SPAWN_EGG"],
		["class" => WolfMob::class, "id" => EntityIds::WOLF, "egg" => "wolf_spawn_egg", "name" => "Wolf", "getter" => "WOLF_SPAWN_EGG"],
		["class" => ZoglinMob::class, "id" => EntityIds::ZOGLIN, "egg" => "zoglin_spawn_egg", "name" => "Zoglin", "getter" => "ZOGLIN_SPAWN_EGG"],
		["class" => ZombieHorseMob::class, "id" => EntityIds::ZOMBIE_HORSE, "egg" => "zombie_horse_spawn_egg", "name" => "Zombie Horse", "getter" => "ZOMBIE_HORSE_SPAWN_EGG"],
		["class" => ZombieNautilusMob::class, "id" => EntityIds::ZOMBIE_NAUTILUS, "egg" => "zombie_nautilus_spawn_egg", "name" => "Zombie Nautilus", "getter" => "ZOMBIE_NAUTILUS_SPAWN_EGG"],
		["class" => ZombiePigmanMob::class, "id" => EntityIds::ZOMBIE_PIGMAN, "egg" => "zombie_pigman_spawn_egg", "name" => "Zombie Pigman", "getter" => "ZOMBIE_PIGMAN_SPAWN_EGG"],
		["class" => ZombieVillagerMob::class, "id" => EntityIds::ZOMBIE_VILLAGER, "egg" => "zombie_villager_spawn_egg", "name" => "Zombie Villager", "getter" => "ZOMBIE_VILLAGER_SPAWN_EGG"],
	]; }
}
