<?php

/*
 * BetterPMMP - fangs summoned by evokers.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\object;

use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use function in_array;
use function intdiv;
use function max;

/** Rises after its delay, snaps shut 8 ticks later (6 magic damage) and sinks again. */
class EvocationFang extends Entity implements NeverSavedWithChunkEntity{

	private const ILLAGERS = [EntityIds::EVOCATION_ILLAGER, EntityIds::VINDICATOR, EntityIds::PILLAGER, EntityIds::VEX, EntityIds::RAVAGER, EntityIds::WITCH];
	private const LIFE_TICKS = 22;
	private const BITE_TICK = 8;

	private int $age = 0;

	public function __construct(Location $location, private ?Living $caster, private int $delay = 0){
		parent::__construct($location);
		$this->setCanSaveWithChunk(false);
	}

	public static function getNetworkTypeId() : string{ return EntityIds::EVOCATION_FANG; }

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.8, 0.5); }
	protected function getInitialDragMultiplier() : float{ return 0.0; }
	protected function getInitialGravity() : float{ return 0.0; }
	public function canBeCollidedWith() : bool{ return false; }

	public function attack(EntityDamageEvent $source) : void{
		if($source->getCause() !== EntityDamageEvent::CAUSE_VOID){
			$source->cancel();
		}
		parent::attack($source);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		parent::entityBaseTick($tickDiff);
		if($this->delay > 0){
			$this->delay -= $tickDiff;
			return true;
		}
		$before = $this->age;
		$this->age += $tickDiff;
		$this->networkPropertiesDirty = true;
		if($before === 0){
			$this->getWorld()->broadcastPacketToViewers($this->location, LevelSoundEventPacket::create(LevelSoundEvent::FANG, $this->location->asVector3(), -1, EntityIds::EVOCATION_FANG, false, false, $this->getId(), null));
		}
		if($before < self::BITE_TICK && $this->age >= self::BITE_TICK){
			$this->bite();
		}
		if($this->age >= self::LIFE_TICKS){
			$this->flagForDespawn();
		}
		return true;
	}

	private function bite() : void{
		$caster = $this->caster !== null && !$this->caster->isClosed() ? $this->caster : null;
		foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(0.2, 0, 0.2), $this) as $entity){
			if(!$entity instanceof Living || $entity === $caster || !$entity->isAlive() || in_array($entity::getNetworkTypeId(), self::ILLAGERS, true)){
				continue;
			}
			$entity->attack($caster !== null
				? new EntityDamageByEntityEvent($caster, $entity, EntityDamageEvent::CAUSE_MAGIC, 6, [], 0.0)
				: new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_MAGIC, 6));
		}
	}

	protected function onDispose() : void{
		$this->caster = null;
		parent::onDispose();
	}

	/** The client draws rising, biting and sinking from the remaining life time. */
	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::LIMITED_LIFE, max(0, self::LIFE_TICKS - intdiv($this->age, 2) * 2));
	}
}
