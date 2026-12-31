<?php

/*
 * BetterPMMP - how much a connected AI may do.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

enum AiLevel : int{
	/** look at worlds, players and the log */
	case READ = 1;
	/** change worlds as well (everything can be undone) */
	case BUILD = 2;
	/** run commands and create worlds as well */
	case FULL = 3;

	public static function fromName(string $name) : ?self{
		return match(\strtolower($name)){
			"read" => self::READ,
			"build" => self::BUILD,
			"full" => self::FULL,
			default => null,
		};
	}

	public function allows(self $needed) : bool{
		return $this->value >= $needed->value;
	}
}
