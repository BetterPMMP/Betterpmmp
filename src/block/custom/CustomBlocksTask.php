<?php

/*
 * BetterPMMP - tells a worker thread about the custom blocks.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\custom;

use pocketmine\scheduler\AsyncTask;
use function is_array;
use function json_decode;
use const JSON_THROW_ON_ERROR;

/** @internal */
final class CustomBlocksTask extends AsyncTask{

	/** @param string $definitions JSON list of {@link CustomBlockDefinition::toArray()} */
	public function __construct(private string $definitions){}

	public function onRun() : void{
		$decoded = json_decode($this->definitions, true, flags: JSON_THROW_ON_ERROR);
		foreach(is_array($decoded) ? $decoded : [] as $definition){
			CustomBlocks::add(new CustomBlock(CustomBlockDefinition::fromArray($definition)));
		}
	}
}
