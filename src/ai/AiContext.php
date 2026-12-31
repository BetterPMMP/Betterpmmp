<?php

/*
 * BetterPMMP - what a tool works with during one call.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\Server;
use pocketmine\world\ChunkLoader;
use pocketmine\world\World;
use function hrtime;

final class AiContext{
	/** yielded by a tool that waits for something: go on in the next tick */
	public const WAIT = "wait";
	/** seconds a tool waits for terrain */
	private const PATIENCE = 40;

	private ChunkLoader $loader;
	/** @var list<array{World, int, int}> */
	private array $loaded = [];
	/** @var array<int, AiEdit> world ID => changes */
	private array $edits = [];

	public function __construct(
		public readonly Server $server,
		private AiServer $ai,
		private string $label
	){
		$this->loader = new class implements ChunkLoader{};
	}

	/** Changes made with the result can be undone together. */
	public function edit(World $world) : AiEdit{
		if(!$this->ai->mayChange($world)){
			throw new AiToolException("World \"" . $world->getFolderName() . "\" is protected: the owner of the server has not listed it under ai-connection -> worlds");
		}
		return $this->edits[$world->getId()] ??= new AiEdit($world, $this->label);
	}

	public function maxBlocks() : int{ return $this->ai->maxBlocks; }

	public function getAi() : AiServer{ return $this->ai; }

	/**
	 * Loads the chunks of a box. Missing terrain is generated or, for tools that only look, reported.
	 *
	 * @return \Generator<int, mixed, mixed, void>
	 */
	public function load(World $world, AiBox $box, bool $generate) : \Generator{
		yield from $this->loadChunks($world, $box->minX >> 4, $box->minZ >> 4, $box->maxX >> 4, $box->maxZ >> 4, $generate);
	}

	/** @return \Generator<int, mixed, mixed, void> */
	public function loadChunks(World $world, int $x1, int $z1, int $x2, int $z2, bool $generate = true) : \Generator{
		$until = hrtime(true) + self::PATIENCE * 1_000_000_000;
		for($x = $x1; $x <= $x2; ++$x){
			for($z = $z1; $z <= $z2; ++$z){
				$world->registerChunkLoader($this->loader, $x, $z);
				$this->loaded[] = [$world, $x, $z];
				yield;
				while($world->getChunk($x, $z)?->isPopulated() !== true){
					if(!$generate){
						throw new AiToolException("There is no terrain yet around " . ($x << 4) . ", " . ($z << 4) . ": nobody has been there");
					}
					if(!$world->isLoaded()){
						throw new AiToolException("The world was unloaded");
					}
					if(hrtime(true) > $until){
						throw new AiToolException("Generating the terrain takes too long, try again in a moment");
					}
					$world->requestChunkPopulation($x, $z, $this->loader);
					yield self::WAIT;
				}
			}
		}
	}

	/** Called at the end, also after errors. */
	public function finish() : void{
		foreach($this->edits as $edit){
			$edit->finish();
			$this->ai->remember($edit);
		}
		foreach($this->loaded as [$world, $x, $z]){
			if($world->isLoaded()){
				$world->unregisterChunkLoader($this->loader, $x, $z);
			}
		}
		$this->edits = $this->loaded = [];
	}
}
