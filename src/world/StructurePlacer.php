<?php

/*
 * BetterPMMP - builds structures where /place wants them
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\Wood;
use pocketmine\command\CommandSender;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use pocketmine\world\generator\vanilla\BlockWriter;
use pocketmine\world\generator\vanilla\Overworld;
use pocketmine\world\generator\vanilla\structure\JavaTemplate;
use pocketmine\world\generator\vanilla\structure\Structure;
use pocketmine\world\generator\vanilla\structure\StructureCanvas;
use pocketmine\world\generator\vanilla\structure\StructureContext;
use pocketmine\world\generator\vanilla\structure\StructureStart;
use pocketmine\world\generator\vanilla\structure\WorldStructures;
use pocketmine\world\generator\vanilla\VanillaEnd;
use pocketmine\world\generator\vanilla\VanillaNether;
use function array_keys;
use function array_map;
use function array_shift;
use function count;
use function hrtime;
use function max;
use function min;
use function mt_rand;

/**
 * Builds a structure in a world that exists already. A village or a trial chamber covers a hundred chunks and more,
 * so the work is spread over many ticks: load or generate the chunks, draw into copies of them, put the copies into
 * the world, let the inhabitants move in.
 */
final class StructurePlacer{
	/** Nanoseconds per tick */
	private const BUDGET = 15_000_000;
	/** structures being built at the same time */
	private const LIMIT = 8;

	/** @var list<self> */
	private static array $jobs = [];
	/** @var array<int, array<string, Structure>> dimension => name => structure */
	private static array $structures = [];

	private ChunkLoader $loader;
	private SimpleChunkManager $copies;
	/** @var array<int, bool> chunks to be loaded => whether their generation was requested */
	private array $missing = [];
	/** @var list<int> all chunks of the structure */
	private array $area;
	private bool $copied = false;
	/** @var list<int> chunks to be drawn */
	private array $toDraw;
	/** @var list<string> templates to be read before */
	private array $toRead;
	/** @var list<int> drawn chunks to be put into the world */
	private array $toApply = [];

	private function __construct(
		private World $world,
		private StructureStart $start,
		private string $name,
		private bool $inhabitants,
		private ?CommandSender $sender
	){
		$this->loader = new class implements ChunkLoader{};
		$this->copies = new SimpleChunkManager($world->getMinY(), $world->getMaxY());
		foreach([...$start->ground, ...$start->pieces] as $piece){
			for($x = $piece->minX >> Chunk::COORD_BIT_SIZE; $x <= $piece->maxX >> Chunk::COORD_BIT_SIZE; ++$x){
				for($z = $piece->minZ >> Chunk::COORD_BIT_SIZE; $z <= $piece->maxZ >> Chunk::COORD_BIT_SIZE; ++$z){
					$this->missing[World::chunkHash($x, $z)] = false;
				}
			}
		}
		$this->toDraw = $this->area = array_keys($this->missing);
		$this->toRead = array_map(strval(...), array_keys($this->start->templateNames));
	}

	/**
	 * The structures of all dimensions; one that several dimensions have comes in the kind of the given world.
	 * @return array<string, Structure>
	 */
	public static function structures(World $world) : array{
		if(self::$structures === []){
			foreach([
				DimensionIds::OVERWORLD => new Overworld(0, ""),
				DimensionIds::NETHER => new VanillaNether(0, ""),
				DimensionIds::THE_END => new VanillaEnd(0, ""),
			] as $dimension => $generator){
				foreach($generator->getStructureManager()->getStructures() as $structure){
					self::$structures[$dimension][$structure->getName()] = $structure;
				}
			}
		}
		$result = self::$structures[$world->getDimensionId()] ?? [];
		foreach(self::$structures as $structures){
			$result += $structures;
		}
		return $result;
	}

	/**
	 * What a layout has to know about a world: the real ground where there are chunks, otherwise what the generator is
	 * going to build there.
	 *
	 * @param int|null $biome pretend that this is the biome
	 */
	public static function context(World $world, ?int $biome = null) : StructureContext{
		$planned = WorldStructures::get($world)?->getContext();
		$fallback = $world->getSpawnLocation()->getFloorY() - 1;
		$heights = [];
		return new StructureContext($world->getSeed(),
			static function(int $x, int $y, int $z) use ($world, $planned, $biome) : int{
				if($biome !== null){
					return $biome;
				}
				$chunk = $world->loadChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
				return $chunk?->getBiomeId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK) ?? $planned?->biomeAt($x, $y, $z) ?? \pocketmine\data\bedrock\BiomeIds::PLAINS;
			},
			static function(int $x, int $z) use ($world, $planned, $fallback, &$heights) : int{
				if($planned !== null && $world->getDimensionId() === DimensionIds::NETHER){
					return $planned->heightAt($x, $z);
				}
				return $heights[$x . ":" . $z] ??= self::ground($world, $x, $z) ?? $planned?->heightAt($x, $z) ?? $fallback;
			}
		);
	}

	/** Highest ground of a column, below trees, plants and water; null if there is no chunk yet. */
	private static function ground(World $world, int $x, int $z) : ?int{
		$chunk = $world->loadChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
		if($chunk === null || !$chunk->isPopulated()){
			return null;
		}
		$registry = RuntimeBlockStateRegistry::getInstance();
		$lx = $x & Chunk::COORD_MASK;
		$lz = $z & Chunk::COORD_MASK;
		for($y = $chunk->getHighestBlockAt($lx, $lz) ?? $world->getMinY(); $y > $world->getMinY(); --$y){
			$block = $registry->fromStateId($chunk->getBlockStateId($lx, $y, $lz));
			if($block->isSolid() && !\pocketmine\world\generator\vanilla\VanillaTrees::isLeaves($block) && !$block instanceof Wood && !$block instanceof \pocketmine\block\VanillaPillarLog){
				return $y;
			}
		}
		return $world->getMinY();
	}

	/** Starts building; false if too many are being built already. The sender is told when it is ready. */
	public static function build(World $world, StructureStart $start, string $name, bool $inhabitants = true, ?CommandSender $sender = null) : bool{
		if(count(self::$jobs) >= self::LIMIT){
			return false;
		}
		self::$jobs[] = new self($world, $start, $name, $inhabitants, $sender);
		return true;
	}

	/** Called every server tick. */
	public static function tick(Server $server) : void{
		if(self::$jobs === []){
			return;
		}
		$job = array_shift(self::$jobs);
		if(!$job->world->isLoaded()){
			return;
		}
		if($job->work(hrtime(true) + self::BUDGET)){
			$job->finish();
		}else{
			self::$jobs[] = $job;
		}
	}

	/** Whether everything is built. */
	private function work(int $until) : bool{
		$waiting = false;
		foreach($this->missing as $hash => $requested){
			World::getXZ($hash, $x, $z);
			if(!$requested){
				if(hrtime(true) >= $until){
					return false;
				}
				$this->world->registerChunkLoader($this->loader, $x, $z);
				$this->missing[$hash] = true;
			}
			if($this->world->getChunk($x, $z)?->isPopulated() === true){
				unset($this->missing[$hash]);
			}else{
				$this->world->requestChunkPopulation($x, $z, $this->loader);
				$waiting = true;
			}
		}
		if($waiting || $this->missing !== []){
			return false;
		}
		if(!$this->copied){
			$this->copied = true;
			//the copies are made at once: something at the edge of a chunk may reach into the next one
			foreach($this->area as $hash){
				World::getXZ($hash, $x, $z);
				$chunk = $this->world->loadChunk($x, $z);
				if($chunk !== null){
					$this->copies->setChunk($x, $z, clone $chunk);
				}
			}
		}
		//reading a big template takes a while: one after the other instead of all of a chunk at once
		while($this->toRead !== []){
			if(hrtime(true) >= $until){
				return false;
			}
			JavaTemplate::get(array_shift($this->toRead));
		}
		while($this->toDraw !== []){
			if(hrtime(true) >= $until){
				return false;
			}
			$hash = array_shift($this->toDraw);
			World::getXZ($hash, $x, $z);
			if($this->copies->getChunk($x, $z) !== null){
				$this->draw($x, $z);
				$this->toApply[] = $hash;
			}
		}
		while($this->toApply !== []){
			if(hrtime(true) >= $until){
				return false;
			}
			World::getXZ(array_shift($this->toApply), $x, $z);
			$copy = $this->copies->getChunk($x, $z);
			if($copy !== null){
				self::replace($this->world, $x, $z, $copy);
			}
		}
		return true;
	}

	private function draw(int $chunkX, int $chunkZ) : void{
		$canvas = new StructureCanvas(new BlockWriter($this->copies), $chunkX, $chunkZ);
		$minX = $chunkX << Chunk::COORD_BIT_SIZE;
		$minZ = $chunkZ << Chunk::COORD_BIT_SIZE;
		foreach([...$this->start->ground, ...$this->start->pieces] as $piece){
			if($piece->intersectsColumn($minX, $minZ, $minX + 15, $minZ + 15)){
				$piece->draw($canvas);
			}
		}
	}

	private function finish() : void{
		if($this->inhabitants){
			StructureInhabitants::settleNow($this->world, $this->start);
		}
		foreach($this->area as $hash){
			World::getXZ($hash, $x, $z);
			$this->world->unregisterChunkLoader($this->loader, $x, $z);
		}
		if($this->sender !== null && (!$this->sender instanceof Player || $this->sender->isConnected())){
			$this->sender->sendMessage("Placed " . $this->name);
		}
	}

	private static function replace(World $world, int $x, int $z, Chunk $copy) : void{
		$copy->setLightPopulated(null);
		$world->unlockChunk($x, $z, null); //the result of a generator task that is still running would undo this
		$world->setChunk($x, $z, $copy);
	}

	/** How far a single feature may reach: sideways, down, up */
	private const FEATURE_REACH = [16, 20, 48];

	/**
	 * Builds something small (a tree, a geode) at once.
	 *
	 * @phpstan-param \Closure(BlockWriter, Random) : bool $feature
	 * @return bool|null whether it could grow here; null if the chunks around it are not loaded
	 */
	public static function feature(World $world, int $x, int $y, int $z, \Closure $feature) : ?bool{
		$copies = new SimpleChunkManager($world->getMinY(), $world->getMaxY());
		for($chunkX = ($x >> 4) - 1; $chunkX <= ($x >> 4) + 1; ++$chunkX){
			for($chunkZ = ($z >> 4) - 1; $chunkZ <= ($z >> 4) + 1; ++$chunkZ){
				$chunk = $world->getChunk($chunkX, $chunkZ);
				if($chunk === null || !$chunk->isPopulated()){
					return null;
				}
				$copies->setChunk($chunkX, $chunkZ, clone $chunk);
			}
		}
		$writer = new BlockWriter($copies);
		if(!$feature($writer, new Random(mt_rand()))){
			return false;
		}
		[$side, $down, $up] = self::FEATURE_REACH;
		$registry = RuntimeBlockStateRegistry::getInstance();
		$changed = false;
		for($bx = $x - $side; $bx <= $x + $side; ++$bx){
			for($bz = $z - $side; $bz <= $z + $side; ++$bz){
				$old = $world->getChunk($bx >> 4, $bz >> 4);
				$new = $copies->getChunk($bx >> 4, $bz >> 4);
				if($old === null || $new === null){
					continue;
				}
				for($by = max($world->getMinY(), $y - $down); $by <= min($world->getMaxY() - 1, $y + $up); ++$by){
					$state = $new->getBlockStateId($bx & 15, $by, $bz & 15);
					if($state !== $old->getBlockStateId($bx & 15, $by, $bz & 15)){
						$world->setBlockAt($bx, $by, $bz, $registry->fromStateId($state), false);
						$changed = true;
					}
				}
			}
		}
		return $changed;
	}
}
