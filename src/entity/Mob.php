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
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\world\World;
use function abs;
use function atan2;
use function ceil;
use function cos;
use function deg2rad;
use function fmod;
use function max;
use function min;
use function mt_rand;
use function rad2deg;
use function round;
use function sin;
use function spl_object_id;
use function sqrt;

/**
 * Base class for server-controlled living mobs.
 *
 * This is the first native AI layer for BetterPMMP. It provides low-cost ground
 * wandering; species-specific target, combat and navigation goals are added by
 * concrete mob classes.
 */
abstract class Mob extends Living{
	private const TAG_BETTERPMMP_NATURAL_SPAWN = "BetterPMMPNaturalSpawn";

	private int $wanderTicks = 0;
	private int $fleeTicks = 0;
	private float $fleeX = 0.0;
	private float $fleeZ = 0.0;
	private bool $naturalSpawned = false;
	private int $despawnCheckTicks = 0;
	private int $daylightCheckTicks = 0;
	private ?\pocketmine\entity\ai\Navigator $navigator = null;
	private ?Vector3 $panicFrom = null;

	protected function initEntity(CompoundTag $nbt) : void{
		$stats = \pocketmine\entity\ai\MobStats::get(static::getNetworkTypeId());
		if($stats !== null && $this->getMaxHealth() === 20){ // nobody chose another value: take the vanilla one
			$this->setMaxHealth($stats[0]);
		}
		parent::initEntity($nbt);
		$scale = \pocketmine\entity\ai\MobStats::scale(static::getNetworkTypeId());
		if($scale !== 1.0){ $this->setScale($scale); }
		$this->naturalSpawned = $nbt->getByte(self::TAG_BETTERPMMP_NATURAL_SPAWN, 0) !== 0;
		$this->look = \pocketmine\entity\property\MobVariants::load($this, $nbt);
	}

	/** @var array{int, int, int, int}|null BetterPMMP: colour and pattern, see MobVariants */
	private ?array $look = null;

	/** @return array{int, int, int, int}|null variant, mark variant, colour, second colour (-1 = not used) */
	public function getLook() : ?array{
		return $this->look;
	}

	/**
	 * @param array{int, int, int, int} $look variant, mark variant, colour, second colour (-1 = not used)
	 *
	 * @throws \InvalidArgumentException
	 */
	public function setLook(array $look) : void{
		\pocketmine\entity\property\MobVariants::checkLook($look);
		$this->look = $look;
		$this->networkPropertiesDirty = true;
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		if($this->naturalSpawned){
			$nbt->setByte(self::TAG_BETTERPMMP_NATURAL_SPAWN, 1);
		}
		\pocketmine\entity\property\MobVariants::save($this, $nbt, $this->look);
		return $nbt;
	}

	/** Marks this entity as a world-generated mob eligible for natural despawning. */
	public function markNaturalSpawned() : void{
		$this->naturalSpawned = true;
	}

	/** A tamed or named mob stays forever (vanilla persistence). */
	public function setPersistent() : void{
		$this->naturalSpawned = false;
	}

	public function isNaturalSpawned() : bool{
		return $this->naturalSpawned;
	}

	public function attack(EntityDamageEvent $source) : void{
		parent::attack($source);
		if(!$source->isCancelled() && $this->isAlive() && $source instanceof EntityDamageByEntityEvent && $this->shouldFleeFromAttacker($source)){
			$attacker = $source->getDamager();
			if($attacker !== null){
				$dx = $this->getPosition()->x - $attacker->getPosition()->x;
				$dz = $this->getPosition()->z - $attacker->getPosition()->z;
				$length = ($dx * $dx) + ($dz * $dz);
				if($length < 0.0001){
					$angle = deg2rad((float) mt_rand(0, 359));
					$dx = sin($angle);
					$dz = cos($angle);
				}else{
					$length = sqrt($length);
					$dx /= $length;
					$dz /= $length;
				}
				$this->fleeX = $dx;
				$this->fleeZ = $dz;
				$this->fleeTicks = 60;
				$this->wanderTicks = 0;
			}
		}
	}

	protected function shouldFleeFromAttacker(EntityDamageByEntityEvent $source) : bool{ return false; }

	protected function burnsInDaylight() : bool{ return false; }

	/**
	 * BetterPMMP: ticks until the mob may hit or shoot again. Separate from Living::$attackTime, which is the
	 * damage immunity after being hit - sharing it made mobs ignore weaker hits for a second after they attacked.
	 */
	protected int $meleeCooldown = 0;

	// --- BetterPMMP: animations ----------------------------------------------
	// Models and animations live in the client; it plays them when the server sets the matching flag, value or
	// event. These helpers do that, with a time limit where the animation has one.

	/** @var array<int, int> metadata flag => ticks until it is switched off */
	private array $timedFlags = [];

	/** Switches an animation flag; with $ticks it switches itself off again. */
	protected function setAnimationFlag(int $flag, bool $on, int $ticks = 0) : void{
		$this->getNetworkProperties()->setGenericFlag($flag, $on);
		unset($this->timedFlags[$flag]);
		if($on && $ticks > 0){
			$this->timedFlags[$flag] = $ticks;
		}
	}

	private function tickAnimationFlags(int $tickDiff) : void{
		foreach($this->timedFlags as $flag => $ticks){
			if($ticks <= $tickDiff){
				$this->setAnimationFlag($flag, false);
			}else{
				$this->timedFlags[$flag] = $ticks - $tickDiff;
			}
		}
	}

	/** Sends an actor event (one-time animation) to everyone who sees the mob. */
	protected function sendMobEvent(int $event, int $data = 0) : void{
		\pocketmine\network\mcpe\NetworkBroadcastUtils::broadcastPackets($this->getViewers(), [\pocketmine\network\mcpe\protocol\ActorEventPacket::create($this->getId(), $event, $data, null)]);
	}

	/** Swings the arm, bites, butts ... - whatever this mob's attack looks like. */
	protected function swingArm() : void{
		$this->sendMobEvent(\pocketmine\network\mcpe\protocol\types\ActorEvent::ARM_SWING);
	}

	/** Plays a sound of this kind of mob ({@link \pocketmine\network\mcpe\protocol\types\LevelSoundEvent}). */
	protected function playMobSound(string $sound) : void{
		$pos = $this->getPosition()->add(0, $this->getEyeHeight(), 0);
		$this->getWorld()->broadcastPacketToViewers($pos, \pocketmine\network\mcpe\protocol\LevelSoundEventPacket::create($sound, $pos, -1, static::getNetworkTypeId(), $this->isYoung(), false, $this->getId(), null));
	}

	/** Plays a sound by its resource pack name ("mob.enderdragon.growl"). */
	protected function playNamedSound(string $name, float $volume = 1.0, float $pitch = 1.0) : void{
		$pos = $this->getPosition();
		$this->getWorld()->broadcastPacketToViewers($pos, \pocketmine\network\mcpe\protocol\PlaySoundPacket::create($name, $pos->x, $pos->y, $pos->z, $volume, $pitch, 0, false, null, null));
	}

	private function isYoung() : bool{
		return $this instanceof BreedableAnimal && $this->isBaby();
	}

	/** The item this mob holds in its main hand; null = nothing is sent. */
	protected function shownHandItem() : ?\pocketmine\item\Item{ return null; }

	/** The item this mob holds in its off hand; null = nothing is sent. */
	protected function shownOffHandItem() : ?\pocketmine\item\Item{ return null; }

	/** Sends the held items again after they changed. */
	protected function broadcastHandItems() : void{
		foreach($this->getViewers() as $viewer){
			$this->sendHandItems($viewer);
		}
	}

	private function sendHandItems(\pocketmine\player\Player $player) : void{
		if(!$player->isConnected()){
			return;
		}
		$session = $player->getNetworkSession();
		foreach([\pocketmine\network\mcpe\protocol\types\inventory\ContainerIds::INVENTORY => $this->shownHandItem(), \pocketmine\network\mcpe\protocol\types\inventory\ContainerIds::OFFHAND => $this->shownOffHandItem()] as $window => $item){
			if($item !== null){
				$session->sendDataPacket(\pocketmine\network\mcpe\protocol\MobEquipmentPacket::create($this->getId(), \pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper::legacy($session->getTypeConverter()->coreItemStackToNet($item)), 0, 0, $window));
			}
		}
	}

	public function spawnTo(\pocketmine\player\Player $player) : void{
		$before = isset($this->getViewers()[spl_object_id($player)]);
		parent::spawnTo($player);
		if(!$before && isset($this->getViewers()[spl_object_id($player)])){
			$this->sendHandItems($player);
		}
	}

	// --- BetterPMMP: the head turns on its own ---------------------------------

	/** Yaw of the head when it does not look where the body points. */
	private ?float $headYaw = null;
	private float $sentHeadYaw = 0.0;
	private int $lookTicks = 0;
	private ?Entity $lookTarget = null;
	private float $lookYaw = 0.0;
	private float $lookPitch = 0.0;

	public function getHeadYaw() : float{
		return $this->headYaw ?? $this->location->yaw;
	}

	protected static function turn(float $from, float $to, float $max) : float{
		$delta = fmod($to - $from + 540.0, 360.0);
		$delta = ($delta < 0 ? $delta + 360.0 : $delta) - 180.0;
		return $from + max(-$max, min($max, $delta));
	}

	/** Turns head (and eyes) towards a point, 10 degrees per tick and at most 75 degrees away from the body. */
	protected function turnHeadTo(float $yaw, float $pitch) : void{
		$body = $this->location->yaw;
		$this->headYaw = self::turn($body, self::turn($this->getHeadYaw(), $yaw, 10.0), 75.0);
		$this->location->pitch = self::turn($this->location->pitch, $pitch, 10.0);
	}

	/** @return array{float, float} yaw and pitch from the eyes to a point */
	protected function anglesTo(Vector3 $point) : array{
		$d = $point->subtractVector($this->getEyePos());
		$flat = sqrt($d->x * $d->x + $d->z * $d->z);
		return [$flat < 0.001 ? $this->location->yaw : rad2deg(atan2(-$d->x, $d->z)), max(-60.0, min(60.0, -rad2deg(atan2($d->y, max(0.001, $flat)))))];
	}

	/** Vanilla LookAtPlayerGoal and RandomLookAroundGoal: a standing mob watches players nearby or looks around. */
	private function tickIdleLook(int $tickDiff) : void{
		$this->lookTicks -= $tickDiff;
		if($this->lookTicks <= 0){
			$this->lookTarget = null;
			if(mt_rand(1, 50) === 1){
				$closest = 64.0;
				foreach($this->getWorld()->getPlayers() as $player){
					$distance = $player->getPosition()->distanceSquared($this->location);
					if($distance < $closest && $player->isAlive() && !$player->isSpectator()){
						$closest = $distance;
						$this->lookTarget = $player;
					}
				}
				$this->lookTicks = mt_rand(40, 80);
			}
			if($this->lookTarget === null && mt_rand(1, 50) === 1){
				$this->lookTicks = mt_rand(20, 40);
				$this->lookYaw = $this->location->yaw + mt_rand(-75, 75);
				$this->lookPitch = 0.0;
			}
			if($this->lookTicks <= 0){
				if($this->headYaw === null){
					$this->lookYaw = $this->location->yaw;
				}
				$this->lookTicks = 0;
			}
		}
		if($this->lookTarget !== null){
			if($this->lookTarget->isClosed() || $this->lookTarget->getWorld() !== $this->getWorld()){
				$this->lookTarget = null;
				return;
			}
			[$this->lookYaw, $this->lookPitch] = $this->anglesTo($this->lookTarget->getEyePos());
		}elseif($this->headYaw === null){
			return;
		}
		$this->turnHeadTo($this->lookYaw, $this->lookPitch);
	}

	/** Looks straight ahead again (walking, fighting). */
	protected function resetHead() : void{
		if($this->headYaw !== null){
			$this->headYaw = null;
			$this->lookTicks = 0;
			$this->lookTarget = null;
			$this->location->pitch = 0.0;
		}
	}

	protected function updateMovement(bool $teleport = false) : void{
		parent::updateMovement($teleport);
		if(abs(self::turn(0.0, $this->getHeadYaw() - $this->sentHeadYaw, 180.0)) > 2.0){
			$this->broadcastMovement($teleport);
		}
	}

	protected function broadcastMovement(bool $teleport = false) : void{
		$this->sentHeadYaw = $this->getHeadYaw();
		\pocketmine\network\mcpe\NetworkBroadcastUtils::broadcastPackets($this->getViewers(), [\pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket::create(
			$this->getId(),
			$this->getOffsetPosition($this->location),
			$this->location->pitch,
			$this->location->yaw,
			$this->sentHeadYaw,
			$this->onGround ? \pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket::FLAG_GROUND : 0
		)]);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$this->tickAnimationFlags($tickDiff);
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if($this->meleeCooldown > 0){
			$this->meleeCooldown = max(0, $this->meleeCooldown - $tickDiff);
		}
		if($this->isAlive()){
			$this->tickLeash();
			$this->tickDaylightBurning($tickDiff);
			if($this->naturalSpawned && $this->shouldDespawnNaturally($tickDiff)){
				$this->flagForDespawn();
				return $hasUpdate;
			}
			$vehicle = \pocketmine\entity\riding\RidingManager::getVehicle($this);
			if($vehicle instanceof Mob && $vehicle->isAlive()){
				$this->tickRidingMob($vehicle, $tickDiff);
			}elseif(!(\pocketmine\entity\riding\RidingManager::getDriver($this) instanceof Mob)){
				//a mob carrying another mob (chicken jockey, skeleton horseman) is steered by its rider
				$this->tickWandering($tickDiff);
			}
		}
		return $hasUpdate;
	}

	/**
	 * BetterPMMP: a mob riding another mob (jockeys) thinks and fights as usual, but it is the mount that walks:
	 * towards the rider's target, otherwise wherever the rider wanted to go. The rider stays in the saddle.
	 */
	private function tickRidingMob(Mob $vehicle, int $tickDiff) : void{
		$this->tickWandering($tickDiff);
		$target = method_exists($this, "getCombatTarget") ? $this->getCombatTarget() : null;
		if($target !== null){
			$vehicle->getNavigator()->moveTo($target->getPosition(), $vehicle->getWalkSpeed(true), 1.0);
		}elseif(!$vehicle->getNavigator()->isMoving()){
			$vehicle->tickWandering($tickDiff);
		}
		$this->getNavigator()->stop();
		$seat = \pocketmine\entity\riding\RidingManager::seatPositionOf($this);
		if($seat !== null){
			$this->setPosition($seat);
			$this->setMotion(new \pocketmine\math\Vector3(0, 0, 0));
			$this->setRotation($vehicle->getLocation()->getYaw(), $this->getLocation()->getPitch());
		}
	}

	private function tickDaylightBurning(int $tickDiff) : void{
		if(!$this->burnsInDaylight()){
			return;
		}
		$this->daylightCheckTicks += $tickDiff;
		if($this->daylightCheckTicks < 20){
			return;
		}
		$this->daylightCheckTicks %= 20;
		$time = $this->getWorld()->getTimeOfDay();
		if(!($time < World::TIME_SUNSET || $time >= World::TIME_SUNRISE) || $this->isUnderwater() || !$this->getArmorInventory()->getHelmet()->isNull()){
			return;
		}
		$x = $this->getPosition()->getFloorX();
		$y = $this->getPosition()->getFloorY() + (int) $this->getEyeHeight();
		$z = $this->getPosition()->getFloorZ();
		if($this->getWorld()->getRealBlockSkyLightAt($x, $y, $z) >= 12){
			$this->setOnFire(8);
		}
	}

	/** BetterPMMP: mobs that must never despawn naturally (for example an enderman that carries a block). */
	protected function isPersistentMob() : bool{ return false; }

	/** BetterPMMP: kinds that stay once they were spawned, like vanilla animals. */
	protected function isPersistentKind() : bool{ return $this instanceof BreedableAnimal; }

	private function shouldDespawnNaturally(int $tickDiff) : bool{
		// vanilla: animals are persistent, only monsters, bats and fish despawn
		if($this->getNameTag() !== "" || $this->isPersistentKind() || $this->isPersistentMob()){
			return false;
		}

		$this->despawnCheckTicks += $tickDiff;
		if($this->despawnCheckTicks < 20){
			return false;
		}
		$this->despawnCheckTicks %= 20;

		$nearestDistanceSquared = 1.0e18;
		foreach($this->getWorld()->getPlayers() as $player){
			$distanceSquared = $player->getPosition()->distanceSquared($this->getPosition());
			if($distanceSquared < $nearestDistanceSquared){
				$nearestDistanceSquared = $distanceSquared;
			}
		}

		if($nearestDistanceSquared > 128 * 128){
			return true;
		}
		return $nearestDistanceSquared > 32 * 32 && mt_rand(1, 400) === 1;
	}

	/** Path following helper shared by all walking mobs. */
	public function getNavigator() : \pocketmine\entity\ai\Navigator{
		return $this->navigator ??= new \pocketmine\entity\ai\Navigator($this, max(1, (int) ceil($this->size->getHeight())), $this->canSwimInNavigation());
	}

	protected function canSwimInNavigation() : bool{ return true; }

	// --- BetterPMMP: leads ---------------------------------------------------

	private ?Entity $leashHolder = null;

	/** Animals and golems can be put on a lead; monsters, villagers and bosses cannot (vanilla). */
	public function canBeLeashed() : bool{
		return !$this instanceof GenericHostileMob && !$this instanceof Zombie && !$this instanceof Villager
			&& !$this instanceof GenericHostileFlyingMob;
	}

	public function getLeashHolder() : ?Entity{
		if($this->leashHolder !== null && ($this->leashHolder->isClosed() || $this->leashHolder->isFlaggedForDespawn())){
			$this->leashHolder = null;
			$this->networkPropertiesDirty = true;
		}
		return $this->leashHolder;
	}

	public function setLeashHolder(?Entity $holder) : void{
		$this->leashHolder = $holder;
		$this->networkPropertiesDirty = true;
		if($holder !== null){
			$this->getWorld()->addSound($this->location, new \pocketmine\world\sound\VanillaSound(\pocketmine\network\mcpe\protocol\types\LevelSoundEvent::LEAD_LEASH));
		}
	}

	/** Takes the lead off; drops it unless $dropLead is false. */
	public function unleash(bool $dropLead = true, bool $broke = false) : void{
		if($this->leashHolder === null){
			return;
		}
		$this->leashHolder = null;
		$this->networkPropertiesDirty = true;
		$this->getWorld()->addSound($this->location, new \pocketmine\world\sound\VanillaSound($broke ? \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::LEAD_BREAK : \pocketmine\network\mcpe\protocol\types\LevelSoundEvent::LEAD_UNLEASH));
		if($dropLead && ($lead = \pocketmine\item\ExtraVanillaItems::get("minecraft:lead")) !== null){
			$this->getWorld()->dropItem($this->location, $lead);
		}
	}

	/** Vanilla: the mob is pulled when more than 6 blocks away and the lead breaks at 10. */
	private function tickLeash() : void{
		$holder = $this->getLeashHolder();
		if($holder === null){
			if($this->leashHolder === null){
				return;
			}
			$this->unleash();
			return;
		}
		if($holder->getWorld() !== $this->getWorld() || ($holder instanceof Living && !$holder->isAlive())){
			$this->unleash();
			return;
		}
		$d = $holder->getPosition()->subtractVector($this->location);
		$distance = $d->length();
		if($distance > 10){
			$this->unleash(true, true);
			return;
		}
		if($distance > 6){
			$pull = ($distance - 6) * 0.08 / $distance;
			$this->setMotion($this->getMotion()->add($d->x * $pull, max(0.0, $d->y * $pull), $d->z * $pull));
		}elseif($distance > 3){
			$this->getNavigator()->moveTo($holder->getPosition(), $this->getWalkSpeed(true), 2.0);
		}
	}

	protected function onDeath() : void{
		$this->unleash();
		parent::onDeath();
	}

	protected function syncNetworkData(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		if($this->look !== null){
			[$variant, $mark, $color, $color2] = $this->look;
			$properties->setInt(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties::VARIANT, $variant);
			if($mark >= 0){
				$properties->setInt(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties::MARK_VARIANT, $mark);
			}
			if($color >= 0){
				$properties->setByte(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties::COLOR, $color);
				$properties->setByte(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties::COLOR_2, max(0, $color2));
			}
		}
		$holder = $this->leashHolder;
		$properties->setGenericFlag(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags::LEASHED, $holder !== null);
		$properties->setLong(\pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties::LEAD_HOLDER_EID, $holder !== null ? $holder->getId() : -1);
	}

	/** Vanilla speed attribute of this mob (falls back to the PocketMine attribute). */
	protected function baseSpeedAttribute() : float{
		$stats = \pocketmine\entity\ai\MobStats::get(static::getNetworkTypeId());
		return $stats !== null ? $stats[1] : $this->getMovementSpeed();
	}

	/** Ground speed in blocks per tick. */
	public function getWalkSpeed(bool $chasing = false) : float{
		$factor = $chasing ? \pocketmine\entity\ai\MobStats::CHASE_FACTOR : \pocketmine\entity\ai\MobStats::WANDER_FACTOR;
		return min(0.4, max(0.02, $this->baseSpeedAttribute() * $factor));
	}

	protected function isPanicking() : bool{
		return $this->fleeTicks > 0;
	}

	/** Runs away from a position for a while (vanilla PanicGoal / AvoidEntityGoal). */
	protected function startPanic(Vector3 $from, int $ticks = 60) : void{
		$dx = $this->getPosition()->x - $from->x;
		$dz = $this->getPosition()->z - $from->z;
		$length = sqrt($dx * $dx + $dz * $dz);
		if($length < 0.0001){
			$angle = deg2rad((float) mt_rand(0, 359));
			$dx = sin($angle);
			$dz = cos($angle);
			$length = 1.0;
		}
		$this->fleeX = $dx / $length;
		$this->fleeZ = $dz / $length;
		$this->fleeTicks = $ticks;
		$this->getNavigator()->stop();
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->fleeTicks > 0){
			$this->fleeTicks = max(0, $this->fleeTicks - $tickDiff);
			$navigator = $this->getNavigator();
			if(!$navigator->isMoving() || $this->panicFrom === null){
				// vanilla PanicGoal: run to a random spot 5-10 blocks away from the attacker at 1.25x speed
				$target = $this->findRandomStandPos(10, 4, $this->fleeX, $this->fleeZ);
				if($target !== null){
					$navigator->moveTo($target, $this->getWalkSpeed(true) * 1.25, 1.0);
					$this->panicFrom = $this->getPosition()->asVector3();
				}
			}
			if(!$navigator->tick($tickDiff)){
				$this->panicFrom = null;
				$speed = $this->getWalkSpeed(true) * 1.25;
				if($this->isOnGround() && !$this->moveGroundToward($this->fleeX, $this->fleeZ, $speed)){
					$motion = $this->getMotion();
					$this->setMotion(new Vector3($this->fleeX * $speed, max(0.18, $motion->y), $this->fleeZ * $speed));
				}
			}
			if($this->fleeTicks === 0){
				$navigator->stop();
				$this->panicFrom = null;
			}
			return;
		}

		$navigator = $this->getNavigator();
		if($navigator->isMoving()){
			$this->resetHead();
			$navigator->tick($tickDiff);
			return;
		}
		$this->tickIdleLook($tickDiff);

		// vanilla RandomStrollGoal: on average one stroll every 120 ticks
		$this->wanderTicks -= $tickDiff;
		if($this->wanderTicks > 0){
			return;
		}
		$this->wanderTicks = mt_rand(60, 180);
		$target = $this->findRandomStandPos(10, 7);
		if($target !== null){
			$navigator->moveTo($target, $this->getWalkSpeed(), 1.0);
		}
	}

	/**
	 * A random spot the mob can stand on, within $range blocks horizontally and
	 * $vertical blocks vertically. With a direction, only spots that lie in that
	 * direction are chosen (used to run away).
	 */
	protected function findRandomStandPos(int $range, int $vertical, ?float $dirX = null, ?float $dirZ = null) : ?Vector3{
		$world = $this->getWorld();
		$pos = $this->getPosition();
		$finder = new \pocketmine\entity\ai\PathFinder($world, max(1, (int) ceil($this->size->getHeight())), $this->canSwimInNavigation());
		for($attempt = 0; $attempt < 10; ++$attempt){
			$ox = mt_rand(-$range, $range);
			$oz = mt_rand(-$range, $range);
			if($dirX !== null && $dirZ !== null){
				$ox = (int) round($dirX * mt_rand((int) ($range / 2), $range)) + mt_rand(-2, 2);
				$oz = (int) round($dirZ * mt_rand((int) ($range / 2), $range)) + mt_rand(-2, 2);
			}
			$x = $pos->getFloorX() + $ox;
			$z = $pos->getFloorZ() + $oz;
			if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
				continue;
			}
			$baseY = $pos->getFloorY();
			for($dy = $vertical; $dy >= -$vertical; --$dy){
				$y = $baseY + $dy;
				$cost = $finder->standCost($x, $y, $z);
				if($cost >= 0 && $cost < 4){
					return new Vector3($x + 0.5, $y, $z + 0.5);
				}
			}
		}
		return null;
	}

	/**
	 * Applies steering for ground mobs without allowing them to walk into walls
	 * or off a ledge. A one-block obstacle is handled with a short jump.
	 */
	protected function moveGroundToward(float $directionX, float $directionZ, float $speed) : bool{
		$length = sqrt(($directionX * $directionX) + ($directionZ * $directionZ));
		if($length < 0.0001){
			return false;
		}
		$directionX /= $length;
		$directionZ /= $length;
		$world = $this->getWorld();
		$feetY = $this->getPosition()->getFloorY();
		$distance = max(0.75, min(1.1, $this->getBoundingBox()->getXLength() + 0.2));
		$directions = [
			[$directionX, $directionZ],
			[$directionX * 0.7071 - $directionZ * 0.7071, $directionX * 0.7071 + $directionZ * 0.7071],
			[$directionX * 0.7071 + $directionZ * 0.7071, -$directionX * 0.7071 + $directionZ * 0.7071],
			[-$directionZ, $directionX],
			[$directionZ, -$directionX]
		];

		foreach($directions as [$dx, $dz]){
			$sampleX = $this->getPosition()->getFloorX() + (int) round($dx * $distance);
			$sampleZ = $this->getPosition()->getFloorZ() + (int) round($dz * $distance);
			if(!$world->isChunkLoaded($sampleX >> 4, $sampleZ >> 4)){
				continue;
			}

			$floor = $world->getBlockAt($sampleX, $feetY - 1, $sampleZ);
			$feet = $world->getBlockAt($sampleX, $feetY, $sampleZ);
			$head = $world->getBlockAt($sampleX, $feetY + 1, $sampleZ);
			if(!$floor->isSolid() || $floor->getTypeId() === BlockTypeIds::WATER || $floor->getTypeId() === BlockTypeIds::LAVA || $feet->getTypeId() === BlockTypeIds::WATER || $feet->getTypeId() === BlockTypeIds::LAVA || $head->getTypeId() === BlockTypeIds::WATER || $head->getTypeId() === BlockTypeIds::LAVA){
				continue;
			}

			$jump = false;
			if($feet->isSolid()){
				if($head->isSolid() || !$this->isOnGround()){
					continue;
				}
				$jump = true;
			}

			$motion = $this->getMotion();
			$verticalMotion = $jump ? max(\pocketmine\entity\ai\Navigator::JUMP_VELOCITY, $motion->y) : $motion->y;
			$this->setMotion(new Vector3($dx * $speed, $verticalMotion, $dz * $speed));
			$this->setRotation(rad2deg(atan2(-$dx, $dz)), 0.0);
			return true;
		}

		$motion = $this->getMotion();
		$this->setMotion(new Vector3(0.0, $motion->y, 0.0));
		return false;
	}
}
