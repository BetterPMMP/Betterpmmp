<?php

/*
 * BetterPMMP - one achievement.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\achievement;

use function str_starts_with;
use function strtolower;

final class Achievement{

	/**
	 * @param string $id    lowercase name, plugins should use "myplugin:name"
	 * @param int    $goal  how often the thing has to be done
	 */
	public function __construct(
		public readonly string $id,
		private readonly string $title,
		private readonly string $description,
		public readonly int $goal = 1,
		private readonly ?string $titleDe = null,
		private readonly ?string $descriptionDe = null
	){
		if($id === "" || $goal < 1){
			throw new \InvalidArgumentException("An achievement needs an id and a goal of at least 1");
		}
	}

	public function getTitle(string $locale = "en_US") : string{
		return self::isGerman($locale) ? $this->titleDe ?? $this->title : $this->title;
	}

	public function getDescription(string $locale = "en_US") : string{
		return self::isGerman($locale) ? $this->descriptionDe ?? $this->description : $this->description;
	}

	public static function isGerman(string $locale) : bool{
		return str_starts_with(strtolower($locale), "de");
	}
}
