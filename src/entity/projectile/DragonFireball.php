<?php

/*
 * BetterPMMP - ice balls thrown by frostbites.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\AreaEffectCloud;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\ParticleIds;
use pocketmine\world\particle\HugeExplodeSeedParticle;
use pocketmine\world\sound\ExplodeSound;
use pocketmine\world\World;

/** BetterPMMP: the ender dragon's fireball does no damage itself, it leaves a big cloud of dragon's breath. */
class DragonFireball extends Fireball{

	protected bool $large = false;

	public static function getNetworkTypeId() : string{ return EntityIds::DRAGON_FIREBALL; }

	/** A cloud of dragon's breath: harms everyone in it once a second, except its owner. */
	public static function breath(World $world, Vector3 $at, float $radius, int $duration, ?Entity $owner) : AreaEffectCloud{
		$cloud = new AreaEffectCloud(Location::fromObject($at, $world));
		$cloud->getEffects()->add(new EffectInstance(VanillaEffects::INSTANT_DAMAGE(), 1, 0));
		$cloud->setParticle(ParticleIds::DRAGONS_BREATH);
		$cloud->setRadius($radius);
		$cloud->setRadiusChangePerTick(0.0);
		$cloud->setRadiusChangeOnUse(0.0);
		$cloud->setReapplicationDelay(20);
		$cloud->setMaxAge($duration);
		if($owner !== null){
			$cloud->setOwningEntity($owner);
		}
		return $cloud;
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		//only the breath hurts
	}

	protected function onHit(ProjectileHitEvent $event) : void{
		$at = $event->getRayTraceResult()->getHitVector();
		$world = $this->getWorld();
		$world->addParticle($at, new HugeExplodeSeedParticle());
		$world->addSound($at, new ExplodeSound());
		self::breath($world, $at, 6.0, 120, $this->getOwningEntity())->spawnToAll();
		$this->flagForDespawn();
	}
}
