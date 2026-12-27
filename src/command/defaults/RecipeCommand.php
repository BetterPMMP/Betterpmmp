<?php

/*
 * BetterPMMP - vanilla command.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\command\utils\TargetSelector;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function in_array;

/** /recipe give|take <player> <recipe|*> */
final class RecipeCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("recipe", "Unlocks or locks recipes for players.", "/recipe <give|take> <player: target> <recipe: string|*>");
		$this->setPermission(DefaultPermissionNames::COMMAND_RECIPE);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) !== 3 || !in_array($args[0], ["give", "take"], true)){
			throw new InvalidCommandSyntaxException();
		}
		$players = TargetSelector::selectPlayers($sender, $args[1]);
		if(count($players) === 0){
			return $this->error($sender, "No targets matched selector");
		}
		$unlocks = $sender->getServer()->getCraftingManager()->getUnlocks();
		$names = [];
		if($args[2] === "*"){
			foreach($unlocks->getNames() as $index => $name){
				if($unlocks->isLockable($index)){
					$names[] = $name;
				}
			}
		}else{
			$index = $unlocks->getIndex($args[2]);
			if($index === null){
				return $this->error($sender, "Unknown recipe: " . $args[2]);
			}
			if(!$unlocks->isLockable($index)){
				return $this->error($sender, "This recipe is always unlocked: " . $args[2]);
			}
			$names[] = $unlocks->getNames()[$index];
		}
		foreach($players as $player){
			$book = $player->getRecipeBook();
			$count = $args[0] === "give" ? $book->unlock($names) : $book->lock($names);
			$sender->sendMessage($args[0] === "give" ? "Unlocked $count recipe(s) for " . $player->getName() : "Took $count recipe(s) from " . $player->getName());
		}
		return true;
	}
}
