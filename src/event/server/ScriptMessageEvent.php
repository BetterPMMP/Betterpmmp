<?php

/*
 * BetterPMMP - called by /scriptevent
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\event\server;

use pocketmine\command\CommandSender;

/**
 * Called when somebody (a player, the console, a command block, a function, an NPC) uses /scriptevent <id> <message>.
 * The counterpart of system.afterEvents.scriptEventReceive of the script API: a way for maps to talk to plugins.
 */
class ScriptMessageEvent extends ServerEvent{

	public function __construct(
		private CommandSender $sender,
		private string $id,
		private string $message
	){}

	public function getSender() : CommandSender{
		return $this->sender;
	}

	/** The whole ID, such as "myplugin:start". */
	public function getId() : string{
		return $this->id;
	}

	/** The part of the ID before the colon. */
	public function getNamespace() : string{
		return \explode(":", $this->id, 2)[0];
	}

	public function getMessage() : string{
		return $this->message;
	}
}
