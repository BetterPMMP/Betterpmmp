<?php

declare(strict_types=1);

namespace leondev\bettermoneyapi;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use function array_filter;
use function ceil;
use function count;
use function implode;
use function in_array;
use function max;
use function preg_match;
use function strtolower;

final class Main extends PluginBase implements Listener{

	private const PREFIX = "§6[Money] §r";

	private BetterMoneyAPI $money;

	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$config = $this->getConfig();
		$this->money = new BetterMoneyAPI(
			$this->getDataFolder() . "money.json",
			max(0, (int) $config->get("start-money", 1000)),
			max(1, (int) $config->get("max-money", 1000000000000)),
			(string) $config->get("currency", "Coins")
		);
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
	}

	protected function onDisable() : void{
		BetterMoneyAPI::disable();
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		$this->money->create($event->getPlayer());
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		try{
			match($command->getName()){
				"money" => $this->money($sender, $args),
				"seemoney" => $this->see($sender, $args[0] ?? throw new \InvalidArgumentException("/seemoney <Spieler>")),
				"topmoney" => $this->top($sender, $args[0] ?? "1"),
				"pay" => $this->pay($sender, $args),
				"payall" => $this->payAll($sender, $args),
				default => null
			};
		}catch(\InvalidArgumentException $e){
			$sender->sendMessage(self::PREFIX . "§e" . $e->getMessage());
		}
		return true;
	}

	private function amount(string $raw) : int{
		if(preg_match('/^\d{1,15}$/D', $raw) !== 1){
			throw new \InvalidArgumentException("Bitte einen gültigen Betrag angeben.");
		}
		return (int) $raw;
	}

	private function known(string $name) : string{
		$online = $this->getServer()->getPlayerByPrefix($name);
		if($online !== null){
			return $online->getName();
		}
		if(!$this->money->exists($name)){
			throw new \InvalidArgumentException("Der Spieler $name hat noch kein Konto.");
		}
		return $this->money->name($name);
	}

	private function money(CommandSender $sender, array $args) : void{
		$action = strtolower($args[0] ?? "");
		if(in_array($action, ["set", "add", "give", "remove", "take"], true)){
			if(!$sender->hasPermission("bettermoneyapi.admin")){
				throw new \InvalidArgumentException("Dafür brauchst du Admin-Rechte.");
			}
			if(!isset($args[1], $args[2])){
				throw new \InvalidArgumentException("/money $action <Spieler> <Betrag>");
			}
			$online = $this->getServer()->getPlayerByPrefix($args[1]);
			$target = $online !== null ? $online->getName() : $args[1];
			$amount = $this->amount($args[2]);
			$this->money->create($target);
			$ok = match($action){
				"set" => $this->money->set($target, $amount),
				"add", "give" => $this->money->add($target, $amount),
				default => $this->money->reduce($target, $amount)
			};
			if(!$ok){
				throw new \InvalidArgumentException($action === "remove" || $action === "take" ? "$target hat nicht so viel Geld." : "Dieser Betrag ist nicht erlaubt.");
			}
			$sender->sendMessage(self::PREFIX . "§a$target hat jetzt " . $this->money->format($this->money->get($target)) . ".");
			$online?->sendMessage(self::PREFIX . "§7Dein Kontostand: §6" . $this->money->format($this->money->get($target)));
			return;
		}
		if(isset($args[0])){
			$this->see($sender, $args[0]);
			return;
		}
		if(!$sender instanceof Player){
			throw new \InvalidArgumentException("/money <Spieler> oder /money set|add|remove <Spieler> <Betrag>");
		}
		$sender->sendMessage(self::PREFIX . "§7Dein Kontostand: §6" . $this->money->format($this->money->get($sender)));
	}

	private function see(CommandSender $sender, string $name) : void{
		$target = $this->known($name);
		$sender->sendMessage(self::PREFIX . "§7Kontostand von §f$target§7: §6" . $this->money->format($this->money->get($target)));
	}

	private function top(CommandSender $sender, string $page) : void{
		$size = max(1, (int) $this->getConfig()->get("top-page-size", 10));
		$pages = max(1, (int) ceil($this->money->count() / $size));
		$page = preg_match('/^\d+$/D', $page) === 1 ? max(1, (int) $page) : 1;
		if($page > $pages){
			throw new \InvalidArgumentException("Es gibt nur $pages Seite(n).");
		}
		$lines = ["§6--- Reichste Spieler (Seite $page/$pages) ---"];
		foreach($this->money->top($page, $size) as $index => [$name, $amount]){
			$lines[] = "§e#" . (($page - 1) * $size + $index + 1) . " §f$name §7- §6" . $this->money->format($amount);
		}
		$sender->sendMessage(implode("\n", $lines));
	}

	private function pay(CommandSender $sender, array $args) : void{
		if(!$sender instanceof Player){
			throw new \InvalidArgumentException("Bitte im Spiel verwenden.");
		}
		if(!isset($args[0], $args[1])){
			throw new \InvalidArgumentException("/pay <Spieler> <Betrag>");
		}
		$target = $this->known($args[0]);
		$amount = $this->amount($args[1]);
		if($amount === 0){
			throw new \InvalidArgumentException("Der Betrag muss größer als 0 sein.");
		}
		if(strtolower($target) === strtolower($sender->getName())){
			throw new \InvalidArgumentException("Du kannst dir nicht selbst Geld schicken.");
		}
		if(!$this->money->transfer($sender, $target, $amount)){
			throw new \InvalidArgumentException("Du hast nicht genug Geld. Kontostand: " . $this->money->format($this->money->get($sender)));
		}
		$sender->sendMessage(self::PREFIX . "§aDu hast §f$target §6" . $this->money->format($amount) . " §agegeben.");
		$this->getServer()->getPlayerExact($target)?->sendMessage(self::PREFIX . "§f" . $sender->getName() . " §ahat dir §6" . $this->money->format($amount) . " §agegeben.");
	}

	private function payAll(CommandSender $sender, array $args) : void{
		if(!$sender instanceof Player){
			throw new \InvalidArgumentException("Bitte im Spiel verwenden.");
		}
		$amount = $this->amount($args[0] ?? throw new \InvalidArgumentException("/payall <Betrag>"));
		if($amount === 0){
			throw new \InvalidArgumentException("Der Betrag muss größer als 0 sein.");
		}
		$targets = array_filter($this->getServer()->getOnlinePlayers(), static fn(Player $player) : bool => $player !== $sender);
		if($targets === []){
			throw new \InvalidArgumentException("Außer dir ist niemand online.");
		}
		$total = $amount * count($targets);
		if(!$this->money->has($sender, $total)){
			throw new \InvalidArgumentException("Dafür brauchst du " . $this->money->format($total) . ". Kontostand: " . $this->money->format($this->money->get($sender)));
		}
		$paid = 0;
		foreach($targets as $target){
			$this->money->create($target);
			if($this->money->transfer($sender, $target, $amount)){
				++$paid;
				$target->sendMessage(self::PREFIX . "§f" . $sender->getName() . " §ahat allen §6" . $this->money->format($amount) . " §agegeben.");
			}
		}
		$sender->sendMessage(self::PREFIX . "§aDu hast $paid Spielern je §6" . $this->money->format($amount) . " §agegeben (insgesamt " . $this->money->format($amount * $paid) . ").");
	}
}
