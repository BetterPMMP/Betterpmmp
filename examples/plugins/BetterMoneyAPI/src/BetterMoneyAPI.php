<?php

declare(strict_types=1);

namespace leondev\bettermoneyapi;

use pocketmine\player\Player;
use function arsort;
use function array_slice;
use function count;
use function fclose;
use function fflush;
use function file_get_contents;
use function fopen;
use function fwrite;
use function is_array;
use function is_file;
use function is_int;
use function json_decode;
use function json_encode;
use function number_format;
use function rename;
use function strlen;
use function strtolower;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

final class BetterMoneyAPI{

	private static ?self $instance = null;

	private array $balances = [];
	private array $names = [];

	public function __construct(
		private string $file,
		private int $startMoney,
		private int $maxMoney,
		private string $currency
	){
		if(is_file($file)){
			$data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
			if(is_array($data)){
				$this->balances = $data["balances"] ?? [];
				$this->names = $data["names"] ?? [];
			}
		}
		self::$instance = $this;
	}

	public static function getInstance() : self{
		return self::$instance ?? throw new \LogicException("BetterMoneyAPI is not enabled");
	}

	public static function isEnabled() : bool{
		return self::$instance !== null;
	}

	public static function disable() : void{
		self::$instance = null;
	}

	private static function key(Player|string $player) : string{
		return strtolower($player instanceof Player ? $player->getName() : $player);
	}

	public function exists(Player|string $player) : bool{
		return isset($this->balances[self::key($player)]);
	}

	public function create(Player|string $player) : bool{
		$key = self::key($player);
		if(isset($this->balances[$key])){
			return false;
		}
		$this->balances[$key] = $this->startMoney;
		$this->names[$key] = $player instanceof Player ? $player->getName() : $player;
		$this->save();
		return true;
	}

	public function name(Player|string $player) : string{
		return $this->names[self::key($player)] ?? ($player instanceof Player ? $player->getName() : $player);
	}

	public function get(Player|string $player) : int{
		return $this->balances[self::key($player)] ?? 0;
	}

	public function has(Player|string $player, int $amount) : bool{
		return $this->get($player) >= $amount;
	}

	public function set(Player|string $player, int $amount) : bool{
		if($amount < 0 || $amount > $this->maxMoney){
			return false;
		}
		$key = self::key($player);
		$this->balances[$key] = $amount;
		$this->names[$key] ??= $player instanceof Player ? $player->getName() : $player;
		$this->save();
		return true;
	}

	public function add(Player|string $player, int $amount) : bool{
		if($amount < 0 || $this->get($player) > $this->maxMoney - $amount){
			return false;
		}
		return $this->set($player, $this->get($player) + $amount);
	}

	public function reduce(Player|string $player, int $amount) : bool{
		if($amount < 0 || $this->get($player) < $amount){
			return false;
		}
		return $this->set($player, $this->get($player) - $amount);
	}

	public function transfer(Player|string $from, Player|string $to, int $amount) : bool{
		if($amount <= 0 || self::key($from) === self::key($to) || !$this->has($from, $amount) || $this->get($to) > $this->maxMoney - $amount){
			return false;
		}
		$this->balances[self::key($from)] -= $amount;
		$this->balances[self::key($to)] = $this->get($to) + $amount;
		$this->names[self::key($to)] ??= $to instanceof Player ? $to->getName() : $to;
		$this->save();
		return true;
	}

	public function top(int $page = 1, int $size = 10) : array{
		$sorted = $this->balances;
		arsort($sorted);
		$rows = [];
		foreach(array_slice($sorted, ($page - 1) * $size, $size, true) as $key => $amount){
			$rows[] = [$this->names[$key] ?? (string) $key, $amount];
		}
		return $rows;
	}

	public function count() : int{
		return count($this->balances);
	}

	public function currency() : string{
		return $this->currency;
	}

	public function format(int $amount) : string{
		return number_format($amount, 0, ",", ".") . " " . $this->currency;
	}

	private function save() : void{
		$json = json_encode(["balances" => $this->balances, "names" => $this->names], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
		$temporary = $this->file . ".tmp";
		$handle = fopen($temporary, "wb");
		if($handle === false){
			throw new \RuntimeException("Cannot write " . $temporary);
		}
		try{
			if(fwrite($handle, $json) !== strlen($json) || !fflush($handle)){
				throw new \RuntimeException("Cannot write " . $temporary);
			}
		}finally{
			fclose($handle);
		}
		if(!rename($temporary, $this->file)){
			throw new \RuntimeException("Cannot save " . $this->file);
		}
	}
}
