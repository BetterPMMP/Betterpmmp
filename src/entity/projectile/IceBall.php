<?php

/*
 * BetterPMMP - ice balls thrown by frostbites.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\entity\Entity;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\RayTraceResult;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

class IceBall extends Throwable implements NeverSavedWithChunkEntity{

	/** the snowy hit itself hurts little, the push counts */
	private const DAMAGE = 1;

	public static function getNetworkTypeId() : string{ return EntityIds::ICE_BALL; }

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		$owner = $this->getOwningEntity();
		$entityHit->attack($owner !== null
			? new EntityDamageByChildEntityEvent($owner, $this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, self::DAMAGE)
			: new EntityDamageByEntityEvent($this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, self::DAMAGE));
		$this->flagForDespawn();
	}
}
