<?php

/*
 * BetterPMMP - what all custom entities share: values from the settings, network id, sounds, riding, boss bar.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\Attribute;
use pocketmine\entity\BossBarTracker;
use pocketmine\entity\BreedableAnimal;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Location;
use pocketmine\entity\riding\RideableTrait;
use pocketmine\entity\riding\RidingManager;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AnimateEntityPacket;
use pocketmine\network\mcpe\protocol\types\entity\Attribute as NetworkAttribute;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\player\Player;
use function array_map;
use function array_rand;
use function array_values;
use function cos;
use function count;
use function deg2rad;
use function in_array;
use function max;
use function min;
use function mt_getrandmax;
use function mt_rand;
use function sin;

trait CustomEntityTrait{
	use RideableTrait;

	private CustomEntityType $type;
	private int $variant = 0;
	private ?BossBarTracker $bossBar = null;
	private int $bossBarTicks = 0;
	private int $ambientSoundTicks = 0;

	final public function __construct(Location $location, ?CompoundTag $nbt, CustomEntityType $type){
		$this->type = $type; //needed by getInitialSizeInfo() during the parent constructor
		parent::__construct($location, $nbt);
	}

	public function getCustomType() : CustomEntityType{
		return $this->type;
	}

	public function getIdentifier() : string{
		return $this->type->identifier;
	}

	public function getName() : string{
		return $this->type->name;
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo($this->type->height, $this->type->width);
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth($this->type->health);
		//new entities start with full health, saved ones keep theirs (at most the maximum)
		$this->setHealth($nbt->getTag("Health") === null ? $this->type->health : min($this->getHealth(), $this->type->health));
		$this->setMovementSpeed($this->type->speed);
		$this->knockbackResistanceAttr->setValue($this->type->knockbackResistance);
		$this->applyScale();
		$this->variant = min(count($this->type->textures) - 1, max(0, $nbt->getInt("BetterPMMPVariant", mt_rand(0, count($this->type->textures) - 1))));
		$this->ambientSoundTicks = mt_rand(100, 300);
		if(($bar = $this->type->bossBar) !== null){
			$this->bossBar = new BossBarTracker($this, $bar["title"], $bar["color"], $bar["overlay"], $bar["range"]);
		}
	}

	public function saveNBT() : CompoundTag{
		//all custom entities share a class, the id comes from the type
		return parent::saveNBT()
			->setString("identifier", $this->type->identifier)
			->setInt("BetterPMMPVariant", $this->variant);
	}

	private function applyScale() : void{
		$this->setScale($this->type->scale * ($this instanceof BreedableAnimal && $this->isBaby() ? 0.5 : 1.0));
	}

	public function getVariant() : int{
		return $this->variant;
	}

	public function setVariant(int $variant) : void{
		if($variant < 0 || $variant >= count($this->type->textures)){
			throw new \InvalidArgumentException("$variant is not a variant of " . $this->type->identifier);
		}
		$this->variant = $variant;
		$this->networkPropertiesDirty = true;
	}

	protected function baseSpeedAttribute() : float{
		return $this->type->speed;
	}

	protected function burnsInDaylight() : bool{
		return $this->type->burnsInDaylight;
	}

	public function isFireProof() : bool{
		return $this->type->fireproof;
	}

	protected function shownHandItem() : ?Item{
		return $this->type->holds !== null ? StringToItemParser::getInstance()->parse($this->type->holds) : null;
	}

	public function attack(EntityDamageEvent $source) : void{
		if(in_array($source->getCause(), $this->type->immuneTo, true)){
			$source->cancel();
		}
		parent::attack($source);
		if(!$source->isCancelled() && $this->isAlive()){
			$this->playSound("hurt");
			$this->playAnimation("hurt");
		}
	}

	protected function onDeath() : void{
		$this->playSound("death");
		$this->playAnimation("death");
		$this->bossBar?->hideAll();
		parent::onDeath();
	}

	public function getDrops() : array{
		if($this instanceof BreedableAnimal && $this->isBaby()){
			return [];
		}
		$drops = [];
		foreach($this->type->drops as [$name, $min, $max, $chance]){
			$item = StringToItemParser::getInstance()->parse($name);
			$count = mt_rand($min, $max);
			if($item !== null && $count > 0 && mt_rand() / mt_getrandmax() <= $chance){
				$drops[] = $item->setCount($count);
			}
		}
		return $drops;
	}

	public function getPickedItem() : ?Item{
		return $this->type->spawnEgg !== null ? StringToItemParser::getInstance()->parse(CustomEntities::spawnEggId($this->type->identifier)) : null;
	}

	public function getXpDropAmount() : int{
		return $this instanceof BreedableAnimal && $this->isBaby() ? 0 : $this->type->experience;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if($this->isAlive()){
			if(($this->ambientSoundTicks -= $tickDiff) <= 0){
				$this->ambientSoundTicks = mt_rand(100, 300);
				$this->playSound("ambient");
			}
			if($this->bossBar !== null && ($this->bossBarTicks += $tickDiff) >= 10){
				$this->bossBarTicks = 0;
				$this->bossBar->sync();
			}
		}
		return $hasUpdate;
	}

	protected function onDispose() : void{
		$this->bossBar?->hideAll();
		RidingManager::ejectAll($this); //RideableTrait's part, replaced by this method
		parent::onDispose();
	}

	public function playAnimation(string $name) : void{
		$animation = $this->type->animations[$name] ?? (in_array($name, $this->type->animations, true) ? $name : null);
		if($animation !== null && $this->getViewers() !== []){
			NetworkBroadcastUtils::broadcastPackets($this->getViewers(), [AnimateEntityPacket::create($animation, "", "", 0, "", 0.1, [$this->getId()])]);
		}
	}

	public function playSound(string $event) : void{
		$sounds = $this->type->sounds[$event] ?? [];
		if($sounds !== []){
			$this->playNamedSound($sounds[array_rand($sounds)], 1.0, $this instanceof BreedableAnimal && $this->isBaby() ? 1.5 : mt_rand(90, 110) / 100);
		}
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::VARIANT, $this->variant);
		if($this->type->seats !== []){
			$properties->setGenericFlag(EntityMetadataFlags::WASD_CONTROLLED, $this->isControlledByDriver());
		}
	}

	protected function sendSpawnPacket(Player $player) : void{
		$player->getNetworkSession()->sendDataPacket(AddActorPacket::create(
			$this->getId(),
			$this->getId(),
			$this->type->identifier,
			$this->getOffsetPosition($this->location->asVector3()),
			$this->getMotion(),
			$this->location->pitch,
			$this->location->yaw,
			$this->location->yaw,
			$this->location->yaw,
			array_map(fn(Attribute $attr) => new NetworkAttribute($attr->getId(), $attr->getMinValue(), $attr->getMaxValue(), $attr->getValue()), array_values($this->attributeMap->getAll())),
			$this->getAllNetworkData(),
			new PropertySyncData([], []),
			[],
			null
		));
	}

	// --- riding ("ride" in the settings) ----------------------------------------

	public function getMaxRiders() : int{
		return count($this->type->seats);
	}

	public function getSeatPosition(int $seat) : Vector3{
		[$x, $y, $z] = $this->type->seats[$seat] ?? [0.0, 0.0, 0.0];
		//the position of a rider is measured at its eyes, 1.22 above the seat
		return new Vector3($x * $this->type->scale, $y * $this->type->scale + 1.22, $z * $this->type->scale);
	}

	/** Whether this player may ride or steer it; tamable ones only carry their owner. */
	protected function acceptsRider(Player $player) : bool{
		return true;
	}

	public function isControlledByDriver() : bool{
		$driver = RidingManager::getDriver($this);
		return $this->type->steerable && $driver instanceof Player && $this->acceptsRider($driver);
	}

	protected function tryMount(Player $player) : bool{
		return $this->type->seats !== [] && $this->isAlive() && !$player->isSneaking() && !($this instanceof BreedableAnimal && $this->isBaby())
			&& RidingManager::getVehicle($player) !== $this && $this->acceptsRider($player) && RidingManager::mount($player, $this);
	}

	/** Movement while somebody sits on it; false = nobody steers, it goes its own way. */
	protected function tickRidden() : bool{
		$driver = RidingManager::getDriver($this);
		if(!$driver instanceof Player || !$this->isControlledByDriver()){
			return false;
		}
		$this->getNavigator()->stop();
		if($this->isClientDriven()){
			return true;
		}
		$yaw = deg2rad($this->driverYaw);
		$speed = $this->getWalkSpeed(true) * 1.5;
		$x = (-sin($yaw) * $this->driverForward + cos($yaw) * $this->driverStrafe) * $speed;
		$z = (cos($yaw) * $this->driverForward + sin($yaw) * $this->driverStrafe) * $speed;
		$this->moveRidden($driver, $x, $z);
		return true;
	}

	protected function moveRidden(Player $driver, float $x, float $z) : void{
		$this->setMotion(new Vector3($x, $this->driverJumping && $this->isOnGround() ? 0.6 : $this->getMotion()->y, $z));
		$this->setRotation($this->driverYaw, 0.0);
	}
}
