<?php

/*
 * BetterPMMP - switches of /mobevent
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Server;
use pocketmine\world\format\io\data\BaseNbtWorldData;
use function in_array;

/**
 * Which mob events may happen: pillager patrols, wandering traders, the ender dragon. The game keeps them in the
 * level.dat of the save, which holds all dimensions; here that is the one of the default world.
 */
final class MobEvents{
	public const ALL = "events_enabled";
	public const PATROLS = "minecraft:pillager_patrols_event";
	public const TRADER = "minecraft:wandering_trader_event";
	public const DRAGON = "minecraft:ender_dragon_event";
	public const NAMES = [self::PATROLS, self::TRADER, self::DRAGON, self::ALL];

	private const TAG = "mobevents";

	public static function exists(string $event) : bool{
		return in_array($event, self::NAMES, true);
	}

	/** The switch of one event as it is set, whatever {@link self::ALL} says. */
	public static function get(Server $server, string $event) : bool{
		$tag = self::data($server)?->getCompoundTag()->getTag(self::TAG);
		$value = $tag instanceof CompoundTag ? $tag->getTag($event) : null;
		return !$value instanceof ByteTag || $value->getValue() !== 0;
	}

	public static function set(Server $server, string $event, bool $value) : bool{
		$data = self::data($server);
		if($data === null){
			return false;
		}
		$root = $data->getCompoundTag();
		$tag = $root->getTag(self::TAG);
		if(!$tag instanceof CompoundTag){
			$root->setTag(self::TAG, $tag = CompoundTag::create());
		}
		$tag->setByte($event, $value ? 1 : 0);
		return true;
	}

	/** Whether an event may happen now. */
	public static function allowed(Server $server, string $event) : bool{
		return self::get($server, $event) && self::get($server, self::ALL);
	}

	private static function data(Server $server) : ?BaseNbtWorldData{
		$data = $server->getWorldManager()->getDefaultWorld()?->getProvider()->getWorldData();
		return $data instanceof BaseNbtWorldData ? $data : null;
	}
}
