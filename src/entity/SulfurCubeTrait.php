<?php

/*
 * BetterPMMP - sulfur cubes
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity;

use pocketmine\block\BlockTypeIds;
use pocketmine\block\GenericBedrockBlock;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\entity\object\ItemEntity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityPreExplodeEvent;
use pocketmine\item\FlintSteel;
use pocketmine\item\Item;
use pocketmine\item\ItemBlock;
use pocketmine\item\Shears;
use pocketmine\item\SulfurCubeBucket;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\Explosion;
use pocketmine\world\GameRules;
use pocketmine\world\particle\HappyVillagerParticle;
use pocketmine\world\Position;
use pocketmine\world\sound\FlintSteelSound;
use function abs;
use function in_array;
use function intdiv;
use function max;
use function min;
use function mt_rand;
use function preg_match;
use function sqrt;

/**
 * Sulfur cubes are peaceful. Big ones swallow a block; from then on they do not move by themselves, hits only push
 * them, and the kind of block decides how far they fly and bounce. Small ones grow up in 20 minutes.
 */
trait SulfurCubeTrait{
	/** @var array<string, array{float, float, float, float, float, bool}> bounce, friction on the ground, drag in the air, push to the side, push upwards, floats */
	private static array $KINDS = [
		"bouncy" => [0.9, 0.3, 0.01, 0.4125, 0.105, true],
		"cold" => [0.1, 0.05, 0.01, 0.6625, 0.09, false],
		"explosive" => [0.5, 0.3, 0.1, 0.4125, 0.09, true],
		"fast_flat" => [0.5, 0.2, 0.01, 0.9125, 0.09, false],
		"fast_sliding" => [0.1, 0.05, 0.01, 0.6625, 0.09, false],
		"high_resistance" => [0.2, 1.0, 0.01, 0.4125, 0.09, false],
		"hot" => [0.5, 0.3, 0.1, 0.4125, 0.09, true],
		"light" => [1.0, 0.3, 0.18, 0.4125, 0.18, true],
		"regular" => [0.5, 0.3, 0.1, 0.4125, 0.09, true],
		"slow_bouncy" => [0.7, 0.5, 0.05, 0.25, 0.09, false],
	];
	private const GROW_TICKS = 24000;
	private const FUSE_TICKS = 120;

	private Item $absorbed;
	private string $archetype = "none";
	private int $growTicks = self::GROW_TICKS;
	private bool $staysSmall = false;
	private int $fuse = -1;
	private int $contact = 0;
	private bool $exploded = false;

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.49, 0.49); }

	/** @return list<int> */
	protected function spawnSizes() : array{ return [2]; }

	protected function splits() : bool{ return !$this->exploded; }

	/** @return array{int, int} */
	protected function splitCount() : array{ return [2, 2]; }

	protected function findCombatTarget() : ?Living{ return null; }

	protected function onCombatHurt(EntityDamageEvent $source) : void{}

	protected function meleeDamage() : float{ return 0.0; }

	public function getXpDropAmount() : int{ return $this->getCubeSize() > 1 ? mt_rand(1, 2) : 0; }

	/** @return Item[] */
	public function getDrops() : array{ return $this->absorbed->isNull() ? [] : [clone $this->absorbed]; }

	public function setCubeSize(int $size, bool $heal = true) : void{
		parent::setCubeSize($size > 1 ? 2 : 1, false);
		$this->setMaxHealth($this->getCubeSize() > 1 ? 8 : 4);
		if($heal || $this->getHealth() > $this->getMaxHealth()){
			$this->setHealth($this->getMaxHealth());
		}
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$this->absorbed = VanillaItems::AIR();
		parent::initEntity($nbt);
		$this->growTicks = $nbt->getInt("BetterPMMPGrowTicks", self::GROW_TICKS);
		$this->staysSmall = $nbt->getByte("BetterPMMPStaysSmall", 0) === 1;
		$tag = $nbt->getCompoundTag("BetterPMMPAbsorbed");
		$item = $tag !== null ? Item::safeNbtDeserialize($tag, "sulfur cube") : null;
		if($item !== null){
			$this->absorb($item);
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT()->setInt("BetterPMMPGrowTicks", $this->growTicks)->setByte("BetterPMMPStaysSmall", $this->staysSmall ? 1 : 0);
		return $this->absorbed->isNull() ? $nbt : $nbt->setTag("BetterPMMPAbsorbed", $this->absorbed->nbtSerialize());
	}

	public function getAbsorbed() : Item{ return $this->absorbed; }

	public function getArchetype() : string{ return $this->archetype; }

	/** The way a cube behaves with this item inside, null if it cannot swallow it. */
	public static function archetypeOf(Item $item) : ?string{
		if($item->isNull() || !$item instanceof ItemBlock && !$item instanceof \pocketmine\item\ItemBlockWallOrFloor){
			return null;
		}
		$name = \pocketmine\block\VanillaGroundPlant::nameOf($item->getBlock());
		if(preg_match('/_(slab|stairs|wall|door|trapdoor|fence|fence_gate|button|pressure_plate|sign|sapling|carpet|bed|banner)$/', $name) === 1){
			return null;
		}
		$is = static fn(string $pattern) : bool => preg_match('/^minecraft:(' . $pattern . ')$/', $name) === 1;
		return match(true){
			$is("blue_ice") => "cold",
			$is("tnt") => "explosive",
			$is("magma") => "hot",
			$is(".*_wool") => "light",
			$is("soul_sand|soul_soil") => "high_resistance",
			$is("packed_ice.*|chiseled_packed_ice|snow|snow_brick.*") => "fast_sliding",
			$is(".*coral_block|(wet_)?sponge|dried_kelp_block|(pale_)?moss_block|resin_block|melon_block|(carved_|lit_)?pumpkin|hay_block|.*_froglight") => "fast_flat",
			$is(".*_planks|bamboo_mosaic|(stripped_)?.*_(log|wood|stem|hyphae)|(stripped_)?bamboo_block") => "bouncy",
			$is(".*_concrete_powder|mud|muddy_mangrove_roots|packed_mud|coal_block|dirt|coarse_dirt|dirt_with_roots|podzol|grass_block|clay|bone_block") => "regular",
			$is("(cobbled_|polished_|smooth_|mossy_|chiseled_|cracked_|infested_|raw_|cut_|red_)*(stone|cobblestone|deepslate|tuff|granite|diorite|andesite|calcite|sandstone|quartz_block|netherrack|basalt|blackstone|end_stone|sulfur|cinnabar)(_bricks|_brick|_tiles)?|.*_ore|.*terracotta|.*_concrete|(red_)?nether_brick|brick_block|obsidian") => "slow_bouncy",
			default => null,
		};
	}

	/** Swallows a block; what was inside before is returned. Air empties the cube. */
	public function absorb(Item $item) : Item{
		$before = $this->absorbed;
		$this->absorbed = (clone $item)->setCount($item->isNull() ? 0 : 1);
		$this->archetype = self::archetypeOf($item) ?? "none";
		if($item->isNull()){
			$this->absorbed = VanillaItems::AIR();
		}
		$this->fuse = -1;
		$this->setSyncedActorProperty("minecraft:sulfur_cube_archetype", $this->archetype);
		if(!$this->justCreated){
			$this->broadcastHandItems();
		}
		$this->networkPropertiesDirty = true;
		return $before;
	}

	private function holdsBlock() : bool{ return !$this->absorbed->isNull(); }

	/** @return array{float, float, float, float, float, bool} */
	private function kind() : array{ return self::$KINDS[$this->archetype] ?? self::$KINDS["regular"]; }

	protected function shownHandItem() : ?Item{ return $this->absorbed; }

	private function swallow(Item $item) : void{
		$before = $this->absorb($item);
		if(!$before->isNull()){
			$this->getWorld()->dropItem($this->getPosition()->add(0, 0.5, 0), $before);
		}
		$this->setPersistent();
		$this->playMobSound(LevelSoundEvent::ARMOR_EQUIP_GENERIC);
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		$inventory = $player->getInventory();
		$held = $inventory->getItemInHand();
		$pay = static function() use ($player, $held, $inventory) : void{
			if($player->hasFiniteResources()){
				$held->pop();
				$inventory->setItemInHand($held);
			}
		};
		if($this->fuse >= 0){
			return false;
		}
		if($this->getCubeSize() === 1){
			$golden = $held instanceof ItemBlock && ($block = $held->getBlock()) instanceof GenericBedrockBlock && $block->getBedrockName() === "minecraft:golden_dandelion";
			if($golden && !$this->staysSmall){
				$this->staysSmall = true;
			}elseif($held->getTypeId() === VanillaItems::SLIMEBALL()->getTypeId() && !$this->staysSmall){
				$this->growTicks -= intdiv(self::GROW_TICKS, 10);
			}else{
				return parent::onInteract($player, $clickPos);
			}
			$pay();
			$this->getWorld()->addParticle($this->getPosition()->add(0, 0.5, 0), new HappyVillagerParticle());
			return true;
		}
		if($held->getTypeId() === VanillaItems::BUCKET()->getTypeId()){
			$bucket = SulfurCubeBucket::of($this);
			if($bucket === null){
				return false;
			}
			$pay();
			foreach($inventory->addItem($bucket) as $rest){
				$player->dropItem($rest);
			}
			$this->playMobSound(LevelSoundEvent::BUCKET_FILL_FISH);
			$this->flagForDespawn();
			return true;
		}
		if($held instanceof Shears && $this->holdsBlock()){
			$this->getWorld()->dropItem($this->getPosition()->add(0, 0.5, 0), $this->absorb(VanillaItems::AIR()));
			if($player->hasFiniteResources()){
				$held->applyDamage(1);
				$inventory->setItemInHand($held);
			}
			$this->playMobSound(LevelSoundEvent::SHEAR);
			return true;
		}
		if($held instanceof FlintSteel && $this->archetype === "explosive"){
			$this->fuse = self::FUSE_TICKS;
			$this->getWorld()->addSound($this->getPosition(), new FlintSteelSound());
			if($player->hasFiniteResources()){
				$held->applyDamage(1);
				$inventory->setItemInHand($held);
			}
			return true;
		}
		if(self::archetypeOf($held) !== null){
			$block = (clone $held)->setCount(1);
			$pay();
			$this->swallow($block);
			return true;
		}
		return parent::onInteract($player, $clickPos);
	}

	/** Follows whoever holds a block it could swallow. */
	protected function hopGoal() : ?Vector3{
		if($this->getCubeSize() === 1){
			return null;
		}
		$player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 8.0);
		return $player !== null && self::archetypeOf($player->getInventory()->getItemInHand()) !== null ? $player->getPosition() : null;
	}

	protected function tickWandering(int $tickDiff) : void{
		if(!$this->holdsBlock()){
			parent::tickWandering($tickDiff);
		}
	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->fuse >= 0){
			$source->cancel();
		}elseif($this->holdsBlock()){
			$cause = $source->getCause();
			if(in_array($cause, [EntityDamageEvent::CAUSE_FIRE, EntityDamageEvent::CAUSE_FIRE_TICK, EntityDamageEvent::CAUSE_LAVA], true) && $this->archetype === "explosive"){
				$this->fuse = self::FUSE_TICKS;
			}
			if(in_array($cause, [EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION], true) && $this->archetype === "explosive"){
				$this->fuse = mt_rand(15, 44);
			}
			$pushes = in_array($cause, [EntityDamageEvent::CAUSE_ENTITY_ATTACK, EntityDamageEvent::CAUSE_PROJECTILE], true);
			if($pushes || in_array($cause, [EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, EntityDamageEvent::CAUSE_FALL, EntityDamageEvent::CAUSE_FALLING_BLOCK, EntityDamageEvent::CAUSE_CONTACT], true)){
				$source->cancel();
				$from = $source instanceof EntityDamageByEntityEvent ? $source->getDamager() : null;
				if($pushes && $from !== null){
					$this->push($from->getPosition());
				}
			}
		}
		parent::attack($source);
	}

	/** Flies away from a place, how far depends on the block inside. */
	public function push(Vector3 $from) : void{
		$d = $this->getPosition()->subtractVector($from);
		$length = sqrt($d->x ** 2 + $d->z ** 2);
		if($length < 0.001){
			return;
		}
		[, , , $side, $up] = $this->kind();
		$m = $this->getMotion();
		$this->setMotion(new Vector3($m->x + $d->x / $length * $side * 2, max($m->y, 0) + $up * 4, $m->z + $d->z / $length * $side * 2));
	}

	protected function tryChangeMovement() : void{
		if(!$this->holdsBlock()){
			parent::tryChangeMovement();
			return;
		}
		[, $friction, $drag, , , $floats] = $this->kind();
		$m = $this->motion;
		$y = $m->y - $this->gravity;
		if($floats && $this->isUnderwater()){
			$y = $m->y * 0.8 + 0.04;
		}
		$keep = (1 - $drag) * ($this->onGround ? 1 - $friction * 0.4 : 1);
		$this->motion = new Vector3(abs($m->x) < 0.003 ? 0 : $m->x * $keep, $y * (1 - min($drag, 0.1)), abs($m->z) < 0.003 ? 0 : $m->z * $keep);
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$before = $this->motion;
		parent::move($dx, $dy, $dz);
		if(!$this->holdsBlock()){
			return;
		}
		//walls and the ground throw it back
		$bounce = $this->kind()[0];
		$m = $this->motion;
		$this->motion = new Vector3(
			$m->x === 0.0 && abs($before->x) > 0.1 ? -$before->x * $bounce : $m->x,
			$m->y === 0.0 && $before->y < -0.15 ? -$before->y * $bounce : $m->y,
			$m->z === 0.0 && abs($before->z) > 0.1 ? -$before->z * $bounce : $m->z
		);
	}

	protected function calculateFallDamage(float $fallDistance) : float{ return 0.0; }

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		if(!$this->isAlive() || $this->isFlaggedForDespawn()){
			return $update;
		}
		if($this->getCubeSize() === 1){
			if(!$this->staysSmall && ($this->growTicks -= $tickDiff) <= 0){
				$this->setCubeSize(2);
			}
			return $update;
		}
		if($this->fuse >= 0 && ($this->fuse -= $tickDiff) <= 0){
			$this->blowUp();
			return true;
		}
		$this->contact += $tickDiff;
		if($this->contact < 10){
			return $update;
		}
		$this->contact = 0;
		$world = $this->getWorld();
		if($this->archetype === "hot"){
			foreach($world->getNearbyEntities($this->getBoundingBox()->expandedCopy(0.1, 0.1, 0.1), $this) as $entity){
				if($entity instanceof Living && !$entity instanceof self && !$entity->isFireProof()){
					$entity->attack(new EntityDamageByEntityEvent($this, $entity, EntityDamageEvent::CAUSE_FIRE, 1, [], 0.0));
				}
			}
		}elseif($this->archetype === "cold"){
			$feet = $this->getPosition()->floor();
			for($x = -1; $x <= 1; ++$x){
				for($z = -1; $z <= 1; ++$z){
					$at = $feet->add($x, -1, $z);
					if($world->isInWorld((int) $at->x, (int) $at->y, (int) $at->z) && ($water = $world->getBlock($at)) instanceof Water && $water->isSource()
						&& $world->getBlock($at->add(0, 1, 0))->getTypeId() === BlockTypeIds::AIR){
						$world->setBlock($at, VanillaBlocks::FROSTED_ICE());
					}
				}
			}
		}elseif(!$this->holdsBlock() && GameRules::bool($world, "mobgriefing")){
			foreach($world->getNearbyEntities($this->getBoundingBox()->expandedCopy(0.3, 0.3, 0.3), $this) as $entity){
				if($entity instanceof ItemEntity && !$entity->isFlaggedForDespawn() && $entity->getPickupDelay() <= 0 && self::archetypeOf($entity->getItem()) !== null){
					$item = $entity->getItem();
					$this->swallow((clone $item)->setCount(1));
					if($item->getCount() > 1){
						$entity->setStackSize($item->getCount() - 1);
					}else{
						$entity->flagForDespawn();
					}
					break;
				}
			}
		}
		return $update;
	}

	private function blowUp() : void{
		$this->exploded = true;
		$this->flagForDespawn();
		$world = $this->getWorld();
		if(!GameRules::bool($world, "tntexplodes")){
			return;
		}
		$event = new EntityPreExplodeEvent($this, 3);
		$event->call();
		if($event->isCancelled()){
			return;
		}
		$explosion = new Explosion(Position::fromObject($this->getPosition()->add(0, 0.5, 0), $world), $event->getRadius(), $this);
		if($event->isBlockBreaking()){
			$explosion->explodeA();
		}
		$explosion->explodeB();
	}
}
