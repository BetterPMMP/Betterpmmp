<?php

/*
 * BetterPMMP - /packstack
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use Symfony\Component\Filesystem\Path;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\permission\DefaultPermissionNames;
use function basename;
use function count;
use function glob;
use function strtolower;

final class PackstackCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("packstack", "Lists the packs of the server.", "/packstack <client|server> [verbose]");
		$this->setPermission(DefaultPermissionNames::COMMAND_PACKSTACK);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$type = strtolower($args[0] ?? "");
		if(count($args) < 1 || count($args) > 2 || ($type !== "client" && $type !== "server") || (isset($args[1]) && strtolower($args[1]) !== "verbose")){
			throw new InvalidCommandSyntaxException();
		}
		$server = $sender->getServer();
		$lines = [];
		if($type === "client"){
			foreach($server->getResourcePackManager()->getResourceStack() as $pack){
				$lines[] = $pack->getPackName() . (isset($args[1]) ? " " . $pack->getPackVersion() . " (" . $pack->getPackId() . ")" : "");
			}
		}else{
			foreach(glob(Path::join($server->getDataPath(), "behavior_packs", "*"), \GLOB_ONLYDIR) ?: [] as $dir){
				$lines[] = basename($dir) . (isset($args[1]) ? " (" . $dir . ")" : "");
			}
		}
		$sender->sendMessage(count($lines) . " $type pack(s)");
		foreach($lines as $line){
			$sender->sendMessage("- " . $line);
		}
		return true;
	}
}
