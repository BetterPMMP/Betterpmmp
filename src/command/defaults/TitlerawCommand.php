<?php

/*
 * BetterPMMP - /titleraw
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\RawText;
use pocketmine\command\utils\TargetSelector;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function is_numeric;
use function strtolower;

final class TitlerawCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("titleraw", "Controls screen titles with JSON messages.", "/titleraw <player> <clear|reset|title|subtitle|actionbar|times> [raw json message | fadeIn stay fadeOut]");
		$this->setPermission(DefaultPermissionNames::COMMAND_TITLERAW);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) < 2){
			throw new InvalidCommandSyntaxException();
		}
		$players = TargetSelector::selectPlayers($sender, $args[0]);
		if($players === []){
			return $this->error($sender, "No targets matched selector");
		}
		$action = strtolower($args[1]);
		$message = null;
		if($action === "title" || $action === "subtitle" || $action === "actionbar"){
			$message = RawText::argument($args, 2);
			if($message === null){
				return $this->error($sender, "Invalid JSON message");
			}
		}elseif($action === "times"){
			if(!isset($args[2], $args[3], $args[4]) || !is_numeric($args[2]) || !is_numeric($args[3]) || !is_numeric($args[4])){
				throw new InvalidCommandSyntaxException();
			}
		}elseif($action !== "clear" && $action !== "reset"){
			throw new InvalidCommandSyntaxException();
		}
		foreach($players as $player){
			$text = $message === null ? "" : RawText::text($sender, $message, $player);
			match($action){
				"title" => $player->sendTitle($text),
				"subtitle" => $player->sendSubTitle($text),
				"actionbar" => $player->sendActionBarMessage($text),
				"times" => $player->setTitleDuration((int) $args[2], (int) $args[3], (int) $args[4]),
				"clear" => $player->removeTitles(),
				default => $player->resetTitles(),
			};
		}
		$sender->sendMessage("Title command successfully executed");
		return true;
	}
}
