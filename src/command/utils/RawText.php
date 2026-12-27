<?php

/*
 * BetterPMMP - the JSON text of /tellraw and /titleraw
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\command\utils;

use pocketmine\command\CommandSender;
use pocketmine\command\SimpleCommandMap;
use pocketmine\lang\Translatable;
use pocketmine\player\Player;
use function array_map;
use function array_slice;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function json_decode;

/** {"rawtext":[{"text":"Hello "},{"selector":"@p"},{"score":{...}},{"translate":"...","with":[...]}]} */
final class RawText{

	/**
	 * The JSON message of the running command after its first arguments, exactly as typed (splitting into words
	 * would break text with spaces); null if it is not valid.
	 * @param string[] $args
	 * @return mixed[]|null
	 */
	public static function argument(array $args, int $offset) : ?array{
		foreach([SimpleCommandMap::rawArgumentsAfter($offset), implode(" ", array_slice($args, $offset))] as $json){
			$data = $json === null ? null : json_decode($json, true);
			if(is_array($data)){
				return $data;
			}
		}
		return null;
	}

	/** @param mixed[] $part */
	public static function text(CommandSender $sender, array $part, Player $viewer) : string{
		$rendered = self::render($sender, $part, $viewer);
		return $rendered instanceof Translatable ? $viewer->getLanguage()->translate($rendered) : $rendered;
	}

	/**
	 * @param mixed[] $part decoded JSON
	 */
	public static function render(CommandSender $sender, array $part, Player $viewer) : string|Translatable{
		if(isset($part["rawtext"]) && is_array($part["rawtext"])){
			$out = "";
			foreach($part["rawtext"] as $child){
				if(is_array($child)){
					$rendered = self::render($sender, $child, $viewer);
					$out .= $rendered instanceof Translatable ? $viewer->getLanguage()->translate($rendered) : $rendered;
				}
			}
			return $out;
		}
		if(isset($part["text"]) && is_scalar($part["text"])){
			return (string) $part["text"];
		}
		if(isset($part["selector"]) && is_string($part["selector"])){
			$names = [];
			foreach(TargetSelector::select($sender, $part["selector"]) as $entity){
				$names[] = $entity instanceof Player ? $entity->getDisplayName() : ($entity->getNameTag() !== "" ? $entity->getNameTag() : $entity->getName());
			}
			return implode(", ", $names);
		}
		if(isset($part["score"]) && is_array($part["score"]) && is_string($part["score"]["objective"] ?? null)){
			//{"score":{"name":"@p","objective":"kills"}} ("*" = the player reading it)
			$name = is_string($part["score"]["name"] ?? null) ? $part["score"]["name"] : "*";
			$names = $name === "*" ? [$viewer->getName()] : (TargetSelector::isSelector($name) ? array_map(fn($e) => \pocketmine\command\defaults\ScoreboardCommand::scoreName($e), TargetSelector::select($sender, $name)) : [$name]);
			$values = [];
			foreach($names as $participant){
				$score = \pocketmine\scoreboard\Scoreboard::get()->getScore($part["score"]["objective"], $participant);
				if($score !== null){
					$values[] = (string) $score;
				}
			}
			return implode(", ", $values);
		}
		if(isset($part["translate"]) && is_string($part["translate"])){
			$with = [];
			$params = $part["with"] ?? [];
			if(is_array($params) && isset($params["rawtext"])){
				$params = [self::render($sender, $params, $viewer)];
			}
			foreach(is_array($params) ? $params : [] as $param){
				$with[] = is_array($param) ? self::render($sender, $param, $viewer) : (string) $param;
			}
			return new Translatable($part["translate"], $with);
		}
		return "";
	}
}
