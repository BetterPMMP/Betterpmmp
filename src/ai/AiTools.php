<?php

/*
 * BetterPMMP - the list of tools, also for plugins.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use function ksort;

/**
 * Plugins add their own tools in onEnable():
 *
 *     AiTools::register(new AiTool("arena_reset", "Resets an arena", AiLevel::BUILD,
 *         ["arena" => ["type" => "string"]], ["arena"],
 *         fn(AiArguments $args, AiContext $context) => $this->reset($args->string("arena")), $this));
 */
final class AiTools{
	/** @var array<string, AiTool> */
	private static array $tools = [];

	/** @throws \InvalidArgumentException if there is an active tool with this name */
	public static function register(AiTool $tool) : void{
		if(self::get($tool->name) !== null){
			throw new \InvalidArgumentException("There is already a tool \"" . $tool->name . "\"");
		}
		self::$tools[$tool->name] = $tool;
	}

	public static function unregister(string $name) : void{
		unset(self::$tools[$name]);
	}

	public static function get(string $name) : ?AiTool{
		$tool = self::$tools[$name] ?? null;
		return $tool === null || $tool->plugin?->isEnabled() === false ? null : $tool;
	}

	/** @return list<AiTool> what may be used at this level, sorted by name */
	public static function allowed(AiLevel $level) : array{
		ksort(self::$tools);
		$result = [];
		foreach(self::$tools as $name => $_){
			$tool = self::get((string) $name);
			if($tool !== null && $level->allows($tool->level)){
				$result[] = $tool;
			}
		}
		return $result;
	}
}
