<?php

/*
 * BetterPMMP - checked access to the arguments an AI sends.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\Server;
use pocketmine\world\World;
use function array_is_list;
use function floor;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function strlen;

/**
 * Every getter throws an AiToolException with a message the AI can act on. Without a default the argument is required.
 */
final class AiArguments{

	/** @param array<array-key, mixed> $values */
	public function __construct(private array $values){}

	public function has(string $name) : bool{
		return isset($this->values[$name]);
	}

	/** @return array<array-key, mixed> */
	public function all() : array{
		return $this->values;
	}

	public function int(string $name, ?int $default = null, int $min = -30_000_000, int $max = 30_000_000) : int{
		$value = $this->values[$name] ?? $default;
		if(is_float($value) && floor($value) === $value && $value >= $min && $value <= $max){
			$value = (int) $value;
		}
		if(!is_int($value)){
			throw new AiToolException("\"$name\" must be a whole number");
		}
		if($value < $min || $value > $max){
			throw new AiToolException("\"$name\" must be between $min and $max");
		}
		return $value;
	}

	public function string(string $name, ?string $default = null, int $maxLength = 32767) : string{
		$value = $this->values[$name] ?? $default;
		if(!is_string($value)){
			throw new AiToolException("\"$name\" must be a text");
		}
		if(strlen($value) > $maxLength){
			throw new AiToolException("\"$name\" is too long (at most $maxLength characters)");
		}
		return $value;
	}

	public function bool(string $name, bool $default) : bool{
		$value = $this->values[$name] ?? $default;
		if(!is_bool($value)){
			throw new AiToolException("\"$name\" must be true or false");
		}
		return $value;
	}

	/** @param list<string> $allowed */
	public function choice(string $name, array $allowed, ?string $default = null) : string{
		$value = $this->string($name, $default);
		if(!in_array($value, $allowed, true)){
			throw new AiToolException("\"$name\" must be one of: " . implode(", ", $allowed));
		}
		return $value;
	}

	/**
	 * @param list<mixed>|null $default
	 * @return list<mixed>
	 */
	public function list(string $name, ?array $default = null) : array{
		$value = $this->values[$name] ?? $default;
		if(!is_array($value) || !array_is_list($value)){
			throw new AiToolException("\"$name\" must be a list");
		}
		return $value;
	}

	/** @return array<array-key, mixed> */
	public function map(string $name) : array{
		$value = $this->values[$name] ?? [];
		if(!is_array($value)){
			throw new AiToolException("\"$name\" must be an object");
		}
		return $value;
	}

	/** The world named in "world"; without it the default world. */
	public function world(Server $server) : World{
		$name = $this->string("world", "");
		$world = $name === "" ? $server->getWorldManager()->getDefaultWorld() : $server->getWorldManager()->getWorldByName($name);
		if($world === null){
			throw new AiToolException($name === "" ? "The server has no default world" : "World \"$name\" is not loaded (see server_info for the worlds)");
		}
		return $world;
	}

	/** The box between x1/y1/z1 and x2/y2/z2 (both included). */
	public function box(World $world, int $maxVolume) : AiBox{
		$box = AiBox::of($this->int("x1"), $this->int("y1"), $this->int("z1"), $this->int("x2"), $this->int("y2"), $this->int("z2"));
		$box->check($world, $maxVolume);
		return $box;
	}
}
