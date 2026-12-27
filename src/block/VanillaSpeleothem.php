<?php

/*
 * BetterPMMP - stalactites and stalagmites
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\SupportType;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\projectile\Projectile;
use pocketmine\entity\projectile\Trident;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\sound\BlockBreakSound;
use pocketmine\world\sound\Sound;
use function ceil;
use function min;
use function mt_rand;

/**
 * Pointed dripstone, sulfur spikes and icicles: chains of pieces that hang from the ceiling or stand on the ground and
 * look thicker towards their base. Hanging ones fall when they lose their hold.
 */
class VanillaSpeleothem extends GenericBedrockBlock{
	/** 64 of 5625 random ticks */
	private const GROW_CHANCE = 64;
	private const GROW_OF = 5625;

	protected function isHanging() : bool{
		return (int) $this->getStateData()->getStates()["hanging"]->getValue() === 1;
	}

	protected function thickness() : string{
		return (string) $this->getStateData()->getStates()["dripstone_thickness"]->getValue();
	}

	private function isSameKind(Block $block) : bool{ return $block instanceof self && $block->getBedrockName() === $this->getBedrockName(); }

	/** The direction the tip points to. */
	private function pointing() : int{ return $this->isHanging() ? Facing::DOWN : Facing::UP; }

	public function isSolid() : bool{ return false; }

	public function isTransparent() : bool{ return true; }

	public function getSupportType(int $facing) : SupportType{ return SupportType::NONE; }

	protected function recalculateCollisionBoxes() : array{
		return [new AxisAlignedBB(0.3125, 0, 0.3125, 0.6875, 1, 0.6875)];
	}

	private function canHold(Block $base, bool $hanging) : bool{
		return ($base instanceof self && $this->isSameKind($base) && $base->isHanging() === $hanging)
			|| $base->getSupportType($hanging ? Facing::DOWN : Facing::UP) === SupportType::FULL;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$first = match($face){
			Facing::DOWN => true,
			Facing::UP => false,
			default => $player !== null && $player->getLocation()->getPitch() < 0
		};
		foreach([$first, !$first] as $hanging){
			if($this->canHold($blockReplace->getSide($hanging ? Facing::UP : Facing::DOWN), $hanging)){
				$new = $this->withProperties(["hanging" => $hanging ? 1 : 0, "dripstone_thickness" => "tip"]);
				$opposite = $blockReplace->getSide($new->pointing());
				if($opposite instanceof self && $this->isSameKind($opposite) && $opposite->isHanging() !== $hanging && !($player?->isSneaking() ?? false)){
					$new = $new->withProperties(["dripstone_thickness" => "merge"]);
				}
				$tx->addBlock($blockReplace->getPosition(), $new);
				return true;
			}
		}
		return false;
	}

	private function wantedThickness() : string{
		$ahead = $this->getSide($this->pointing());
		if(!$ahead instanceof self || !$this->isSameKind($ahead)){
			return "tip";
		}
		if($ahead->isHanging() !== $this->isHanging()){
			return $this->thickness() === "merge" || $ahead->thickness() === "merge" ? "merge" : "tip";
		}
		if($ahead->thickness() === "tip" || $ahead->thickness() === "merge"){
			return "frustum";
		}
		$behind = $this->getSide(Facing::opposite($this->pointing()));
		return $behind instanceof self && $this->isSameKind($behind) && $behind->isHanging() === $this->isHanging() ? "middle" : "base";
	}

	public function onNearbyBlockChange() : void{
		if(!$this->canHold($this->getSide(Facing::opposite($this->pointing())), $this->isHanging())){
			if($this->isHanging()){
				$this->fall();
			}else{
				$this->position->getWorld()->useBreakOn($this->position);
			}
			return;
		}
		$thickness = $this->wantedThickness();
		if($thickness !== $this->thickness()){
			$this->position->getWorld()->setBlock($this->position, $this->withProperties(["dripstone_thickness" => $thickness]));
		}
	}

	protected function landSound() : Sound{ return new BlockBreakSound($this); }

	/** Falls: hurts what is below (2 per block fallen, up to 40) and lies there as an item. */
	private function fall() : void{
		$world = $this->position->getWorld();
		$x = $this->position->getFloorX();
		$y = $this->position->getFloorY();
		$z = $this->position->getFloorZ();
		$world->setBlockAt($x, $y, $z, VanillaBlocks::AIR());
		$landY = $y - 1;
		while($landY > $world->getMinY() && (($below = $world->getBlockAt($x, $landY, $z))->canBeReplaced() || ($below instanceof self && $below->isHanging()))){
			--$landY;
		}
		$damage = min(40, 2 * ($y - $landY));
		foreach($world->getNearbyEntities(new AxisAlignedBB($x, $landY + 1, $z, $x + 1, $y + 1, $z + 1)) as $entity){
			if($entity instanceof Living){
				$entity->attack(new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_FALLING_BLOCK, $damage));
			}
		}
		$world->dropItem(new Vector3($x + 0.5, $landY + 1.2, $z + 0.5), $this->asItem());
		$world->addSound(new Vector3($x + 0.5, $landY + 1, $z + 0.5), $this->landSound());
	}

	/** An upward tip doubles the fall damage; sulfur spikes do not. */
	public function onEntityLand(Entity $entity) : ?float{
		if(!$this->isHanging() && $this->thickness() === "tip" && $entity instanceof Living && $this->getBedrockName() !== "minecraft:sulfur_spike"
			&& \pocketmine\world\GameRules::bool($this->position->getWorld(), "falldamage")){
			$damage = (int) ceil($entity->getFallDistance() * 2 - 2);
			$entity->resetFallDistance();
			if($damage > 0){
				$entity->attack(new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_FALL, $damage));
			}
		}
		return null;
	}

	public function onProjectileHit(Projectile $projectile, RayTraceResult $hitResult) : void{
		if($projectile instanceof Trident){
			$this->position->getWorld()->useBreakOn($this->position);
		}
	}

	public function ticksRandomly() : bool{
		return $this->getBedrockName() === "minecraft:icicle" || ($this->isHanging() && $this->thickness() === "tip");
	}

	public function onRandomTick() : void{
		if($this->getBedrockName() === "minecraft:icicle" && $this->melts()){
			if($this->isHanging()){
				$this->fall();
			}else{
				$this->position->getWorld()->useBreakOn($this->position);
			}
			return;
		}
		if($this->isHanging() && $this->thickness() === "tip" && mt_rand(1, self::GROW_OF) <= self::GROW_CHANCE){
			$this->grow();
		}
	}

	/** Icicles melt in the light, above magma and in the Nether; the piece at the base stays. */
	private function melts() : bool{
		if(!$this->isSameKind($this->getSide(Facing::opposite($this->pointing())))){
			return false;
		}
		$world = $this->position->getWorld();
		$x = $this->position->getFloorX();
		$y = $this->position->getFloorY();
		$z = $this->position->getFloorZ();
		if($world->getDimensionId() === DimensionIds::NETHER || $world->getBlockLightAt($x, $y, $z) >= 5){
			return true;
		}
		foreach([1, 2] as $down){
			if($world->isInWorld($x, $y - $down, $z) && $world->getBlockAt($x, $y - $down, $z)->getTypeId() === BlockTypeIds::MAGMA){
				return true;
			}
		}
		return false;
	}

	/** Grows by a piece: icicles down to 5 below packed ice, sulfur spikes to 3 below sulfur or as a stalagmite under them. */
	public function grow() : bool{
		$world = $this->position->getWorld();
		$length = 1;
		$above = $this->getSide(Facing::UP);
		while($length < 6 && $this->isSameKind($above)){
			$above = $above->getSide(Facing::UP);
			++$length;
		}
		$icicle = $this->getBedrockName() === "minecraft:icicle";
		if($above->getTypeId() !== ($icicle ? BlockTypeIds::PACKED_ICE : BlockTypeIds::SULFUR) || $length >= ($icicle ? 5 : 3)){
			return false;
		}
		if(!$icicle && mt_rand(0, 1) === 0){
			return $this->growStalagmite();
		}
		$below = $this->getSide(Facing::DOWN);
		if($below->getTypeId() !== BlockTypeIds::AIR || !$world->isInWorld($below->position->getFloorX(), $below->position->getFloorY(), $below->position->getFloorZ())){
			return false;
		}
		$world->setBlock($below->position, $this->withProperties(["dripstone_thickness" => "tip"]));
		return true;
	}

	private function growStalagmite() : bool{
		$world = $this->position->getWorld();
		for($down = 1; $down <= 10; ++$down){
			$y = $this->position->getFloorY() - $down;
			if(!$world->isInWorld($this->position->getFloorX(), $y - 1, $this->position->getFloorZ())){
				return false;
			}
			$at = $world->getBlockAt($this->position->getFloorX(), $y, $this->position->getFloorZ());
			if($at->getTypeId() !== BlockTypeIds::AIR){
				return false;
			}
			$ground = $at->getSide(Facing::DOWN);
			if($ground->getTypeId() !== BlockTypeIds::AIR){
				if(!$this->canHold($ground, false) || $down === 1){
					return false;
				}
				$world->setBlock($at->position, $this->withProperties(["hanging" => 0, "dripstone_thickness" => "tip"]));
				return true;
			}
		}
		return false;
	}
}
