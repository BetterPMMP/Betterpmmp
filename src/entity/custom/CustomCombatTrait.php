<?php

/*
 * BetterPMMP - how custom entities fight: targets, shooting, exploding, effects on hit.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\ai\MobBehaviours;
use pocketmine\entity\ai\MobStats;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\StringToEffectParser;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\projectile\Fireball;
use pocketmine\entity\projectile\LlamaSpit;
use pocketmine\entity\projectile\Projectile;
use pocketmine\entity\projectile\SmallFireball;
use pocketmine\entity\projectile\Snowball;
use pocketmine\entity\projectile\WitherSkull;
use pocketmine\event\entity\EntityPreExplodeEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use pocketmine\world\Explosion;
use pocketmine\world\Position;
use function in_array;
use function max;
use function mt_getrandmax;
use function mt_rand;
use function sqrt;

/** For classes whose parent uses {@link \pocketmine\entity\ai\CombatAI}. */
trait CustomCombatTrait{
	private int $fuseTicks = -1;

	protected function followRange() : float{
		return $this->type->followRange;
	}

	protected function meleeDamage() : float{
		return MobStats::scaleDamage($this->type->damage, $this->getWorld()->getDifficulty());
	}

	/** Only fights what attacked it. */
	protected function isNeutralMob() : bool{
		return !$this->type->huntsPlayers();
	}

	protected function findCombatTarget() : ?Living{
		$found = parent::findCombatTarget();
		if($found !== null || !$this->type->isHostile() || $this->type->targets === ["player"]){
			return $found;
		}
		$prey = MobBehaviours::nearest($this, $this->followRange(), fn(Entity $entity) : bool =>
			$entity instanceof Living && !$entity instanceof Player &&
			in_array($entity instanceof CustomEntity ? $entity->getIdentifier() : $entity::getNetworkTypeId(), $this->type->targets, true) &&
			$this->isValidCombatTarget($entity, false) && $this->canSeeEntity($entity));
		return $prey instanceof Living ? $prey : null;
	}

	protected function onMeleeHit(Living $target) : void{
		foreach($this->type->hitEffects as $name => [$ticks, $level, $chance]){
			$effect = StringToEffectParser::getInstance()->parse($name);
			if($effect !== null && mt_rand() / mt_getrandmax() <= $chance){
				$target->getEffects()->add(new EffectInstance($effect, $ticks, $level - 1));
			}
		}
		if($this->type->igniteSeconds > 0){
			$target->setOnFire($this->type->igniteSeconds);
		}
	}

	/** After every attack, whether it hit or not. */
	private function finishAttack(string $event, int $interval) : void{
		$this->meleeCooldown = $interval;
		$this->playAnimation($event === "shoot" && !isset($this->type->animations["shoot"]) ? "attack" : $event);
		$this->playSound($event);
	}

	/**
	 * Lights the fuse next to the target and explodes when it burned down; true = it stands still for that.
	 */
	private function tickExploding(?Living $target, int $tickDiff) : bool{
		$explode = $this->type->explode;
		if($explode === null){
			return false;
		}
		$distance = $target !== null && $this->canSeeEntity($target) ? $target->getPosition()->distanceSquared($this->getPosition()) : PHP_INT_MAX;
		if($distance > ($this->fuseTicks < 0 ? 9 : 49)){
			$this->setFuse(-1);
			return false;
		}
		if($this->fuseTicks < 0){
			$this->playNamedSound("random.fuse");
			$this->playAnimation("explode");
		}
		$this->setFuse(max(0, $this->fuseTicks) + $tickDiff);
		if($this->fuseTicks >= $explode["fuse"]){
			$this->explode($explode["power"], $explode["fire"], $explode["blocks"]);
		}
		return true;
	}

	private function setFuse(int $ticks) : void{
		if($ticks === $this->fuseTicks){
			return;
		}
		$this->fuseTicks = $ticks;
		$this->getNetworkProperties()->setGenericFlag(EntityMetadataFlags::IGNITED, $ticks >= 0);
		$this->getNetworkProperties()->setInt(EntityMetadataProperties::FUSE_LENGTH, $ticks < 0 ? 0 : max(0, ($this->type->explode["fuse"] ?? 0) - $ticks));
	}

	private function explode(float $power, bool $fire, bool $blocks) : void{
		$event = new EntityPreExplodeEvent($this, $power, $fire ? 1 / 3 : 0.0);
		$event->setBlockBreaking($blocks && $event->isBlockBreaking());
		$event->call();
		if($event->isCancelled()){
			$this->setFuse(-1);
			return;
		}
		$this->flagForDespawn();
		$explosion = new Explosion(Position::fromObject($this->getPosition()->add(0, $this->getSize()->getHeight() / 2, 0), $this->getWorld()), $event->getRadius(), $this, $event->getFireChance());
		if($event->isBlockBreaking()){
			$explosion->explodeA();
		}
		$explosion->explodeB();
	}

	/** Shoots when the target is in sight and in range; false = it has to come closer. */
	private function tickShooting(Living $target) : bool{
		$ranged = $this->type->ranged;
		if($ranged === null){
			return false;
		}
		$distance = $target->getPosition()->distanceSquared($this->getPosition());
		if($distance > $ranged["range"] ** 2 || ($distance < 9 && $this->meleeDamage() > 0) || !$this->canSeeEntity($target)){
			return false;
		}
		if($this->meleeCooldown <= 0){
			$this->shoot($target);
			$this->finishAttack("shoot", $ranged["interval"]);
		}
		return true;
	}

	/** Fires the projectile of the settings at the target. */
	protected function shoot(Living $target) : void{
		$ranged = $this->type->ranged;
		if($ranged === null){
			return;
		}
		$aim = $target->getPosition()->add(0, $target->getSize()->getHeight() / 2, 0)->subtractVector($this->getEyePos());
		if(in_array($ranged["projectile"], ["arrow", "snowball", "llama_spit"], true)){
			$aim = $aim->add(0, sqrt($aim->x ** 2 + $aim->z ** 2) * 0.32 / $ranged["speed"], 0); //they fall on the way
		}
		if($aim->lengthSquared() < 0.0001){
			return;
		}
		$aim = $aim->normalize();
		$origin = $this->getEyePos()->addVector($aim->multiply($this->getSize()->getWidth() / 2 + 0.3));
		$projectile = $this->createProjectile($ranged["projectile"], Location::fromObject($origin, $this->getWorld(), $this->getLocation()->yaw, $this->getLocation()->pitch));
		if($ranged["damage"] !== null){
			//arrows multiply their damage by their speed
			$projectile->setBaseDamage($projectile instanceof Arrow ? $ranged["damage"] / $ranged["speed"] : $ranged["damage"]);
		}
		$projectile->setMotion($aim->multiply($ranged["speed"]));
		$projectile->spawnToAll();
	}

	private function createProjectile(string $name, Location $location) : Projectile{
		return match($name){
			"snowball" => new Snowball($location, $this),
			"fireball" => new Fireball($location, $this),
			"small_fireball" => new SmallFireball($location, $this),
			"wither_skull" => new WitherSkull($location, $this),
			"llama_spit" => new LlamaSpit($location, $this),
			default => new Arrow($location, $this, false),
		};
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		return parent::onInteract($player, $clickPos) || $this->tryMount($player);
	}
}
