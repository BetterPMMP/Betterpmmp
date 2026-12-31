<?php

/*
 * BetterPMMP - /ai, control over the AI connection.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\ai\AiCommandSender;
use pocketmine\ai\AiImage;
use pocketmine\ai\AiServer;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\ExecuteContext;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\utils\TextFormat;
use function count;
use function is_string;
use function strtolower;

/**
 * /ai [status|pause|resume|undo|newkey]
 */
final class AiCommand extends VanillaCommand{

	public function __construct(){
		parent::__construct("ai", "Controls the connection to an AI.", "/ai [status|pause|resume|undo|newkey]");
		$this->setPermission(DefaultPermissionNames::COMMAND_AI);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(($sender instanceof ExecuteContext ? $sender->origin : $sender) instanceof AiCommandSender){
			$sender->sendMessage(TextFormat::RED . "The AI cannot change its own connection");
			return true;
		}
		$ai = AiServer::getInstance();
		if($ai === null){
			$sender->sendMessage("The AI connection is off. Turn it on in betterpmmp.yml (ai-connection -> enabled: true) and restart the server.");
			return true;
		}
		switch(strtolower($args[0] ?? "status")){
			case "status":
				$sender->sendMessage("AI connection: " . ($ai->isPaused() ? "paused" : "on") . ", level " . strtolower($ai->level->name) . ", http://" . $ai->address . ":" . $ai->port . "/mcp, key in ai-access.txt");
				$sender->sendMessage($ai->getCalls() . " calls, " . $ai->getJobs() . " running, " . count($ai->edits()) . " changes can be undone");
				return true;
			case "pause":
				$ai->setPaused(true);
				Command::broadcastCommandMessage($sender, "Paused the AI connection");
				return true;
			case "resume":
				$ai->setPaused(false);
				Command::broadcastCommandMessage($sender, "Resumed the AI connection");
				return true;
			case "undo":
				$ai->undoNow(static function(string|array|AiImage $result, bool $failed) use ($sender) : void{
					$sender->sendMessage(($failed ? TextFormat::RED : "") . (is_string($result) ? $result : "Done"));
				});
				return true;
			case "newkey":
				try{
					$ai->newKey();
				}catch(\RuntimeException $e){
					$sender->sendMessage(TextFormat::RED . $e->getMessage());
					return true;
				}
				Command::broadcastCommandMessage($sender, "Made a new key for the AI connection (ai-access.txt). The old one no longer works.");
				return true;
		}
		throw new InvalidCommandSyntaxException();
	}
}
