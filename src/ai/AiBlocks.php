<?php

/*
 * BetterPMMP - blocks as text: oak_stairs[weirdo_direction=2,upside_down_bit=true]
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\item\StringToItemParser;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_keys;
use function array_slice;
use function count;
use function explode;
use function implode;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * Names and states are those of the Bedrock Edition. States that are not named have the value the block has when it
 * is taken from its item; format() leaves exactly these out, so parse() gets the same block back.
 */
final class AiBlocks{
	/** @var array<string, BlockStateData> name => first state the client knows */
	private static array $known = [];
	/** @var array<string, ?BlockStateData> name => state without any given states */
	private static array $base = [];
	/** @var array<string, Block> */
	private static array $parsed = [];
	/** @var array<int, string> */
	private static array $formatted = [];

	/** @return array<string, BlockStateData> */
	private static function known() : array{
		if(self::$known === []){
			foreach(TypeConverter::getInstance()->getBlockTranslator()->getBlockStateDictionary()->getStates() as $entry){
				$data = $entry->generateStateData();
				self::$known[$data->getName()] ??= $data;
			}
		}
		return self::$known;
	}

	/** Reads the names of all blocks now instead of during the first call. */
	public static function prepare() : void{
		self::known();
	}

	private static function strip(string $name) : string{
		return str_starts_with($name, "minecraft:") ? substr($name, 10) : $name;
	}

	private static function base(string $name) : ?BlockStateData{
		if(!\array_key_exists($name, self::$base)){
			$full = str_contains($name, ":") ? $name : "minecraft:" . $name;
			$data = null;
			$block = StringToItemParser::getInstance()->parse($name)?->getBlock();
			if($block !== null){
				try{
					$data = GlobalBlockStateHandlers::getSerializer()->serialize($block->getStateId());
				}catch(\Throwable){
					//not a block that can be saved
				}
				if($data !== null && $data->getName() === "minecraft:air" && $full !== "minecraft:air"){
					$data = null; //an item that is no block
				}
			}
			if($data?->getName() !== $full){
				$data = self::known()[$full] ?? $data;
			}
			self::$base[$name] = $data;
		}
		return self::$base[$name];
	}

	/** @throws AiToolException if there is no such block or state */
	public static function parse(string $text) : Block{
		if(isset(self::$parsed[$text])){
			return clone self::$parsed[$text];
		}
		if(preg_match('/^\s*([a-z0-9_.:\-]{1,128})\s*(?:\[(.*)\])?\s*$/i', $text, $m) !== 1){
			throw new AiToolException("\"$text\" is not a block. Example: oak_stairs[weirdo_direction=2]");
		}
		$name = self::strip(strtolower($m[1]));
		$base = self::base($name);
		if($base === null){
			$similar = self::search($name, 8);
			throw new AiToolException("Unknown block \"$name\"" . ($similar === [] ? "" : ". Similar: " . implode(", ", $similar)));
		}
		$states = $base->getStates();
		foreach(explode(",", $m[2] ?? "") as $pair){
			if(trim($pair) === ""){
				continue;
			}
			$parts = explode("=", $pair, 2);
			$key = trim($parts[0], " \"");
			$value = trim($parts[1] ?? "", " \"");
			$old = $states[$key] ?? $states["minecraft:" . $key] ?? null;
			if($old === null){
				throw new AiToolException("Block \"$name\" has no state \"$key\"" . ($states === [] ? "" : ". States: " . self::states($states)));
			}
			$states[isset($states[$key]) ? $key : "minecraft:" . $key] = match(true){
				$old instanceof ByteTag => new ByteTag(match(strtolower($value)){
					"true", "1" => 1,
					"false", "0" => 0,
					default => throw new AiToolException("State \"$key\" must be true or false"),
				}),
				$old instanceof IntTag => preg_match('/^-?\d{1,9}$/', $value) === 1 ? new IntTag((int) $value) : throw new AiToolException("State \"$key\" must be a number"),
				default => new StringTag($value),
			};
		}
		try{
			$block = RuntimeBlockStateRegistry::getInstance()->fromStateId(
				GlobalBlockStateHandlers::getDeserializer()->deserialize(new BlockStateData($base->getName(), $states, $base->getVersion()))
			);
		}catch(\Throwable $e){
			throw new AiToolException("\"$text\" is not possible: " . $e->getMessage());
		}
		if(count(self::$parsed) > 4096){
			self::$parsed = [];
		}
		self::$parsed[$text] = $block;
		return clone $block;
	}

	public static function format(int $stateId) : string{
		if(isset(self::$formatted[$stateId])){
			return self::$formatted[$stateId];
		}
		try{
			$data = GlobalBlockStateHandlers::getSerializer()->serialize($stateId);
		}catch(\Throwable){
			return "unknown";
		}
		$name = self::strip($data->getName());
		$base = self::base($name)?->getStates() ?? [];
		$different = [];
		foreach($data->getStates() as $key => $tag){
			if(!isset($base[$key]) || !$base[$key]->equals($tag)){
				$different[$key] = $tag;
			}
		}
		return self::$formatted[$stateId] = $name . ($different === [] ? "" : "[" . self::states($different) . "]");
	}

	/** @param array<string, Tag> $states */
	private static function states(array $states) : string{
		$parts = [];
		foreach($states as $key => $tag){
			$value = $tag->getValue();
			$parts[] = self::strip((string) $key) . "=" . ($tag instanceof ByteTag ? ($value === 1 ? "true" : "false") : (string) $value);
		}
		return implode(",", $parts);
	}

	/** @return array<string, string> state => value of the block as it comes from its item */
	public static function defaultStates(string $name) : array{
		$result = [];
		foreach(self::base($name)?->getStates() ?? [] as $key => $tag){
			$value = $tag->getValue();
			$result[self::strip((string) $key)] = $tag instanceof ByteTag ? ($value === 1 ? "true" : "false") : (string) $value;
		}
		return $result;
	}

	/** @return list<string> block names that contain all words, short ones first */
	public static function search(string $query, int $limit) : array{
		$words = \preg_split('/[\s_:]+/', strtolower($query), -1, \PREG_SPLIT_NO_EMPTY);
		$found = [];
		foreach(array_keys(self::known()) as $name){
			$name = self::strip($name);
			foreach($words === false ? [] : $words as $word){
				if(!str_contains($name, $word)){
					continue 2;
				}
			}
			$found[$name] = \strlen($name);
		}
		\asort($found);
		return array_slice(array_keys($found), 0, $limit);
	}
}
