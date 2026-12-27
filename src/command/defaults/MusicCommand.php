<?php

/*
 * BetterPMMP - /music
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\network\mcpe\MusicPlayer;
use pocketmine\permission\DefaultPermissionNames;
use function count;
use function strtolower;

final class MusicCommand extends WorldEditingCommand{

	public function __construct(){
		parent::__construct("music", "Allows you to control playing music tracks.", "/music <play|queue|stop|volume> [trackName] [volume] [fadeSeconds] [play_once|loop]");
		$this->setPermission(DefaultPermissionNames::COMMAND_MUSIC);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$action = strtolower($args[0] ?? "");
		$server = $sender->getServer();
		switch($action){
			case "play":
			case "queue":
				$track = $args[1] ?? throw new InvalidCommandSyntaxException();
				$volume = $this->boundedFloat($args[2] ?? "1", 0, 1);
				$fade = $this->boundedFloat($args[3] ?? "0", 0, 10);
				$loop = match(strtolower($args[4] ?? "play_once")){
					"play_once" => false,
					"loop" => true,
					default => throw new InvalidCommandSyntaxException(),
				};
				if($action === "play"){
					MusicPlayer::play($server, $track, $volume, $fade, $loop);
					$sender->sendMessage("Playing music track $track");
				}elseif(MusicPlayer::queue($server, $track, $volume, $fade, $loop)){
					$sender->sendMessage("Queued music track $track");
				}else{
					return $this->error($sender, "The end of the current track is not known, so nothing can be queued after it. Use /music play instead.");
				}
				return true;
			case "stop":
				MusicPlayer::stop($server, $this->boundedFloat($args[1] ?? "0", 0, 10));
				$sender->sendMessage("Stopped the music");
				return true;
			case "volume":
				$volume = $this->boundedFloat($args[1] ?? throw new InvalidCommandSyntaxException(), 0, 1);
				MusicPlayer::setVolume($server, $volume);
				$sender->sendMessage("Set the music volume to $volume");
				return true;
		}
		throw new InvalidCommandSyntaxException();
	}
}
