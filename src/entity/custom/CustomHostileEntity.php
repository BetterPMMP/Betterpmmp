<?php

/*
 * BetterPMMP - a custom entity on the ground that hunts or fights back (behaviour: hostile, neutral).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\GenericHostileMob;
use pocketmine\entity\Living;
use pocketmine\entity\Mob;

class CustomHostileEntity extends GenericHostileMob implements CustomEntity{
	use CustomEntityTrait;
	use CustomCombatTrait;

	protected function tickWandering(int $tickDiff) : void{
		if($this->tickRidden()){
			return;
		}
		$target = $this->findTarget($tickDiff);
		if($this->tickExploding($target, $tickDiff)){
			$this->getNavigator()->stop();
			if($target !== null){
				$this->faceTarget($target);
			}
		}elseif($target === null){
			Mob::tickWandering($tickDiff);
		}elseif($this->tickShooting($target)){
			$this->getNavigator()->stop();
			$this->faceTarget($target);
		}else{
			$this->tickMelee($target, $tickDiff);
		}
	}

	protected function tickMelee(Living $target, int $tickDiff) : void{
		$before = $this->meleeCooldown;
		parent::tickMelee($target, $tickDiff);
		if($this->meleeCooldown > $before){
			$this->finishAttack("attack", $this->type->attackInterval);
		}
	}
}
