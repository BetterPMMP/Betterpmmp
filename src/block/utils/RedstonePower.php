<?php

declare(strict_types=1);

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\Button;
use pocketmine\block\Lever;
use pocketmine\block\Redstone;
use pocketmine\block\RedstoneComparator;
use pocketmine\block\RedstoneRepeater;
use pocketmine\block\RedstoneTorch;
use pocketmine\block\RedstoneWire;
use pocketmine\block\SimplePressurePlate;
use pocketmine\block\WeightedPressurePlate;
use pocketmine\inventory\Inventory;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function count;
use function floor;
use function intdiv;
use function max;
use function min;

/**
 * BetterPMMP's server-side signal rules. Sides are always OUTPUT directions.
 * Diode getFacing() points towards the input, as encoded by Bedrock's state.
 * No recursive conduction: a solid block only relays a direct strong signal.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */
final class RedstonePower{

	/**
	 * Last observed powered state of consumers whose Bedrock block state has no
	 * "powered" bit (doors, trapdoors, fence gates, note blocks). Needed for
	 * vanilla edge behaviour: only a change of the input toggles the block, so a
	 * hand-opened door is not slammed shut by an unrelated neighbour update.
	 * Keyed by world id, then block hash. Only powered entries are stored.
	 * @var bool[][]
	 * @phpstan-var array<int, array<int, true>>
	 */
	private static array $poweredConsumers = [];

	/**
	 * Records the current input state of a consumer and returns whether it
	 * differs from the previously observed state (i.e. a rising or falling edge).
	 */
	public static function consumerEdge(Vector3 $pos, World $world, bool $powered) : bool{
		$worldId = $world->getId();
		$hash = World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		$was = isset(self::$poweredConsumers[$worldId][$hash]);
		if($powered){
			self::$poweredConsumers[$worldId][$hash] = true;
		}else{
			unset(self::$poweredConsumers[$worldId][$hash]);
		}
		return $was !== $powered;
	}

	/** Whether the consumer was powered when it was last checked. */
	public static function wasConsumerPowered(Vector3 $pos, World $world) : bool{
		return isset(self::$poweredConsumers[$world->getId()][World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())]);
	}

	public static function forgetConsumer(Vector3 $pos, World $world) : void{
		unset(self::$poweredConsumers[$world->getId()][World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())]);
	}

	/**
	 * Blocks that were triggered and act at their next block tick. A block tick alone is not enough: blocks with
	 * a tile also get one when they are placed and whenever their chunk is loaded.
	 * @var bool[][]
	 * @phpstan-var array<int, array<int, true>>
	 */
	private static array $triggered = [];

	/** The block at this position was triggered and acts after the delay. */
	public static function trigger(Vector3 $pos, World $world, int $delay) : void{
		self::$triggered[$world->getId()][World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())] = true;
		$world->scheduleDelayedBlockUpdate($pos, $delay);
	}

	/** Whether the block tick at this position belongs to a trigger. Clears it. */
	public static function takeTrigger(Vector3 $pos, World $world) : bool{
		$hash = World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		$triggered = isset(self::$triggered[$world->getId()][$hash]);
		unset(self::$triggered[$world->getId()][$hash]);
		return $triggered;
	}

	public static function forgetWorld(World $world) : void{
		unset(self::$poweredConsumers[$world->getId()], self::$triggered[$world->getId()]);
	}

	public static function isPowered(Block $receiver) : bool{
		return self::input($receiver) > 0;
	}

	public static function isConductor(Block $block) : bool{
		// This matches this core's wire geometry. Per-block Bedrock exceptions
		// (some transparent / special full cubes) still need a conformance pass.
		return $block->isFullCube() && !$block->isTransparent();
	}

	public static function at(World $world, Vector3 $pos) : ?Block{
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		return $world->isInWorld($x, $y, $z) && $world->isChunkLoaded($x >> 4, $z >> 4)
			? $world->getBlockAt($x, $y, $z) : null;
	}

	/**
	 * Whether a neighbour lies in a chunk that is not loaded. Its signal is unknown then, so the block keeps its
	 * state and waits with a block tick, which only runs once the neighbours are loaded.
	 */
	public static function waitsForChunk(Block $block) : bool{
		$pos = $block->getPosition();
		$world = $pos->getWorld();
		$x = $pos->getFloorX();
		$z = $pos->getFloorZ();
		if(
			$world->isChunkLoaded(($x - 1) >> 4, $z >> 4) && $world->isChunkLoaded(($x + 1) >> 4, $z >> 4) &&
			$world->isChunkLoaded($x >> 4, ($z - 1) >> 4) && $world->isChunkLoaded($x >> 4, ($z + 1) >> 4)
		){
			return false;
		}
		$world->scheduleDelayedBlockUpdate($pos, 1);
		return true;
	}

	public static function side(Block $block, int $side) : ?Block{
		$pos = $block->getPosition();
		return self::at($pos->getWorld(), $pos->getSide($side));
	}

	public static function weak(Block $source, int $towards, bool $includeWire = true) : int{
		if($source instanceof DirectionalRedstoneSource){
			return $source->getWeakPowerTowards($towards);
		}
		if($source instanceof Redstone){
			return 15;
		}
		if($source instanceof Lever){
			return $source->isActivated() ? 15 : 0;
		}
		if($source instanceof \pocketmine\block\DetectorRail){
			return $source->isActivated() ? 15 : 0;
		}
		if($source instanceof Button || $source instanceof SimplePressurePlate){
			return $source->isPressed() ? 15 : 0;
		}
		if($source instanceof RedstoneTorch){
			return $source->isLit() && $towards !== Facing::opposite($source->getFacing()) ? 15 : 0;
		}
		if($source instanceof RedstoneRepeater){
			return $source->isPowered() && $towards === Facing::opposite($source->getFacing()) ? 15 : 0;
		}
		if($source instanceof RedstoneComparator){
			return $towards === Facing::opposite($source->getFacing()) ? $source->getOutputSignalStrength() : 0;
		}
		if($source instanceof RedstoneWire){
			if(!$includeWire || $towards === Facing::UP){
				return 0;
			}
			return $towards === Facing::DOWN || $source->getConnection($towards) !== RedstoneWireConnectionType::NONE
				? $source->getOutputSignalStrength() : 0;
		}
		return $source instanceof AnalogRedstoneSignalEmitter ? $source->getOutputSignalStrength() : 0;
	}

	/** Input into a solid block; includeWire=false asks for strong power only. */
	public static function intoConductor(Block $source, int $towards, bool $includeWire = true) : int{
		if($source instanceof DirectionalRedstoneSource){
			return $source->getStrongPowerTowards($towards);
		}
		if($source instanceof Lever){
			return $towards === Facing::opposite($source->getFacing()->getFacing()) && $source->isActivated() ? 15 : 0;
		}
		if($source instanceof Button){
			return $towards === Facing::opposite($source->getFacing()) && $source->isPressed() ? 15 : 0;
		}
		if($source instanceof SimplePressurePlate || $source instanceof WeightedPressurePlate){
			return $towards === Facing::DOWN ? self::weak($source, $towards, $includeWire) : 0;
		}
		if($source instanceof RedstoneTorch){
			return $towards === Facing::UP && $source->isLit() ? 15 : 0;
		}
		if($source instanceof \pocketmine\block\DetectorRail){
			return $towards === Facing::DOWN && $source->isActivated() ? 15 : 0;
		}
		if($source instanceof RedstoneWire){
			return self::weak($source, $towards, $includeWire);
		}
		if($source instanceof RedstoneRepeater || $source instanceof RedstoneComparator){
			return self::weak($source, $towards, $includeWire);
		}
		return 0;
	}

	public static function conductorInput(Block $block, bool $includeWire = true) : int{
		$power = 0;
		if(self::isConductor($block)){
			foreach(Facing::ALL as $face){
				$other = self::side($block, $face);
				if($other !== null){
					$power = max($power, self::intoConductor($other, Facing::opposite($face), $includeWire));
				}
			}
		}
		return $power;
	}

	public static function fromSide(Block $receiver, int $side, bool $includeWire = true) : int{
		$source = self::side($receiver, $side);
		if($source === null){
			return 0;
		}
		$power = self::weak($source, Facing::opposite($side), $includeWire);
		return max($power, self::conductorInput($source, $includeWire));
	}

	public static function input(Block $receiver, bool $includeWire = true) : int{
		$power = 0;
		foreach(Facing::ALL as $face){
			$power = max($power, self::fromSide($receiver, $face, $includeWire));
		}
		return $power;
	}

	public static function wireInput(RedstoneWire $wire) : int{
		// Excluding all wire-derived strong power prevents a wire powering its
		// own support block and then reading that power back forever.
		$power = self::input($wire, false);
		$above = self::side($wire, Facing::UP);
		foreach(Facing::HORIZONTAL as $side){
			$neighbour = self::side($wire, $side);
			if($neighbour === null){
				continue;
			}
			$candidates = [$neighbour];
			if($above !== null && !self::isConductor($above)){
				$candidates[] = self::side($neighbour, Facing::UP);
			}
			if(!self::isConductor($neighbour)){
				$candidates[] = self::side($neighbour, Facing::DOWN);
			}
			foreach($candidates as $other){
				if($other instanceof RedstoneWire){
					$power = max($power, $other->getOutputSignalStrength() - 1);
				}
			}
		}
		return $power;
	}

	public static function diodeInput(RedstoneRepeater|RedstoneComparator $diode) : int{
		$rear = self::side($diode, $diode->getFacing());
		return $rear instanceof RedstoneWire ? $rear->getOutputSignalStrength() : self::fromSide($diode, $diode->getFacing());
	}

	public static function diodeSideInput(RedstoneRepeater|RedstoneComparator $diode, bool $lockingOnly = false) : int{
		$power = 0;
		foreach([false, true] as $clockwise){
			$side = Facing::rotateY($diode->getFacing(), $clockwise);
			$other = self::side($diode, $side);
			if($other instanceof RedstoneRepeater || $other instanceof RedstoneComparator){
				$power = max($power, self::weak($other, Facing::opposite($side)));
			}elseif(!$lockingOnly && $other instanceof RedstoneWire){
				$power = max($power, $other->getOutputSignalStrength());
			}elseif(!$lockingOnly && $other instanceof Redstone){
				$power = 15;
			}
		}
		return $power;
	}

	public static function comparatorOutput(int $rear, int $side, bool $subtract) : int{
		return $subtract ? max(0, $rear - $side) : ($rear >= $side ? $rear : 0);
	}

	public static function inventorySignal(Inventory $inventory) : int{
		if($inventory->getSize() === 0){
			return 0;
		}
		$fullness = 0.0;
		foreach($inventory->getContents() as $item){
			if(!$item->isNull()){
				$fullness += min(1.0, $item->getCount() / max(1, min($inventory->getMaxStackSize(), $item->getMaxStackSize())));
			}
		}
		return $fullness > 0 ? min(15, 1 + (int) floor(14 * $fullness / $inventory->getSize() + 1.0e-10)) : 0;
	}

	/**
	 * What a comparator reads from a block behind it: containers by fullness, and the vanilla
	 * signals of cake, cauldron, composter, beehive, end portal frame, jukebox, lectern,
	 * respawn anchor and item frame. Null if the block has no such signal.
	 */
	public static function analogSignal(Block $block) : ?int{
		$tile = $block->getPosition()->getWorld()->getTile($block->getPosition());
		if($tile instanceof \pocketmine\block\tile\Container){
			return self::inventorySignal($tile->getInventory());
		}
		return match(true){
			$block instanceof \pocketmine\block\Cake => (\pocketmine\block\Cake::MAX_BITES + 1 - $block->getBites()) * 2,
			$block instanceof \pocketmine\block\FillableCauldron => intdiv($block->getFillLevel() + 1, 2),
			$block instanceof \pocketmine\block\Cauldron => 0,
			$block instanceof \pocketmine\block\VanillaComposter => min(8, $block->getLevel()),
			$block instanceof \pocketmine\block\VanillaBeehive => min(5, $block->getHoneyLevel()),
			$block instanceof \pocketmine\block\EndPortalFrame => $block->hasEye() ? 15 : 0,
			$block instanceof \pocketmine\block\Jukebox => self::recordSignal($block->getRecord()),
			$block instanceof \pocketmine\block\Lectern => self::lecternSignal($block),
			$block instanceof \pocketmine\block\RespawnAnchor => intdiv($block->getCharges() * 15, 4),
			$block instanceof \pocketmine\block\VanillaSculkSensor => $block->getLastFrequency(),
			$block instanceof \pocketmine\block\ItemFrame => $block->getFramedItem() !== null && !$block->getFramedItem()->isNull() ? $block->getItemRotation() + 1 : 0,
			default => null,
		};
	}

	private static function recordSignal(?\pocketmine\item\Record $record) : int{
		if($record === null){
			return 0;
		}
		return match($record->getRecordType()){
			RecordType::DISK_13 => 1,
			RecordType::DISK_CAT => 2,
			RecordType::DISK_BLOCKS => 3,
			RecordType::DISK_CHIRP => 4,
			RecordType::DISK_FAR => 5,
			RecordType::DISK_MALL => 6,
			RecordType::DISK_MELLOHI => 7,
			RecordType::DISK_STAL => 8,
			RecordType::DISK_STRAD, RecordType::DISK_LAVA_CHICKEN => 9,
			RecordType::DISK_WARD, RecordType::DISK_TEARS => 10,
			RecordType::DISK_11, RecordType::DISK_CREATOR_MUSIC_BOX => 11,
			RecordType::DISK_WAIT, RecordType::DISK_CREATOR => 12,
			RecordType::DISK_PIGSTEP, RecordType::DISK_PRECIPICE => 13,
			RecordType::DISK_OTHERSIDE, RecordType::DISK_RELIC => 14,
			RecordType::DISK_5 => 15,
			default => 1,
		};
	}

	private static function lecternSignal(\pocketmine\block\Lectern $lectern) : int{
		$book = $lectern->getBook();
		if($book === null){
			return 0;
		}
		$pages = count($book->getPages());
		if($pages <= 1){
			return 15;
		}
		$page = max(0, min($pages - 1, $lectern->getViewedPage()));
		return (int) floor($page / ($pages - 1) * 14) + 1;
	}
}
