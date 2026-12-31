<?php

/*
 * BetterPMMP - runs commands for a connected AI and keeps their answers.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\command\CommandSender;
use pocketmine\lang\Language;
use pocketmine\lang\Translatable;
use pocketmine\permission\DefaultPermissions;
use pocketmine\permission\PermissibleBase;
use pocketmine\permission\PermissibleDelegateTrait;
use pocketmine\Server;
use pocketmine\utils\TextFormat;

final class AiCommandSender implements CommandSender{
	use PermissibleDelegateTrait;

	/** @var list<string> */
	private array $messages = [];

	public function __construct(private Server $server){
		$this->perm = new PermissibleBase([DefaultPermissions::ROOT_CONSOLE => true]);
	}

	/** @return list<string> */
	public function getMessages() : array{ return $this->messages; }

	public function getServer() : Server{ return $this->server; }

	public function getLanguage() : Language{ return $this->server->getLanguage(); }

	public function sendMessage(Translatable|string $message) : void{
		$this->messages[] = TextFormat::clean($message instanceof Translatable ? $this->getLanguage()->translate($message) : $message);
	}

	public function getName() : string{ return "AI"; }

	public function getScreenLineHeight() : int{ return \PHP_INT_MAX; }

	public function setScreenLineHeight(?int $height) : void{}
}
