<?php

/*
 * BetterPMMP - a custom entity that flies or swims (movement: fly, swim), with every behaviour.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\ai\MobBehaviours;
use pocketmine\entity\ai\MobStats;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\player\Player;
use function deg2rad;
use function max;
use function min;
use function sin;

class CustomFreeEntity extends FreeMotionFighter implements CustomEntity{
	use CustomEntityTrait {
		attack as private attackCustomEntity;
	}
	use CustomCombatTrait;

	protected function swims() : bool{
		return $this->type->movement === CustomEntityType::SWIM;
	}

	protected function cruiseSpeed() : float{
		return $this->getWalkSpeed();
	}

	public function canBreathe() : bool{
		return $this->swims() ? $this->isUnderwater() : parent::canBreathe();
	}

	public function attack(EntityDamageEvent $source) : void{
		$this->attackCustomEntity($source);
		if($this->isAlive()){
			if($this->type->fights()){
				$this->onCombatHurt($source);
			}else{
				$this->fleeFromAttacker($source);
			}
		}
	}

	protected function tickWandering(int $tickDiff) : void{
		if($this->tickRidden()){
			return;
		}
		$target = $this->type->fights() ? $this->updateCombatTarget($tickDiff) : null;
		if($this->tickExploding($target, $tickDiff)){
			$this->hover();
		}elseif($target === null){
			parent::tickWandering($tickDiff);
		}else{
			$this->tickFight($target);
		}
		if($this->swims()){
			$this->constrainToWater();
		}
	}

	private function tickFight(Living $target) : void{
		$shooting = $this->tickShooting($target);
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() / 2, 0);
		if($shooting){
			$position = $this->getPosition();
			if(!$this->swims() && $position->y < $target->getPosition()->y + 3){
				//shoots from above, like a blaze
				$this->steer(0.0, $this->getWalkSpeed(true) / 2, 0.0, 0.2, 0.0);
			}else{
				$this->hover();
			}
			$this->faceEntity($target);
			return;
		}
		$distance = MobBehaviours::flyToward($this, $aim, $this->getWalkSpeed(true));
		$this->faceEntity($target);
		$damage = $this->meleeDamage();
		if($damage > 0 && $this->meleeCooldown <= 0 && $distance ** 2 <= MobStats::reachSq($this->getSize()->getWidth(), $target->getSize()->getWidth())){
			$this->swingArm();
			if(MobBehaviours::hit($this, $target, $damage)){
				$this->onMeleeHit($target);
			}
			$this->finishAttack("attack", $this->type->attackInterval);
		}
	}

	/** The rider's view decides whether it climbs or dives, jumping lifts it. */
	protected function moveRidden(Player $driver, float $x, float $z) : void{
		$speed = $this->getWalkSpeed(true) * 1.5;
		$y = $this->driverJumping ? $speed : -sin(deg2rad($driver->getLocation()->getPitch())) * $this->driverForward * $speed;
		$this->steer($x, max(-$speed, min($speed, $y)), $z, 0.3, 0.0);
		$this->setRotation($this->driverYaw, 0.0);
		if($this->swims()){
			$this->constrainToWater();
		}
	}
}
