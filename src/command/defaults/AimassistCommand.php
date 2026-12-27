<?php

/*
 * BetterPMMP - /aimassist
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\math\Vector2;
use pocketmine\network\mcpe\protocol\CameraAimAssistPacket;
use pocketmine\network\mcpe\protocol\CameraAimAssistPresetsPacket;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistActionType;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistCategory;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistCategoryPriorities;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistPreset;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistPresetExclusionDefinition;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistPresetsPacketOperation;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistTargetMode;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use function count;
use function strtolower;

final class AimassistCommand extends WorldEditingCommand{
	/** The only preset the server knows; it treats mobs before blocks. */
	public const DEFAULT_PRESET = "minecraft:aim_assist_default";
	private const DEFAULT_CATEGORY = "minecraft:default";

	/** @var \WeakMap<Player, true> players who got the presets */
	private \WeakMap $informed;

	public function __construct(){
		parent::__construct("aimassist", "Enables or disables aim assist.", "/aimassist <players: target> <set [x angle] [y angle] [max distance] [angle|distance] [preset id]|clear>");
		$this->setPermission(DefaultPermissionNames::COMMAND_AIMASSIST);
		$this->informed = new \WeakMap();
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[1] ?? "");
		if($action !== "set" && $action !== "clear"){
			throw new InvalidCommandSyntaxException();
		}
		$angle = new Vector2(0, 0);
		$distance = 0.0;
		$mode = CameraAimAssistTargetMode::ANGLE;
		if($action === "set"){
			$angle = new Vector2($this->boundedFloat($args[2] ?? "50", 10, 90), $this->boundedFloat($args[3] ?? "50", 10, 90));
			$distance = $this->boundedFloat($args[4] ?? "7", 1, 16);
			$mode = match(strtolower($args[5] ?? "angle")){
				"angle" => CameraAimAssistTargetMode::ANGLE,
				"distance" => CameraAimAssistTargetMode::DISTANCE,
				default => throw new InvalidCommandSyntaxException(),
			};
			if(strtolower($args[6] ?? self::DEFAULT_PRESET) !== self::DEFAULT_PRESET){
				return $this->error($sender, "Unknown aim assist preset: " . $args[6] . " (" . self::DEFAULT_PRESET . ")");
			}
		}
		$players = TargetSelector::selectPlayers($sender, $args[0]);
		if($players === []){
			return $this->error($sender, "No targets matched selector");
		}
		foreach($players as $player){
			$session = $player->getNetworkSession();
			if($action === "set" && !isset($this->informed[$player])){
				$this->informed[$player] = true;
				$session->sendDataPacket(self::presets());
			}
			$session->sendDataPacket(CameraAimAssistPacket::create($action === "set" ? self::DEFAULT_PRESET : "", $angle, $distance, $mode, $action === "set" ? CameraAimAssistActionType::SET : CameraAimAssistActionType::CLEAR, false));
		}
		$sender->sendMessage(($action === "set" ? "Enabled" : "Disabled") . " aim assist for " . count($players) . " player(s)");
		return true;
	}

	private static function presets() : CameraAimAssistPresetsPacket{
		$nothing = new CameraAimAssistPresetExclusionDefinition([], [], [], []);
		return CameraAimAssistPresetsPacket::create(
			[new CameraAimAssistCategory(self::DEFAULT_CATEGORY, new CameraAimAssistCategoryPriorities([], [], [], [], 60, 30))],
			[new CameraAimAssistPreset(self::DEFAULT_PRESET, $nothing, [], [], self::DEFAULT_CATEGORY, self::DEFAULT_CATEGORY)],
			CameraAimAssistPresetsPacketOperation::SET
		);
	}
}
