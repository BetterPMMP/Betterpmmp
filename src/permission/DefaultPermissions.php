<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\permission;

use pocketmine\lang\KnownTranslationParameterInfo;
use pocketmine\lang\Translatable;
use pocketmine\permission\DefaultPermissionNames as Names;
use pocketmine\utils\AssumptionFailedError;
use function count;
use function preg_last_error_msg;
use function preg_replace;

abstract class DefaultPermissions{
	public const ROOT_CONSOLE = Names::GROUP_CONSOLE;
	public const ROOT_OPERATOR = Names::GROUP_OPERATOR;
	public const ROOT_USER = Names::GROUP_USER;

	/**
	 * @param Permission[] $grantedBy
	 * @param Permission[] $deniedBy
	 */
	public static function registerPermission(Permission $candidate, array $grantedBy = [], array $deniedBy = []) : Permission{
		foreach($grantedBy as $permission){
			$permission->addChild($candidate->getName(), true);
		}
		foreach($deniedBy as $permission){
			$permission->addChild($candidate->getName(), false);
		}
		PermissionManager::getInstance()->addPermission($candidate);

		return PermissionManager::getInstance()->getPermission($candidate->getName());
	}

	/**
	 * @param Permission[] $grantedBy
	 */
	private static function registerNoArgsDesc(string $permission, array $grantedBy) : Permission{
		$translationKey = preg_replace("/^pocketmine\./", "pocketmine.permission.", $permission) ?? throw new AssumptionFailedError(preg_last_error_msg());
		$parameters = KnownTranslationParameterInfo::TABLE[$translationKey] ?? null;
		if($parameters === null){
			throw new \InvalidArgumentException("Expected translation key $translationKey not defined");
		}
		if(count($parameters) !== 0){
			throw new \InvalidArgumentException("Cannot use this function to register a permission with a parameterisable description string");
		}
		$translatable = new Translatable($translationKey);
		return self::registerPermission(new Permission($permission, $translatable), $grantedBy);
	}

	public static function registerCorePermissions() : void{
		$consoleRoot = self::registerNoArgsDesc(self::ROOT_CONSOLE, []);
		$operatorRoot = self::registerNoArgsDesc(self::ROOT_OPERATOR, [$consoleRoot]);
		$everyoneRoot = self::registerNoArgsDesc(self::ROOT_USER, [$operatorRoot]);
		//BetterPMMP: permissions without a core translation key get a plain description
		self::registerPermission(new Permission(Names::COMMAND_WEATHER, "Allows the user to change the weather"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CLONE, "Allows the user to clone blocks"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SCOREBOARD, "Allows the user to change the scoreboard"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_EXECUTE, "Allows the user to run commands as other entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TAG, "Allows the user to manage entity tags"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_FUNCTION, "Allows the user to run function files"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_DAYLOCK, "Allows the user to lock the day-night cycle"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_STOPSOUND, "Allows the user to stop sounds"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_DAMAGE, "Allows the user to damage entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_LOCATE, "Allows the user to locate structures"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SPREADPLAYERS, "Allows the user to spread entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_RIDE, "Allows the user to make entities ride"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_FOG, "Allows the user to change fog settings"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_HUD, "Allows the user to hide parts of the HUD"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CAMERA, "Allows the user to send camera instructions"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SCHEDULE, "Allows the user to schedule functions"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TICKINGAREA, "Allows the user to manage ticking areas"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_AI, "Allows the user to control the AI connection"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_STRUCTURE, "Allows the user to save and load structures"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_GAMERULE, "Allows the user to change game rules"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SETBLOCK, "Allows the user to change a block"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_FILL, "Allows the user to fill an area with blocks"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SUMMON, "Allows the user to summon entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TELLRAW, "Allows the user to send JSON messages"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_PLAYSOUND, "Allows the user to play sounds"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TESTFOR, "Allows the user to test for entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TESTFORBLOCK, "Allows the user to test for a block"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TESTFORBLOCKS, "Allows the user to compare two areas"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CLEARSPAWNPOINT, "Allows the user to remove the spawn point of players"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_PLAYANIMATION, "Allows the user to play animations on entities"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_INPUTPERMISSION, "Allows the user to lock the controls of players"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_REPLACEITEM, "Allows the user to replace items in inventories"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_LOOT, "Allows the user to create loot"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_RECIPE, "Allows the user to unlock recipes for players"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_ACHIEVEMENTS, "Allows the user to see their own achievements"), [$everyoneRoot]);
		self::registerPermission(new Permission(Names::COMMAND_ACHIEVEMENTS_OTHER, "Allows the user to see, give and take the achievements of others"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_PLACE, "Allows the user to place structures and features"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CHANGESETTING, "Allows the user to change settings of the running server"), [$consoleRoot]);
		self::registerPermission(new Permission(Names::COMMAND_PERMISSION, "Allows the user to list, reload and set operators"), [$consoleRoot]);
		self::registerPermission(new Permission(Names::COMMAND_PACKSTACK, "Allows the user to list the packs of the server"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_MUSIC, "Allows the user to control the music"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_DIALOGUE, "Allows the user to open and change NPC dialogues"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_MOBEVENT, "Allows the user to switch mob events on and off"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_EVENT, "Allows the user to trigger entity events"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SCRIPTEVENT, "Allows the user to send script events to plugins"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_AIMASSIST, "Allows the user to control aim assist"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CONTROLSCHEME, "Allows the user to set control schemes"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_CAMERASHAKE, "Allows the user to shake cameras"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_TITLERAW, "Allows the user to show titles with JSON messages"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SETMAXPLAYERS, "Allows the user to change the maximum number of players"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_RELOAD, "Allows the user to reload function and dialogue files"), [$operatorRoot]);
		self::registerPermission(new Permission(Names::COMMAND_SWAPHANDS, "Allows the user to swap the items in both hands"), [$everyoneRoot]);

		self::registerNoArgsDesc(Names::COMMAND_DUMPMEMORY, [$consoleRoot]);

		foreach([
			Names::BROADCAST_ADMIN,
			Names::COMMAND_BAN_IP,
			Names::COMMAND_BAN_LIST,
			Names::COMMAND_BAN_PLAYER,
			Names::COMMAND_CLEAR_OTHER,
			Names::COMMAND_DEFAULTGAMEMODE,
			Names::COMMAND_DIFFICULTY,
			Names::COMMAND_EFFECT_OTHER,
			Names::COMMAND_EFFECT_SELF,
			Names::COMMAND_ENCHANT_OTHER,
			Names::COMMAND_ENCHANT_SELF,
			Names::COMMAND_GAMEMODE_OTHER,
			Names::COMMAND_GAMEMODE_SELF,
			Names::COMMAND_GC,
			Names::COMMAND_GIVE_OTHER,
			Names::COMMAND_GIVE_SELF,
			Names::COMMAND_KICK,
			Names::COMMAND_KILL_OTHER,
			Names::COMMAND_LIST,
			Names::COMMAND_OP_GIVE,
			Names::COMMAND_OP_TAKE,
			Names::COMMAND_PARTICLE,
			Names::COMMAND_PLUGINS,
			Names::COMMAND_SAVE_DISABLE,
			Names::COMMAND_SAVE_ENABLE,
			Names::COMMAND_SAVE_PERFORM,
			Names::COMMAND_SAY,
			Names::COMMAND_SEED,
			Names::COMMAND_SETWORLDSPAWN,
			Names::COMMAND_SPAWNPOINT_OTHER,
			Names::COMMAND_SPAWNPOINT_SELF,
			Names::COMMAND_STATUS,
			Names::COMMAND_STOP,
			Names::COMMAND_TELEPORT_OTHER,
			Names::COMMAND_TELEPORT_SELF,
			Names::COMMAND_TIME_ADD,
			Names::COMMAND_TIME_QUERY,
			Names::COMMAND_TIME_SET,
			Names::COMMAND_TIME_START,
			Names::COMMAND_TIME_STOP,
			Names::COMMAND_TIMINGS,
			Names::COMMAND_TITLE_OTHER,
			Names::COMMAND_TITLE_SELF,
			Names::COMMAND_TRANSFERSERVER,
			Names::COMMAND_UNBAN_IP,
			Names::COMMAND_UNBAN_PLAYER,
			Names::COMMAND_WHITELIST_ADD,
			Names::COMMAND_WHITELIST_DISABLE,
			Names::COMMAND_WHITELIST_ENABLE,
			Names::COMMAND_WHITELIST_LIST,
			Names::COMMAND_WHITELIST_RELOAD,
			Names::COMMAND_WHITELIST_REMOVE,
			Names::COMMAND_XP_OTHER,
			Names::COMMAND_XP_SELF,
		] as $permission){
			self::registerNoArgsDesc($permission, [$operatorRoot]);
		}

		foreach([
			Names::COMMAND_KILL_SELF,
			Names::COMMAND_ME,
			Names::COMMAND_HELP,
			Names::BROADCAST_USER,
			Names::COMMAND_CLEAR_SELF,
			Names::COMMAND_TELL,
			Names::COMMAND_VERSION,
		] as $permission){
			self::registerNoArgsDesc($permission, [$everyoneRoot]);
		}
	}
}
