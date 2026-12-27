<?php

/*
 * BetterPMMP - what an NPC says and what its buttons do
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\npc;

use pocketmine\command\CommandSender;
use pocketmine\command\utils\RawText;
use pocketmine\player\Player;
use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function mb_substr;
use function trim;

/** One screen of a dialogue: from a behavior pack file, or typed into the NPC in creative mode. */
final class NpcScene{
	/** like in the editor of the game */
	private const MAX_BUTTONS = 6;
	private const MAX_COMMANDS = 64;
	private const MAX_LENGTH = 32500;

	private const MODE_BUTTON = 0;
	private const MODE_CLOSE = 1;
	private const MODE_OPEN = 2;
	private const TYPE_COMMAND = 1;

	/**
	 * @param string|mixed[] $text plain or raw JSON text
	 * @param list<array{string|mixed[], list<string>}> $buttons [name, commands]
	 * @param list<string> $open
	 * @param list<string> $close
	 */
	public function __construct(
		public readonly string $tag,
		public readonly string|array|null $name,
		public readonly string|array $text,
		public readonly array $buttons,
		public readonly array $open = [],
		public readonly array $close = []
	){}

	/**
	 * A scene of a dialogue file; null if it has no tag.
	 * @param mixed[] $data
	 */
	public static function fromFile(array $data) : ?self{
		$tag = $data["scene_tag"] ?? null;
		if(!is_string($tag) || $tag === ""){
			return null;
		}
		$buttons = [];
		foreach(is_array($data["buttons"] ?? null) ? $data["buttons"] : [] as $button){
			if(is_array($button) && count($buttons) < self::MAX_BUTTONS){
				$buttons[] = [self::textOf($button["name"] ?? null) ?? "", self::commands($button["commands"] ?? null)];
			}
		}
		return new self($tag, self::textOf($data["npc_name"] ?? null), self::textOf($data["text"] ?? null) ?? "", $buttons, self::commands($data["on_open_commands"] ?? null), self::commands($data["on_close_commands"] ?? null));
	}

	/** @return string|mixed[]|null */
	private static function textOf(mixed $value) : string|array|null{
		return is_string($value) || is_array($value) ? $value : null;
	}

	/** @return list<string> */
	private static function commands(mixed $value) : array{
		$lines = is_string($value) ? explode("\n", $value) : (is_array($value) ? $value : []);
		$commands = array_map(static fn($line) => is_string($line) ? ltrim(trim($line), "/") : "", $lines);
		return array_slice(array_values(array_filter($commands, static fn(string $command) => $command !== "")), 0, self::MAX_COMMANDS);
	}

	/** @param string|mixed[] $text */
	public static function show(CommandSender $sender, string|array $text, Player $viewer) : string{
		return is_array($text) ? RawText::text($sender, $text, $viewer) : $text;
	}

	/**
	 * The actions in the form of the client. Commands are only shown to those who may change them.
	 */
	public function actions(CommandSender $sender, Player $viewer, bool $commands) : string{
		$actions = [];
		foreach($this->buttons as [$name, $lines]){
			$actions[] = self::action(self::show($sender, $name, $viewer), $commands ? $lines : [], self::MODE_BUTTON);
		}
		if($commands){
			if($this->close !== []){
				$actions[] = self::action("", $this->close, self::MODE_CLOSE);
			}
			if($this->open !== []){
				$actions[] = self::action("", $this->open, self::MODE_OPEN);
			}
		}
		return json_encode($actions, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
	}

	/**
	 * @param list<string> $commands
	 * @return array<string, mixed>
	 */
	private static function action(string $name, array $commands, int $mode) : array{
		return [
			"button_name" => $name,
			"data" => array_map(static fn(string $command) => ["cmd_line" => $command, "cmd_ver" => 47], $commands),
			"mode" => $mode,
			"text" => implode("\n", $commands),
			"type" => self::TYPE_COMMAND,
		];
	}

	/** The same scene with the actions the editor of the client sent; null if they make no sense. */
	public function withActions(string $json) : ?self{
		$data = json_decode($json, true, 8);
		if(!is_array($data)){
			return null;
		}
		$buttons = $open = $close = [];
		foreach($data as $action){
			if(!is_array($action)){
				return null;
			}
			$commands = self::commands($action["text"] ?? null);
			switch($action["mode"] ?? self::MODE_BUTTON){
				case self::MODE_OPEN:
					$open = [...$open, ...$commands];
					break;
				case self::MODE_CLOSE:
					$close = [...$close, ...$commands];
					break;
				default:
					if(count($buttons) < self::MAX_BUTTONS){
						$buttons[] = [is_string($action["button_name"] ?? null) ? mb_substr($action["button_name"], 0, 256) : "", $commands];
					}
			}
		}
		return new self($this->tag, $this->name, $this->text, $buttons, $open, $close);
	}

	public function withText(string $text) : self{
		return new self($this->tag, $this->name, mb_substr($text, 0, self::MAX_LENGTH), $this->buttons, $this->open, $this->close);
	}

	/** For the NBT of the NPC. */
	public function save() : string{
		return json_encode(["text" => $this->text, "buttons" => $this->buttons, "open" => $this->open, "close" => $this->close], \JSON_THROW_ON_ERROR);
	}

	public static function load(string $json) : self{
		$data = json_decode($json, true);
		$buttons = [];
		foreach(is_array($data) && is_array($data["buttons"] ?? null) ? $data["buttons"] : [] as $button){
			if(is_array($button)){
				$buttons[] = [self::textOf($button[0] ?? null) ?? "", self::commands($button[1] ?? null)];
			}
		}
		return new self("", null, self::textOf($data["text"] ?? null) ?? "", $buttons, self::commands($data["open"] ?? null), self::commands($data["close"] ?? null));
	}
}
