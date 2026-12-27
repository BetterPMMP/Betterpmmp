<?php

/*
 * BetterPMMP - allow, deny and border blocks
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\block\Block;
use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\GenericBedrockBlock;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use function in_array;
use function microtime;

/**
 * Deny blocks forbid players to build above them, allow blocks permit it again (and permit it in adventure mode); the
 * highest one below counts. Border blocks close their column to players from the bottom to the sky. None of this is
 * meant for operators.
 */
final class BuildRights{
	private const ALLOW = "minecraft:allow";
	private const DENY = "minecraft:deny";
	private const BORDER = "minecraft:border_block";

	/** @var array<int, string>|null state id => block */
	private static ?array $states = null;
	/** Seconds until a chunk is searched for these blocks again */
	private const REMEMBER = 1.0;
	/** @var \WeakMap<Chunk, array{float, list<int>}>|null chunk => [when it was searched, its subchunks with such blocks] */
	private static ?\WeakMap $found = null;

	private function __construct(){
		//NOOP
	}

	/** @return array<int, string> */
	private static function states() : array{
		if(self::$states === null){
			self::$states = [];
			foreach([self::ALLOW, self::DENY, self::BORDER] as $name){
				$block = ExtraVanillaBlocks::get($name);
				foreach($block !== null ? $block->generateStatePermutations() : [] as $state){
					self::$states[$state->getStateId()] = $name;
				}
			}
		}
		return self::$states;
	}

	/**
	 * Subchunks (from the top) that have such blocks. Players ask this at every step, so walking may use what was found
	 * within the last second; building always looks again.
	 * @return list<int>
	 */
	private static function subChunks(Chunk $chunk, bool $fresh) : array{
		self::$found ??= new \WeakMap();
		$known = self::$found[$chunk] ?? null;
		$now = microtime(true);
		if(!$fresh && $known !== null && $now - $known[0] < self::REMEMBER){
			return $known[1];
		}
		$list = [];
		if(self::states() !== []){
			for($sub = Chunk::MAX_SUBCHUNK_INDEX; $sub >= Chunk::MIN_SUBCHUNK_INDEX; --$sub){
				$subChunk = $chunk->getSubChunk($sub);
				if(!$subChunk->isEmptyFast() && self::holdsAny($subChunk)){
					$list[] = $sub;
				}
			}
		}
		self::$found[$chunk] = [$now, $list];
		return $list;
	}

	private static function holdsAny(SubChunk $subChunk) : bool{
		foreach($subChunk->getBlockLayers() as $layer){
			foreach($layer->getPalette() as $state){
				if(isset(self::$states[$state])){
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Null: no such block has a say. The column is only looked at where the chunk has one of these blocks at all.
	 */
	public static function at(World $world, int $x, int $y, int $z) : ?bool{
		$chunk = $world->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
		if($chunk === null){
			return null;
		}
		$result = null;
		foreach(self::subChunks($chunk, true) as $sub){
			$subChunk = $chunk->getSubChunk($sub);
			for($dy = SubChunk::EDGE_LENGTH - 1; $dy >= 0; --$dy){
				$name = self::$states[$subChunk->getBlockStateId($x & Chunk::COORD_MASK, $dy, $z & Chunk::COORD_MASK)] ?? null;
				if($name === self::BORDER){
					return false;
				}
				if($name !== null && $result === null && ($sub << SubChunk::COORD_BIT_SIZE) + $dy < $y){
					$result = $name === self::ALLOW;
				}
			}
		}
		return $result;
	}

	public static function isExempt(Player $player) : bool{
		return $player->hasPermission(DefaultPermissions::ROOT_OPERATOR);
	}

	/** Whether a player may place or break a block here; null if no such block has a say. */
	public static function mayBuild(Player $player, World $world, int $x, int $y, int $z) : ?bool{
		$allowed = self::at($world, $x, $y, $z);
		return $allowed === null || self::isExempt($player) ? null : $allowed;
	}

	/** Blocks only operators may place or break; /give hands them out. */
	public static function isOperatorBlock(Block $block) : bool{
		return $block instanceof GenericBedrockBlock && in_array($block->getBedrockName(), [
			self::ALLOW, self::DENY, self::BORDER, "minecraft:jigsaw", "minecraft:structure_block",
			"minecraft:command_block", "minecraft:chain_command_block", "minecraft:repeating_command_block"
		], true);
	}

	public static function isBorder(World $world, int $x, int $z) : bool{
		$chunk = $world->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
		if($chunk === null){
			return false;
		}
		foreach(self::subChunks($chunk, false) as $sub){
			$subChunk = $chunk->getSubChunk($sub);
			for($dy = 0; $dy < SubChunk::EDGE_LENGTH; ++$dy){
				if((self::$states[$subChunk->getBlockStateId($x & Chunk::COORD_MASK, $dy, $z & Chunk::COORD_MASK)] ?? null) === self::BORDER){
					return true;
				}
			}
		}
		return false;
	}
}
