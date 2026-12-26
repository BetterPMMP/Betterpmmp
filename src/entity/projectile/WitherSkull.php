<?php

/*
 * BetterPMMP - skulls shot by the wither.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\math\RayTraceResult;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\world\Explosion;
use pocketmine\world\Position;
use pocketmine\world\World;

/** Black wither skull: 8 damage, Wither II and a small explosion; a kill heals the wither by 5. */
class WitherSkull extends Fireball{

	protected bool $large = false;

	public static function getNetworkTypeId() : string{ return EntityIds::WITHER_SKULL; }

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		$owner = $this->getOwningEntity();
		$event = $owner !== null
			? new EntityDamageByChildEntityEvent($owner, $this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, 8)
			: new EntityDamageByEntityEvent($this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, 8);
		$entityHit->attack($event);
		if($event->isCancelled() || !$entityHit instanceof Living){
			return;
		}
		if(!$entityHit->isAlive()){
			if($owner instanceof Living && $owner->isAlive()){
				$owner->heal(new EntityRegainHealthEvent($owner, 5, EntityRegainHealthEvent::CAUSE_REGEN));
			}
			return;
		}
		$seconds = match($this->getWorld()->getDifficulty()){
			World::DIFFICULTY_NORMAL => 10,
			World::DIFFICULTY_HARD => 40,
			default => 0,
		};
		if($seconds > 0){
			$entityHit->getEffects()->add(new EffectInstance(VanillaEffects::WITHER(), $seconds * 20, 1));
		}
	}

	protected function onHit(ProjectileHitEvent $event) : void{
		$explosion = new Explosion(Position::fromObject($event->getRayTraceResult()->getHitVector(), $this->getWorld()), 1.0, $this);
		$explosion->explodeA();
		$explosion->explodeB();
		$this->flagForDespawn();
	}
}
