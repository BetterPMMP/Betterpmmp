<?php

/*
 * BetterPMMP - the Model Context Protocol (MCP): what AI clients and the server say to each other.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use pocketmine\VersionInfo;
use function array_is_list;
use function array_map;
use function base64_encode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;

/**
 * Speaks the current revision, where every request stands alone, and the older ones that begin with "initialize".
 * There are no sessions and no event streams: every request gets one JSON answer.
 *
 * @see https://modelcontextprotocol.io/specification
 */
final class McpProtocol{
	public const CURRENT = "2026-07-28";
	/** with a handshake, newest first */
	public const OLDER = ["2025-11-25", "2025-06-18", "2025-03-26"];

	private const META = "io.modelcontextprotocol/";
	private const INVALID_REQUEST = -32600;
	private const UNKNOWN_METHOD = -32601;
	private const INVALID_PARAMS = -32602;
	private const PARSE_ERROR = -32700;
	private const HEADER_MISMATCH = -32020;
	private const UNSUPPORTED_VERSION = -32022;

	private const JSON = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION;

	public function __construct(private AiServer $ai){}

	/** @param array<array-key, mixed> $value */
	public static function encode(array $value) : string{
		return (string) json_encode($value, self::JSON);
	}

	public function handle(HttpConnection $http) : void{
		$message = json_decode($http->body, true, 64);
		if(!is_array($message)){
			$this->error($http, 400, null, self::PARSE_ERROR, "Parse error");
			return;
		}
		$id = $message["id"] ?? null;
		$method = $message["method"] ?? null;
		$params = $message["params"] ?? [];
		if(($message !== [] && array_is_list($message)) || ($message["jsonrpc"] ?? null) !== "2.0" || !is_string($method) || !is_array($params) || ($id !== null && !is_int($id) && !is_string($id))){
			$this->error($http, 400, null, self::INVALID_REQUEST, "Invalid request");
			return;
		}
		if($id === null){
			$http->answer(202); //notifications need no answer
			return;
		}

		$meta = is_array($params["_meta"] ?? null) ? $params["_meta"] : [];
		$version = $meta[self::META . "protocolVersion"] ?? null;
		$header = $http->headers["mcp-protocol-version"] ?? null;
		if($version !== null){
			if($version !== self::CURRENT){
				$this->error($http, 400, $id, self::UNSUPPORTED_VERSION, "Unsupported protocol version", ["supported" => [self::CURRENT], "requested" => $version]);
				return;
			}
			$name = $method === "tools/call" ? ($params["name"] ?? null) : null;
			if($header !== $version || ($http->headers["mcp-method"] ?? null) !== $method || ($name !== null && ($http->headers["mcp-name"] ?? null) !== $name)){
				$this->error($http, 400, $id, self::HEADER_MISMATCH, "The MCP headers do not match the request");
				return;
			}
		}elseif($header !== null && $method !== "initialize" && !in_array($header, self::OLDER, true)){
			$this->error($http, 400, $id, self::UNSUPPORTED_VERSION, "Unsupported protocol version", ["supported" => [self::CURRENT, ...self::OLDER], "requested" => $header]);
			return;
		}
		$modern = $version !== null;

		switch($method){
			case "initialize":
				$wanted = $params["protocolVersion"] ?? null;
				$this->result($http, $id, false, [
					"protocolVersion" => in_array($wanted, self::OLDER, true) ? $wanted : self::OLDER[0],
					"capabilities" => ["tools" => (object) []],
					"serverInfo" => self::serverInfo(),
					"instructions" => $this->ai->instructions(),
				]);
				return;
			case "server/discover":
				$this->result($http, $id, true, [
					"supportedVersions" => [self::CURRENT],
					"capabilities" => ["tools" => (object) []],
					"instructions" => $this->ai->instructions(),
					"ttlMs" => 60000,
					"cacheScope" => "private",
				]);
				return;
			case "ping":
				$this->result($http, $id, $modern, []);
				return;
			case "tools/list":
				$result = ["tools" => array_map(static fn(AiTool $tool) : array => $tool->describe(), AiTools::allowed($this->ai->level))];
				if($modern){
					$result += ["ttlMs" => 60000, "cacheScope" => "private"];
				}
				$this->result($http, $id, $modern, $result);
				return;
			case "tools/call":
				$name = $params["name"] ?? null;
				$arguments = $params["arguments"] ?? [];
				if(!is_string($name) || !is_array($arguments)){
					$this->error($http, $modern ? 400 : 200, $id, self::INVALID_PARAMS, "\"name\" must be a text and \"arguments\" an object");
					return;
				}
				$tool = AiTools::get($name);
				if($tool === null || !$this->ai->level->allows($tool->level)){
					$this->error($http, $modern ? 400 : 200, $id, self::INVALID_PARAMS, $tool === null ? "Unknown tool: $name" : "Tool \"$name\" is not allowed at the level the owner of the server has set");
					return;
				}
				$this->ai->call($tool, $arguments, function(string|array|AiImage $result, bool $failed) use ($http, $id, $modern) : void{
					$content = [];
					if($result instanceof AiImage){
						$content[] = ["type" => "image", "data" => base64_encode($result->toPng()), "mimeType" => "image/png"];
						$result = $result->caption;
					}
					if($result !== ""){
						$content[] = ["type" => "text", "text" => is_string($result) ? $result : self::encode($result)];
					}
					$this->result($http, $id, $modern, ["content" => $content, "isError" => $failed]);
				});
				return;
			default:
				$this->error($http, $modern ? 404 : 200, $id, self::UNKNOWN_METHOD, "Method not found");
		}
	}

	/** @return array{name: string, version: string} */
	private static function serverInfo() : array{
		return ["name" => VersionInfo::NAME, "version" => VersionInfo::BETTERPMMP_BUILD];
	}

	/** @param array<string, mixed> $result */
	private function result(HttpConnection $http, int|string $id, bool $modern, array $result) : void{
		if($modern){
			$result = ["resultType" => "complete"] + $result + ["_meta" => [self::META . "serverInfo" => self::serverInfo()]];
		}
		$http->answer(200, self::encode(["jsonrpc" => "2.0", "id" => $id, "result" => $result === [] ? (object) [] : $result]));
	}

	/** @param array<string, mixed>|null $data */
	private function error(HttpConnection $http, int $status, int|string|null $id, int $code, string $text, ?array $data = null) : void{
		$error = ["code" => $code, "message" => $text];
		if($data !== null){
			$error["data"] = $data;
		}
		$http->answer($status, self::encode(["jsonrpc" => "2.0", "id" => $id, "error" => $error]));
	}
}
