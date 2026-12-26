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

/** BetterPMMP: what an angry llama spits (1 damage). */
class LlamaSpit extends Throwable implements NeverSavedWithChunkEntity{

	public static function getNetworkTypeId() : string{ return EntityIds::LLAMA_SPIT; }

	protected function getInitialGravity() : float{ return 0.06; }

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		$owner = $this->getOwningEntity();
		$entityHit->attack($owner !== null
			? new EntityDamageByChildEntityEvent($owner, $this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, 1)
			: new EntityDamageByEntityEvent($this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, 1));
		$this->flagForDespawn();
	}
}
