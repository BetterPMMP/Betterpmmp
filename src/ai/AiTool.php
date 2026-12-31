<?php

/*
 * BetterPMMP - something a connected AI can do.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\plugin\Plugin;

/**
 * The handler gets the arguments and the context and returns a text, an array (sent as JSON) or an AiImage. Work that
 * takes longer returns a generator with that result: every "yield" gives the server the chance to go on with the tick.
 * What went wrong is thrown as an AiToolException.
 *
 * @phpstan-type Result string|array<array-key, mixed>|AiImage
 * @phpstan-type Handler \Closure(AiArguments, AiContext) : (Result|\Generator<mixed, mixed, mixed, Result>)
 */
final class AiTool{

	/**
	 * @param string                              $name        lower case letters, digits and "_"
	 * @param string                              $description what it does, for the AI
	 * @param array<string, array<string, mixed>> $parameters  name => JSON schema
	 * @param list<string>                        $required    names of the parameters that must be there
	 * @phpstan-param Handler $handler
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $description,
		public readonly AiLevel $level,
		public readonly array $parameters,
		public readonly array $required,
		public readonly \Closure $handler,
		public readonly ?Plugin $plugin = null
	){
		if(\preg_match('/^[a-z0-9_]{1,64}$/', $name) !== 1){
			throw new \InvalidArgumentException("Invalid tool name \"$name\"");
		}
		foreach($required as $parameter){
			if(!isset($parameters[$parameter])){
				throw new \InvalidArgumentException("Unknown required parameter \"$parameter\" of tool \"$name\"");
			}
		}
	}

	/** @return array<string, mixed> how MCP describes a tool */
	public function describe() : array{
		return [
			"name" => $this->name,
			"description" => $this->description,
			"inputSchema" => [
				"type" => "object",
				"properties" => (object) $this->parameters,
				"required" => $this->required,
				"additionalProperties" => false,
			],
			"annotations" => [
				"readOnlyHint" => $this->level === AiLevel::READ,
				"destructiveHint" => $this->level !== AiLevel::READ,
				"openWorldHint" => false,
			],
		];
	}
}
