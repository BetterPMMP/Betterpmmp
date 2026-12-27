<?php

/*
 * BetterPMMP - vanilla piston and sticky piston.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\tile\Chest as ChestTile;
use pocketmine\block\tile\MovingBlock as MovingBlockTile;
use pocketmine\block\tile\PistonArm as PistonArmTile;
use pocketmine\block\tile\Spawnable;
use pocketmine\block\tile\Tile;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\RedstoneSignalEmitter;
use pocketmine\entity\object\Painting;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\World;
use pocketmine\world\sound\PistonSound;
use function array_shift;
use function array_values;
use function count;
use function in_array;
use function min;
use function str_ends_with;

/**
 * Bedrock pistons: no quasi-connectivity, push limit 12, slime and honey blocks
 * drag their neighbours, sticky pistons pull one block (or a slime structure).
 * Blocks with block entities (chests, furnaces, ...) move with their contents, like in
 * Bedrock Edition. A move takes 2 game ticks; until then the blocks are moving blocks.
 */
class VanillaPiston extends GenericBedrockBlock{

	public const PUSH_LIMIT = 12;
	private const MOVE_TICKS = 2;
	private const SLIME_LAUNCH = 0.75;

	/** Bedrock stores horizontal piston facings mirrored compared to other blocks. */
	public static function facingFromBedrock(int $value) : int{
		return match($value){
			2 => Facing::SOUTH, 3 => Facing::NORTH, 4 => Facing::EAST, 5 => Facing::WEST,
			1 => Facing::UP, default => Facing::DOWN,
		};
	}

	public static function facingToBedrock(int $facing) : int{
		return match($facing){
			Facing::SOUTH => 2, Facing::NORTH => 3, Facing::EAST => 4, Facing::WEST => 5,
			Facing::UP => 1, default => 0,
		};
	}

	/** The direction a player is looking in, snapped to one of the 6 faces. */
	public static function lookingDirection(Player $player) : int{
		$pitch = $player->getLocation()->getPitch();
		if($pitch > 45){
			return Facing::DOWN;
		}
		if($pitch < -45){
			return Facing::UP;
		}
		return $player->getHorizontalFacing();
	}

	public function isSticky() : bool{
		return $this->getBedrockName() === "minecraft:sticky_piston";
	}

	public function getFacing() : int{
		return self::facingFromBedrock((int) $this->getStateData()->getStates()["facing_direction"]->getValue());
	}

	/** @return $this */
	public function setFacing(int $facing) : self{
		return $this->setStateIndex($this->withProperties(["facing_direction" => self::facingToBedrock($facing)])->getStateIndex());
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		// the head points at the player
		$this->setFacing($player !== null ? Facing::opposite(self::lookingDirection($player)) : $face);
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	private function tile() : ?PistonArmTile{
		if(!$this->position->isValid()){
			return null;
		}
		$tile = $this->position->getWorld()->getTile($this->position);
		return $tile instanceof PistonArmTile ? $tile : null;
	}

	public function isExtended() : bool{
		return $this->tile()?->isExtended() ?? false;
	}

	public function isSolid() : bool{
		return !$this->isExtended();
	}

	public function onPostPlace() : void{
		$this->tile()?->setSticky($this->isSticky());
		$this->onNearbyBlockChange();
	}

	private function isPoweredFromBack() : bool{
		$front = $this->getFacing();
		foreach(Facing::ALL as $side){
			if($side !== $front && RedstonePower::fromSide($this, $side) > 0){
				return true;
			}
		}
		return false;
	}

	public function onNearbyBlockChange() : void{
		$tile = $this->tile();
		if($tile === null || $tile->isMoving() || RedstonePower::waitsForChunk($this)){
			return;
		}
		$powered = $this->isPoweredFromBack();
		if($powered && !$tile->isExtended()){
			$this->extend($tile);
		}elseif(!$powered && $tile->isExtended()){
			$this->retract($tile);
		}
	}

	public function onScheduledUpdate() : void{
		$tile = $this->tile();
		if($tile === null){
			return;
		}
		if(!$tile->isMoving()){
			$this->onNearbyBlockChange(); // placed, loaded or waited for a chunk
			return;
		}
		$direction = $tile->isExtended() ? $this->getFacing() : Facing::opposite($this->getFacing());
		if($tile->getHalves() < self::MOVE_TICKS){
			$this->advance($tile, $direction);
			return;
		}
		$world = $this->position->getWorld();
		$attached = $tile->getAttached();
		$tile->finishMove();
		$this->resend();
		foreach($attached as $from){
			$moving = $world->getBlock($from->getSide($direction));
			if($moving instanceof VanillaMovingBlock){
				$moving->finish();
			}
		}
		// power may have changed while the piston was moving
		$world->notifyNeighbourBlockUpdate($this->position);
	}

	/** The second half of a move ends one tick after the first, the blocks are put down another tick later. */
	private function advance(PistonArmTile $tile, int $direction) : void{
		$this->pushEntities($tile, $direction);
		$tile->advance();
		$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 1);
	}

	private function resend() : void{
		$this->position->getWorld()->setBlock($this->position, $this, false);
	}

	private function extend(PistonArmTile $tile) : bool{
		$facing = $this->getFacing();
		$world = $this->position->getWorld();
		$head = $this->position->getSide($facing);
		$plan = $this->resolve($head, $facing, true);
		if($plan === null){
			return false;
		}
		[$moved, $destroyed] = $plan;
		$tile->setSticky($this->isSticky());
		$tile->startMove(true, $moved, $destroyed);
		$this->resend();
		$this->move($moved, $destroyed, $facing, true);
		$arm = ExtraVanillaBlocks::get($this->isSticky() ? "minecraft:sticky_piston_arm_collision" : "minecraft:piston_arm_collision");
		if($arm instanceof VanillaPistonArm){
			$world->setBlock($head, $arm->setFacing($facing));
		}
		$world->addSound($this->position, new PistonSound(true));
		$this->advance($tile, $facing);
		return true;
	}

	private function retract(PistonArmTile $tile) : void{
		$facing = $this->getFacing();
		$world = $this->position->getWorld();
		$head = $this->position->getSide($facing);
		$moved = $destroyed = [];
		if($this->isSticky()){
			[$moved, $destroyed] = $this->resolve($head->getSide($facing), Facing::opposite($facing), false) ?? [[], []];
		}
		$tile->startMove(false, $moved, $destroyed);
		$this->resend();
		if($world->getBlock($head) instanceof VanillaPistonArm){
			$world->setBlock($head, VanillaBlocks::AIR());
		}
		$this->move($moved, $destroyed, Facing::opposite($facing), false);
		$world->addSound($this->position, new PistonSound(false));
		$this->advance($tile, Facing::opposite($facing));
	}

	/** Reactions of a block to a piston. */
	private const REACT_MOVE = 0;
	private const REACT_BREAK = 1;
	private const REACT_BLOCK = 2;
	private const REACT_PUSH_ONLY = 3;

	/** Bedrock blocks without an own class that no piston can move. */
	private const FIXED_BLOCKS = [
		"minecraft:allow", "minecraft:deny", "minecraft:border_block", "minecraft:calibrated_sculk_sensor", "minecraft:sculk_sensor",
		"minecraft:sculk_shrieker", "minecraft:sculk_catalyst", "minecraft:creaking_heart", "minecraft:lodestone", "minecraft:trial_spawner",
		"minecraft:vault", "minecraft:grindstone", "minecraft:end_gateway", "minecraft:pointed_dripstone", "minecraft:moving_block",
	];
	/** Parts of Bedrock names of blocks that break although they have a collision box. */
	private const FRAGILE_NAMES = [
		"_door", "_button", "pressure_plate", "_sign", "_leaves", "_egg", "decorated_pot", "scaffolding", "dried_ghast", "straw_bed",
		"shelf_mushroom", "icicle", "sulfur_spike", "_carpet", "ice_crystal",
	];

	/** @var int[] block type ID => reaction */
	private static array $reactions = [];

	private static function reaction(Block $block) : int{
		if($block instanceof VanillaPiston){
			$tile = $block->tile();
			return $tile !== null && ($tile->isExtended() || $tile->isMoving()) ? self::REACT_BLOCK : self::REACT_MOVE;
		}
		return self::$reactions[$block->getTypeId()] ??= self::findReaction($block);
	}

	private static function findReaction(Block $block) : int{
		if($block instanceof Liquid){
			return self::REACT_BREAK; // simply gives way
		}
		if(!$block->getBreakInfo()->isBreakable() || $block instanceof VanillaPistonArm){
			return self::REACT_BLOCK;
		}
		if($block instanceof GenericBedrockBlock){
			$name = $block->getBedrockName();
			if(in_array($name, self::FIXED_BLOCKS, true)){
				return self::REACT_BLOCK;
			}
			if($name === "minecraft:powder_snow"){
				return self::REACT_MOVE;
			}
			foreach(self::FRAGILE_NAMES as $part){
				if(str_ends_with($name, $part)){
					return self::REACT_BREAK;
				}
			}
			return count($block->getCollisionBoxes()) === 0 ? self::REACT_BREAK : self::REACT_MOVE;
		}
		return match($block->getTypeId()){
			BlockTypeIds::OBSIDIAN, BlockTypeIds::CRYING_OBSIDIAN, BlockTypeIds::GLOWING_OBSIDIAN, BlockTypeIds::REINFORCED_DEEPSLATE,
			BlockTypeIds::END_PORTAL_FRAME, BlockTypeIds::END_PORTAL, BlockTypeIds::NETHER_PORTAL, BlockTypeIds::ENDER_CHEST,
			BlockTypeIds::ENCHANTING_TABLE, BlockTypeIds::BEACON, BlockTypeIds::MONSTER_SPAWNER, BlockTypeIds::RESPAWN_ANCHOR,
			BlockTypeIds::JUKEBOX, BlockTypeIds::LIGHT, BlockTypeIds::STRUCTURE_VOID => self::REACT_BLOCK,
			BlockTypeIds::MELON, BlockTypeIds::PUMPKIN, BlockTypeIds::CARVED_PUMPKIN, BlockTypeIds::LIT_PUMPKIN, BlockTypeIds::DRAGON_EGG,
			BlockTypeIds::CACTUS, BlockTypeIds::BAMBOO, BlockTypeIds::CARPET, BlockTypeIds::BED,
			BlockTypeIds::CAMPFIRE, BlockTypeIds::SOUL_CAMPFIRE, BlockTypeIds::BUDDING_AMETHYST, BlockTypeIds::AMETHYST_CLUSTER,
			BlockTypeIds::BIG_DRIPLEAF_HEAD, BlockTypeIds::BIG_DRIPLEAF_STEM, BlockTypeIds::SMALL_DRIPLEAF => self::REACT_BREAK,
			BlockTypeIds::GLAZED_TERRACOTTA, BlockTypeIds::HEAVY_CORE => self::REACT_PUSH_ONLY,
			default => match(true){
				$block instanceof BaseRail => self::REACT_MOVE,
				$block instanceof Leaves, $block instanceof VanillaDecayingLeaves, $block instanceof ShulkerBox, $block instanceof BaseCake, $block instanceof Candle, $block instanceof Lantern,
				!$block->isSolid() => self::REACT_BREAK,
				default => self::REACT_MOVE,
			},
		};
	}

	/** Whether a block can be moved by a piston at all. */
	public static function isMovable(Block $block) : bool{
		$reaction = self::reaction($block);
		return $reaction === self::REACT_MOVE || $reaction === self::REACT_PUSH_ONLY;
	}

	/** Blocks that are destroyed (and drop) when pushed instead of moving. */
	public static function breaksWhenPushed(Block $block) : bool{
		return self::reaction($block) === self::REACT_BREAK;
	}

	private static function isStickyBlock(Block $block) : bool{
		return $block->getTypeId() === BlockTypeIds::SLIME || ($block instanceof GenericBedrockBlock && $block->getBedrockName() === "minecraft:honey_block");
	}

	private static function sticksTogether(Block $a, Block $b) : bool{
		// slime and honey do not stick to each other
		$aSlime = $a->getTypeId() === BlockTypeIds::SLIME;
		$bSlime = $b->getTypeId() === BlockTypeIds::SLIME;
		$bHoney = $b instanceof GenericBedrockBlock && $b->getBedrockName() === "minecraft:honey_block";
		$aHoney = $a instanceof GenericBedrockBlock && $a->getBedrockName() === "minecraft:honey_block";
		return !(($aSlime && $bHoney) || ($aHoney && $bSlime));
	}

	/** Air, water, grass and the like: a piston simply takes the place. */
	private static function givesWay(Block $block) : bool{
		return $block->getTypeId() === BlockTypeIds::AIR || ($block->canBeReplaced() && self::reaction($block) !== self::REACT_BLOCK);
	}

	/**
	 * Works out which blocks move. Returns null when the move is blocked.
	 * @return array{list<Vector3>, list<Vector3>}|null
	 */
	private function resolve(Vector3 $start, int $direction, bool $pushing) : ?array{
		$world = $this->position->getWorld();
		$self = $this->position->asVector3();
		$headPos = $this->position->getSide($this->getFacing());

		/** @var Vector3[] $moved */
		$moved = [];
		$movedKeys = [];
		$destroyed = [];
		// [position, whether a moving block needs this place]
		$queue = [[$start, $pushing]];
		while(count($queue) > 0){
			[$pos, $needed] = array_shift($queue);
			$key = World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
			if(isset($movedKeys[$key]) || (!$pushing && $pos->equals($headPos))){
				continue;
			}
			if($pos->equals($self)){
				if($needed){
					return null;
				}
				continue;
			}
			if(!$world->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()) || !$world->isInLoadedTerrain($pos)){
				if($needed){
					return null;
				}
				continue;
			}
			$block = $world->getBlock($pos);
			if(self::givesWay($block)){
				continue;
			}
			$reaction = self::reaction($block);
			if(!$needed && $reaction !== self::REACT_MOVE){
				continue; // nothing holds on to it
			}
			if($reaction === self::REACT_BLOCK){
				return null;
			}
			if($reaction === self::REACT_BREAK){
				$destroyed[$key] = $pos;
				continue;
			}
			$movedKeys[$key] = true;
			$moved[] = $pos;
			if(count($moved) > self::PUSH_LIMIT){
				return null;
			}
			// the block it moves into must move too
			$queue[] = [$pos->getSide($direction), true];
			if(self::isStickyBlock($block)){
				foreach(Facing::ALL as $side){
					if($side === $direction){
						continue;
					}
					$next = $pos->getSide($side);
					if($world->isInWorld($next->getFloorX(), $next->getFloorY(), $next->getFloorZ()) && self::sticksTogether($block, $world->getBlock($next))){
						$queue[] = [$next, false];
					}
				}
			}
		}
		return [$moved, array_values($destroyed)];
	}

	/**
	 * Turns the blocks into moving blocks at their new place. The piston puts them down when the move is over.
	 * @param Vector3[] $moved
	 * @param Vector3[] $destroyed
	 */
	private function move(array $moved, array $destroyed, int $direction, bool $extending) : void{
		$world = $this->position->getWorld();
		foreach($destroyed as $pos){
			$tool = $world->getBlock($pos)->getBreakInfo()->getToolType() === BlockToolType::PICKAXE ? VanillaItems::DIAMOND_PICKAXE() : VanillaItems::AIR();
			$world->useBreakOn($pos, $tool, null, true);
			if($world->getBlock($pos)->getTypeId() !== BlockTypeIds::AIR){
				$world->setBlock($pos, VanillaBlocks::AIR());
			}
		}
		$movingBlock = ExtraVanillaBlocks::get("minecraft:moving_block");
		if(count($moved) === 0 || $movingBlock === null){
			return;
		}
		$cargo = [];
		foreach($moved as $i => $pos){
			$block = $world->getBlock($pos);
			$tile = $world->getTile($pos);
			$data = $spawnData = null;
			if($tile !== null){
				if($tile instanceof ChestTile){
					$tile->unpair();
				}
				$data = $tile->saveNBT();
				if($tile instanceof Spawnable){
					$target = $pos->getSide($direction);
					$spawnData = (clone $tile->getSpawnCompound())
						->setInt(Tile::TAG_X, $target->getFloorX())
						->setInt(Tile::TAG_Y, $target->getFloorY())
						->setInt(Tile::TAG_Z, $target->getFloorZ());
				}
			}
			$cargo[$i] = [$block, $data, $spawnData, RedstonePower::wasConsumerPowered($pos, $world)];
		}
		foreach($moved as $pos){
			$world->setBlock($pos, VanillaBlocks::AIR(), false);
			RedstonePower::forgetConsumer($pos, $world);
			VanillaObserver::forget($world, $pos);
		}
		$due = $world->getServer()->getTick() + self::MOVE_TICKS + 1;
		$targets = [];
		foreach($moved as $i => $pos){
			[$block, $data, $spawnData, $consumerPowered] = $cargo[$i];
			$target = $pos->getSide($direction);
			$targets[World::blockHash($target->getFloorX(), $target->getFloorY(), $target->getFloorZ())] = true;
			$world->setBlock($target, $movingBlock);
			$tile = $world->getTile($target);
			if($tile instanceof MovingBlockTile){
				$tile->setMoved($block, $data, $spawnData, $this->position, $extending, $consumerPowered, $due);
			}
			$world->showMovedBlockToJava($target, $block);
		}
		foreach($moved as $i => $pos){
			if(!isset($targets[World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())])){
				$world->setBlock($pos, VanillaBlocks::AIR());
			}
			if($cargo[$i][0] instanceof RedstoneSignalEmitter){
				$world->notifyRedstoneChange($pos);
			}
		}
	}

	/** Pushes everything that stands in the way of the head and the moved blocks half a block further. */
	private function pushEntities(PistonArmTile $tile, int $direction) : void{
		$world = $this->position->getWorld();
		$from = $tile->getHalves() * 0.5;
		[$dx, $dy, $dz] = Facing::OFFSET[$direction];
		$sources = [];
		foreach($tile->getAttached() as $pos){
			$moving = $world->getBlock($pos->getSide($direction));
			if(!$moving instanceof VanillaMovingBlock || ($movingTile = $moving->tile()) === null){
				continue;
			}
			$block = $movingTile->getMovedBlock();
			foreach($movingTile->getMovedCollisionBoxes() as $box){
				$sources[] = [$box->offsetCopy($pos->x, $pos->y, $pos->z), $block];
			}
		}
		if($tile->isExtended()){
			$sources[] = [AxisAlignedBB::one()->offset($this->position->x, $this->position->y, $this->position->z), null];
		}
		$pushed = [];
		foreach($sources as [$box, $block]){
			$box->offset($dx * $from, $dy * $from, $dz * $from);
			$swept = $box->addCoord($dx * 0.5, $dy * 0.5, $dz * 0.5);
			$honey = $block !== null && $dy === 0 && $block->getTypeId() !== BlockTypeIds::SLIME && self::isStickyBlock($block);
			$area = $honey ? $swept->addCoord(0, 0.1, 0) : $swept;
			foreach($world->getNearbyEntities($area) as $entity){
				// clients move their own player
				if($entity instanceof Player || $entity instanceof Painting || $entity->isClosed() || isset($pushed[$entity->getId()])){
					continue;
				}
				$bb = $entity->getBoundingBox();
				if(!$bb->intersectsWith($area, 0.001)){
					continue;
				}
				if($bb->intersectsWith($swept, 0.001)){
					$distance = match($direction){
						Facing::EAST => $swept->maxX - $bb->minX,
						Facing::WEST => $bb->maxX - $swept->minX,
						Facing::UP => $swept->maxY - $bb->minY,
						Facing::DOWN => $bb->maxY - $swept->minY,
						Facing::SOUTH => $swept->maxZ - $bb->minZ,
						default => $bb->maxZ - $swept->minZ,
					};
					$distance = min(1.01, $distance + 0.01); // gravity may have pulled it back a bit
				}else{
					$distance = 0.5; // carried by a honey block
				}
				$pushed[$entity->getId()] = true;
				$entity->pushByPiston($dx * $distance, $dy * $distance, $dz * $distance);
				if($block !== null && $block->getTypeId() === BlockTypeIds::SLIME && $tile->isExtended()){
					$motion = $entity->getMotion();
					$entity->setMotion(new Vector3(
						$dx === 0 ? $motion->x : $dx * self::SLIME_LAUNCH,
						$dy === 0 ? $motion->y : $dy * self::SLIME_LAUNCH,
						$dz === 0 ? $motion->z : $dz * self::SLIME_LAUNCH
					));
				}
			}
		}
	}

	public function onBreak(Item $item, ?Player $player = null, array &$returnedItems = []) : bool{
		$extended = $this->isExtended();
		$head = $this->position->getSide($this->getFacing());
		$result = parent::onBreak($item, $player, $returnedItems);
		if($extended && $this->position->getWorld()->getBlock($head) instanceof VanillaPistonArm){
			$this->position->getWorld()->setBlock($head, VanillaBlocks::AIR());
		}
		return $result;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [$this->asItem()];
	}
}
