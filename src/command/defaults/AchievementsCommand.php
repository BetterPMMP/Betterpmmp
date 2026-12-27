<?php

/*
 * BetterPMMP - command to see and manage achievements.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\achievement\Achievement;
use pocketmine\achievement\Achievements;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\form\Form;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat;
use function array_keys;
use function count;
use function implode;
use function in_array;
use function min;

/** /achievements [player], /achievements give|take <player> <achievement|*> */
final class AchievementsCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("achievements", "Shows your achievements.", "/achievements [player: target] OR /achievements <give|take> <player: target> <achievement: string|*>", ["achievement"]);
		$this->setPermission(DefaultPermissionNames::COMMAND_ACHIEVEMENTS);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(isset($args[0]) && in_array($args[0], ["give", "take"], true)){
			return $this->change($sender, $args);
		}
		if(count($args) > 1){
			throw new InvalidCommandSyntaxException();
		}
		$player = isset($args[0]) ? TargetSelector::selectPlayers($sender, $args[0])[0] ?? null : ($sender instanceof Player ? $sender : null);
		if($player === null){
			return $this->error($sender, "No targets matched selector");
		}
		if($player !== $sender && !$sender->hasPermission(DefaultPermissionNames::COMMAND_ACHIEVEMENTS_OTHER)){
			return $this->error($sender, "You can only see your own achievements");
		}
		$german = $sender instanceof Player && Achievement::isGerman($sender->getLocale());
		$locale = $sender instanceof Player ? $sender->getLocale() : "en_US";
		$done = $open = [];
		$achievements = $player->getAchievements();
		foreach(Achievements::getAll() as $id => $achievement){
			if($achievements->has($id)){
				$done[] = TextFormat::GREEN . $achievement->getTitle($locale) . TextFormat::RESET . " - " . $achievement->getDescription($locale);
			}else{
				$progress = $achievement->goal > 1 ? " (" . min($achievements->getProgress($id), $achievement->goal) . "/" . $achievement->goal . ")" : "";
				$open[] = TextFormat::YELLOW . $achievement->getTitle($locale) . TextFormat::RESET . " - " . $achievement->getDescription($locale) . $progress;
			}
		}
		$total = count($done) + count($open);
		if($total === 0){
			$sender->sendMessage($german ? "Erfolge sind auf diesem Server aus." : "Achievements are turned off on this server.");
			return true;
		}
		$head = ($german ? "Erfolge von " : "Achievements of ") . $player->getName() . ": " . count($done) . "/$total";
		$text = $head . "\n\n" . implode("\n", $done) . (count($done) > 0 ? "\n\n" : "") . implode("\n", $open);
		if($sender instanceof Player){
			$sender->sendForm(self::form($german ? "Erfolge" : "Achievements", $text));
		}else{
			$sender->sendMessage($text);
		}
		return true;
	}

	/** @param string[] $args */
	private function change(CommandSender $sender, array $args) : bool{
		if(count($args) !== 3){
			throw new InvalidCommandSyntaxException();
		}
		if(!$sender->hasPermission(DefaultPermissionNames::COMMAND_ACHIEVEMENTS_OTHER)){
			return $this->error($sender, "You are not allowed to give or take achievements");
		}
		$players = TargetSelector::selectPlayers($sender, $args[1]);
		if(count($players) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		if($args[2] !== "*" && Achievements::get($args[2]) === null){
			return $this->error($sender, "Unknown achievement: " . $args[2] . ". There are: " . implode(", ", array_keys(Achievements::getAll())));
		}
		$ids = $args[2] === "*" ? array_keys(Achievements::getAll()) : [$args[2]];
		foreach($players as $player){
			$count = 0;
			foreach($ids as $id){
				$count += ($args[0] === "give" ? $player->getAchievements()->award($id) : $player->getAchievements()->revoke($id)) ? 1 : 0;
			}
			$sender->sendMessage($args[0] === "give" ? "Gave $count achievement(s) to " . $player->getName() : "Took $count achievement(s) from " . $player->getName());
		}
		return true;
	}

	private static function form(string $title, string $text) : Form{
		return new class($title, $text) implements Form{
			public function __construct(private readonly string $title, private readonly string $text){}

			public function handleResponse(Player $player, $data) : void{}

			/** @return array<string, mixed> */
			public function jsonSerialize() : array{
				return ["type" => "form", "title" => $this->title, "content" => $this->text, "buttons" => [["text" => "OK"]]];
			}
		};
	}
}
