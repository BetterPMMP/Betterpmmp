<?php

/*
 * BetterPMMP - the events of the game's mobs for /event
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity;

use pocketmine\block\utils\DyeColor;
use pocketmine\entity\ai\MobBehaviours;
use pocketmine\entity\object\EndCrystal;
use pocketmine\entity\object\TntMinecartEntity;
use pocketmine\event\entity\EntityTriggerEvent;
use pocketmine\player\Player;
use function method_exists;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;

/**
 * In the game the behavior pack says what an event does to a mob. The mobs here are classes, so the events that change
 * something visible are written down: growing up, changing into another mob, charging and lighting creepers, wool ...
 */
final class EntityEvents{

	/** Triggers an event; false if nobody knows it or it does nothing for this entity. */
	public static function trigger(Entity $entity, string $name) : bool{
		if($entity->isClosed() || $entity->isFlaggedForDespawn()){
			return false;
		}
		$event = new EntityTriggerEvent($entity, $name);
		$event->call();
		if($event->isCancelled()){
			return false;
		}
		return $event->isHandled() || (!$entity instanceof Player && self::run($entity, strtolower($name)));
	}

	private static function run(Entity $entity, string $name) : bool{
		if(str_starts_with($name, "minecraft:")){
			$name = substr($name, 10);
		}
		if($entity instanceof Sheep && str_starts_with($name, "turn_")){
			$wanted = $name === "turn_silver" ? "LIGHT_GRAY" : strtoupper(substr($name, 5));
			foreach(DyeColor::cases() as $color){
				if($color->name === $wanted){
					$entity->setColor($color);
					return true;
				}
			}
			return false;
		}
		return match($name){
			"ageable_grow_up", "grow_up", "as_adult", "spawn_adult" => self::age($entity, false),
			"ageable_set_baby", "as_baby", "spawn_baby", "entity_born" => self::age($entity, true),
			"become_charged" => $entity instanceof GenericCreeperMob && !$entity->isPowered() && self::done($entity->setPowered(...)),
			"start_exploding" => $entity instanceof GenericCreeperMob && self::done($entity->startFuse(...)),
			"start_exploding_forced" => $entity instanceof GenericCreeperMob && self::done($entity->ignite(...)),
			"stop_exploding" => $entity instanceof GenericCreeperMob && self::done($entity->stopFuse(...)),
			"on_prime", "on_instant_prime" => $entity instanceof TntMinecartEntity && self::done($entity->ignite(...)),
			"crystal_explode" => $entity instanceof EndCrystal && self::done(static function() use ($entity) : void{
				$entity->flagForDespawn();
				$entity->explode();
			}),
			"become_statue" => $entity instanceof CopperGolem && $entity->becomeStatue(),
			"promote_to_illager_captain", "promote_to_patrol_captain" => ($entity instanceof PillagerMob || $entity instanceof VindicatorMob) && self::done($entity->setCaptain(...)),
			"start_despawn" => $entity instanceof WanderingTraderMob && self::done($entity->flagForDespawn(...)),
			"remove_persistence" => $entity instanceof Mob && self::done($entity->markNaturalSpawned(...)),
			"become_cow" => $entity instanceof MooshroomMob && self::change($entity, Cow::class),
			"become_witch" => $entity instanceof Villager && self::change($entity, WitchMob::class),
			"become_zombie", "become_zombie_event", "start_zombification_event" => match(true){
				$entity instanceof Villager => self::change($entity, ZombieVillagerMob::class),
				$entity instanceof Pig => self::change($entity, ZombiePigmanMob::class),
				$entity instanceof PiglinMob, $entity instanceof PiglinBruteMob => self::change($entity, ZombiePigmanMob::class),
				$entity instanceof HoglinMob => self::change($entity, ZoglinMob::class),
				default => false,
			},
			"villager_converted" => $entity instanceof ZombieVillagerMob && self::change($entity, Villager::class),
			"convert_to_drowned" => $entity instanceof Zombie && self::change($entity, DrownedMob::class),
			"convert_to_zombie" => $entity instanceof HuskMob && self::change($entity, Zombie::class),
			"become_stray_event" => $entity instanceof SkeletonMob && self::change($entity, StrayMob::class),
			default => false,
		};
	}

	/** @phpstan-param \Closure() : mixed $what */
	private static function done(\Closure $what) : bool{
		$what();
		return true;
	}

	private static function age(Entity $entity, bool $baby) : bool{
		if(!method_exists($entity, "setBaby") || !method_exists($entity, "isBaby") || $entity->isBaby() === $baby){
			return false;
		}
		$entity->setBaby($baby);
		return true;
	}

	/** @phpstan-param class-string<Living> $class */
	private static function change(Living $entity, string $class) : bool{
		return MobBehaviours::transform($entity, $class) !== null;
	}
}
