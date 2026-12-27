<?php

/*
 * BetterPMMP - copper that ages in the open world.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\VanillaCopperChest;
use pocketmine\event\block\BlockFormEvent;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function abs;
use function mt_getrandmax;
use function mt_rand;

/**
 * Vanilla oxidation: a random tick lets unwaxed copper try to age. Less oxidised copper within 4 blocks stops it,
 * more oxidised copper speeds it up and equally old copper slows it down.
 */
final class CopperWeathering{

	private const RANGE = 4;
	private const TRY_CHANCE = 0.05688889;

	private function __construct(){
		//NOOP
	}

	private static function random() : float{
		return mt_rand() / mt_getrandmax();
	}

	/** How old a block is (0 - 3), null when it does not age at all (no copper, or waxed). */
	public static function ageOf(Block $block) : ?int{
		return ($block instanceof CopperMaterial || $block instanceof VanillaCopperChest) && !$block->isWaxed() ? $block->getOxidation()->value : null;
	}

	/** Random tick of an unwaxed copper block. */
	public static function tick(Block $block) : void{
		if(self::random() < self::TRY_CHANCE && self::mayAge($block)){
			self::age($block);
		}
	}

	private static function mayAge(Block $block) : bool{
		$age = self::ageOf($block);
		if($age === null || $age >= CopperOxidation::OXIDIZED->value){
			return false;
		}
		$pos = $block->getPosition();
		$world = $pos->getWorld();
		$same = 0;
		$older = 0;
		for($dx = -self::RANGE; $dx <= self::RANGE; ++$dx){
			for($dz = -(self::RANGE - abs($dx)); $dz <= self::RANGE - abs($dx); ++$dz){
				$x = $pos->getFloorX() + $dx;
				$z = $pos->getFloorZ() + $dz;
				if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
					continue;
				}
				$height = self::RANGE - abs($dx) - abs($dz);
				for($dy = -$height; $dy <= $height; ++$dy){
					$y = $pos->getFloorY() + $dy;
					if(($dx === 0 && $dy === 0 && $dz === 0) || !$world->isInWorld($x, $y, $z)){
						continue;
					}
					$other = self::ageOf($world->getBlockAt($x, $y, $z, addToCache: false));
					if($other === null){
						continue;
					}
					if($other < $age){
						return false;
					}
					$other > $age ? ++$older : ++$same;
				}
			}
		}
		$chance = ($older + 1) / ($older + $same + 1);
		return self::random() < $chance * $chance * ($age === 0 ? 0.75 : 1.0);
	}

	/** Ages a block by one stage. False when it is fully oxidised or a plugin said no. */
	public static function age(Block $block) : bool{
		if(!$block instanceof CopperMaterial && !$block instanceof VanillaCopperChest){
			return false;
		}
		$next = $block->getOxidation()->getNext();
		if($next === null){
			return false;
		}
		$new = (clone $block)->setOxidation($next);
		$ev = new BlockFormEvent($block, $new, $block);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		self::replace($block, $ev->getNewState());
		return true;
	}

	/** Puts the new state in place; doors and double chests change both halves. */
	public static function replace(Block $old, Block $new) : void{
		$pos = $old->getPosition();
		$world = $pos->getWorld();
		$other = null;
		if($old instanceof \pocketmine\block\CopperDoor){
			$other = $old->getSide($old->isTop() ? \pocketmine\math\Facing::DOWN : \pocketmine\math\Facing::UP);
		}elseif($old instanceof VanillaCopperChest){
			$tile = $world->getTile($pos);
			$pair = $tile instanceof \pocketmine\block\tile\Chest ? $tile->getPair() : null;
			$other = $pair !== null ? $world->getBlock($pair->getPosition()) : null;
		}
		$world->setBlock($pos, $new);
		if($other !== null && $other::class === $old::class && ($new instanceof CopperMaterial || $new instanceof VanillaCopperChest) && ($other instanceof CopperMaterial || $other instanceof VanillaCopperChest)){
			$world->setBlock($other->getPosition(), (clone $other)->setOxidation($new->getOxidation())->setWaxed($new->isWaxed()));
		}
	}

	/** Lightning makes the copper it hits new again and scrapes some of the copper around it. */
	public static function onLightning(World $world, Vector3 $at) : void{
		$hit = $world->getBlock($at);
		if($hit instanceof \pocketmine\block\LightningRod){
			$hit = $hit->getSide(\pocketmine\math\Facing::opposite($hit->getFacing()));
		}
		if(self::ageOf($hit) === null || (!$hit instanceof CopperMaterial && !$hit instanceof VanillaCopperChest)){
			return;
		}
		if($hit->getOxidation() !== CopperOxidation::NONE){
			self::replace($hit, (clone $hit)->setOxidation(CopperOxidation::NONE));
		}
		for($walk = mt_rand(3, 5); $walk > 0; --$walk){
			$pos = $hit->getPosition()->asVector3();
			for($step = mt_rand(1, 8); $step > 0; --$step){
				$found = null;
				for($try = 0; $try < 10 && $found === null; ++$try){
					$next = $pos->add(mt_rand(-1, 1), mt_rand(-1, 1), mt_rand(-1, 1));
					if($world->isInWorld($next->getFloorX(), $next->getFloorY(), $next->getFloorZ()) && $world->isInLoadedTerrain($next) && self::ageOf($block = $world->getBlock($next)) !== null){
						$found = $block;
					}
				}
				if($found === null){
					break;
				}
				if($found instanceof CopperMaterial || $found instanceof VanillaCopperChest){
					$younger = $found->getOxidation()->getPrevious();
					if($younger !== null){
						self::replace($found, (clone $found)->setOxidation($younger));
						$center = $found->getPosition()->add(0.5, 0.5, 0.5);
						$world->broadcastPacketToViewers($center, \pocketmine\network\mcpe\protocol\LevelEventPacket::create(\pocketmine\network\mcpe\protocol\types\LevelEvent::COPPER_SCRAPE, 0, $center));
					}
					$pos = $found->getPosition()->asVector3();
				}
			}
		}
	}
}
