<?php

/*
 * BetterPMMP - called before a connected AI uses a tool.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\event\server;

use pocketmine\ai\AiTool;
use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;

/**
 * Cancelling it refuses the call.
 */
class AiToolCallEvent extends ServerEvent implements Cancellable{
	use CancellableTrait;

	/** @param array<array-key, mixed> $arguments */
	public function __construct(
		private AiTool $tool,
		private array $arguments
	){}

	public function getTool() : AiTool{ return $this->tool; }

	/** @return array<array-key, mixed> as the AI sent them, not checked yet */
	public function getArguments() : array{ return $this->arguments; }
}
