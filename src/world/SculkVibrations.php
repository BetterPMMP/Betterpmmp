<?php

/*
 * BetterPMMP - vibrations and sculk sensors.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\block\GenericBedrockBlock;
use pocketmine\block\Block;
use pocketmine\block\Carpet;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaSculkSensor;
use pocketmine\block\Wool;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use function ceil;
use function floor;
use function max;
use function sqrt;

/**
 * Vanilla vibrations: walking (not sneaking), breaking and placing blocks,
 * hits and landing projectiles make vibrations. A sculk sensor within 8
 * blocks (16 for calibrated ones) picks the closest one up and gives a
 * redstone signal of 15 minus the distance scaled to its range.
 */
final class SculkVibrations{

	/** @var array<int, true>|null */
	private static ?array $sensorStates = null;
	/** @var array<int, Vector3> player id => position at the last step check */
	private static array $lastSteps = [];

	private static function isSensorState(int $id) : bool{
		if(self::$sensorStates === null){
			self::$sensorStates = [];
			foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $stateId => $state){
				if($state instanceof VanillaSculkSensor){
					self::$sensorStates[$stateId] = true;
				}
			}
		}
		return isset(self::$sensorStates[$id]);
	}

	/** Footsteps: every 10 ticks a player who walked on the ground without sneaking vibrates. */
	public static function tick(World $world) : void{
		if($world->getServer()->getTick() % 10 !== 0){
			return;
		}
		foreach($world->getPlayers() as $player){
			$pos = $player->getPosition();
			$last = self::$lastSteps[$player->getId()] ?? null;
			self::$lastSteps[$player->getId()] = $pos->asVector3();
			if($last === null || $player->isSneaking() || $player->isSpectator() || !$player->isOnGround() || $last->distanceSquared($pos) < 0.25 || self::walksOnWool($world, $pos)){
				continue;
			}
			self::emit($world, $pos);
		}
	}

	/** Wool between the source and the sensor swallows the vibration. */
	private static function isMuffled(World $world, Vector3 $from, Vector3 $to) : bool{
		$steps = (int) ceil(sqrt($from->distanceSquared($to)) * 4);
		for($i = 1; $i < $steps; ++$i){
			$part = $i / $steps;
			$x = (int) floor($from->x + ($to->x - $from->x) * $part);
			$y = (int) floor($from->y + ($to->y - $from->y) * $part);
			$z = (int) floor($from->z + ($to->z - $from->z) * $part);
			if($x === $from->getFloorX() && $y === $from->getFloorY() && $z === $from->getFloorZ()){
				continue; //the block that made the vibration
			}
			if($world->isInWorld($x, $y, $z) && $world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) && $world->getBlockAt($x, $y, $z) instanceof Wool){
				return true;
			}
		}
		return false;
	}

	/** Wool and carpets are silent: steps on them, placing and breaking them. */
	public static function isSilent(Block $block) : bool{
		return $block instanceof Wool || $block instanceof Carpet;
	}

	private static function walksOnWool(World $world, Vector3 $feet) : bool{
		$x = $feet->getFloorX();
		$z = $feet->getFloorZ();
		$y = (int) floor($feet->y + 0.01);
		return self::isSilent($world->getBlockAt($x, $y, $z)) || ($world->isInWorld($x, $y - 1, $z) && self::isSilent($world->getBlockAt($x, $y - 1, $z)));
	}

	public static function forget(Player $player) : void{
		unset(self::$lastSteps[$player->getId()]);
	}

	/** Vibration frequencies like vanilla (what a comparator reads, what a calibrated sensor listens to). */
	public const STEP = 1;
	public const PROJECTILE_LAND = 2;
	public const ENTITY_DAMAGE = 7;
	public const BLOCK_OPEN = 10;
	public const BLOCK_DESTROY = 12;
	public const BLOCK_PLACE = 13;

	/**
	 * A vibration at a position: the nearest idle sensor in range activates. Calibrated sensors that get a
	 * redstone signal on their input side only listen to the frequency equal to that signal.
	 */
	public static function emit(World $world, Vector3 $at, int $frequency = self::STEP) : void{
		$best = null;
		$bestDistance = 0.0;
		$minCx = (int) floor($at->x - 16) >> Chunk::COORD_BIT_SIZE;
		$maxCx = (int) floor($at->x + 16) >> Chunk::COORD_BIT_SIZE;
		$minCz = (int) floor($at->z - 16) >> Chunk::COORD_BIT_SIZE;
		$maxCz = (int) floor($at->z + 16) >> Chunk::COORD_BIT_SIZE;
		for($cx = $minCx; $cx <= $maxCx; ++$cx){
			for($cz = $minCz; $cz <= $maxCz; ++$cz){
				if(!$world->isChunkLoaded($cx, $cz) || ($chunk = $world->getChunk($cx, $cz)) === null){
					continue;
				}
				foreach($chunk->getSubChunks() as $sy => $sub){
					if(($sy << 4) > $at->y + 16 || ($sy << 4) + 15 < $at->y - 16){
						continue;
					}
					$has = false;
					foreach($sub->getBlockLayers() as $layer){
						foreach($layer->getPalette() as $id){
							if(self::isSensorState($id)){
								$has = true;
								break 2;
							}
						}
					}
					if(!$has){
						continue;
					}
					for($bx = 0; $bx < 16; ++$bx){
						for($by = 0; $by < 16; ++$by){
							for($bz = 0; $bz < 16; ++$bz){
								if(!self::isSensorState($sub->getBlockStateId($bx, $by, $bz))){
									continue;
								}
								$pos = new Vector3(($cx << 4) + $bx, ($sy << 4) + $by, ($cz << 4) + $bz);
								$block = $world->getBlock($pos);
								if(!$block instanceof VanillaSculkSensor || !$block->isIdle() || !$block->listensTo($frequency)){
									continue;
								}
								$d = sqrt($pos->add(0.5, 0.5, 0.5)->distanceSquared($at));
								if($d <= $block->getRange() && ($best === null || $d < $bestDistance) && !self::isMuffled($world, $at, $pos->add(0.5, 0.5, 0.5))){
									$best = $block;
									$bestDistance = $d;
								}
							}
						}
					}
				}
			}
		}
		$best?->activate(max(1, 15 - (int) floor(15 * $bestDistance / $best->getRange())), $frequency);
	}
}
