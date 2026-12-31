<?php

/*
 * BetterPMMP - one HTTP request of an AI client.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use function count;
use function explode;
use function fclose;
use function fread;
use function fwrite;
use function microtime;
use function preg_match;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Reads one request and writes one answer, without ever blocking the server. The connection is closed afterwards.
 */
final class HttpConnection{
	private const MAX_HEADER = 16 * 1024;
	private const MAX_BODY = 4 * 1024 * 1024;
	/** seconds a client may take to send its request or to read the answer */
	private const TIMEOUT = 20;
	private const REASONS = [200 => "OK", 202 => "Accepted", 400 => "Bad Request", 401 => "Unauthorized", 403 => "Forbidden", 404 => "Not Found", 405 => "Method Not Allowed", 411 => "Length Required", 413 => "Content Too Large", 431 => "Request Header Fields Too Large", 503 => "Service Unavailable"];

	private string $in = "";
	private string $out = "";
	private float $since;
	private bool $received = false;
	private bool $answered = false;
	private int $length = -1;

	public string $method = "";
	public string $path = "";
	/** @var array<string, string> lower case name => value */
	public array $headers = [];
	public string $body = "";

	/** @param resource $socket */
	public function __construct(private $socket){
		$this->since = microtime(true);
	}

	/** Reads what has arrived; true as soon as the request is complete. */
	public function read() : bool{
		if($this->received || $this->answered){
			return false;
		}
		for($i = 0; $i < 16; ++$i){
			$data = @fread($this->socket, 65536);
			if($data === false || $data === ""){
				break;
			}
			$this->in .= $data;
		}
		if($this->length < 0 && !$this->readHeader()){
			return false;
		}
		if(strlen($this->in) < $this->length){
			return false;
		}
		$this->body = substr($this->in, 0, $this->length);
		$this->in = "";
		return $this->received = true;
	}

	private function readHeader() : bool{
		$end = strpos($this->in, "\r\n\r\n");
		if($end === false ? strlen($this->in) > self::MAX_HEADER : $end > self::MAX_HEADER){
			$this->answer(431);
			return false;
		}
		if($end === false){
			return false;
		}
		$lines = explode("\r\n", substr($this->in, 0, $end));
		$this->in = substr($this->in, $end + 4);
		if(preg_match('#^([A-Z]+) (/[^ ?]*)(?:\?[^ ]*)? HTTP/1\.[01]$#', $lines[0], $m) !== 1){
			$this->answer(400);
			return false;
		}
		[, $this->method, $this->path] = $m;
		for($i = 1; $i < count($lines); ++$i){
			$parts = explode(":", $lines[$i], 2);
			$name = strtolower($parts[0]);
			if(count($parts) !== 2 || isset($this->headers[$name]) && ($name === "content-length" || $name === "host" || $name === "authorization")){
				$this->answer(400);
				return false;
			}
			$this->headers[$name] = trim($parts[1]);
		}
		if(isset($this->headers["transfer-encoding"])){
			$this->answer(411);
			return false;
		}
		$length = $this->headers["content-length"] ?? "0";
		if(preg_match('/^\d{1,10}$/', $length) !== 1){
			$this->answer(400);
			return false;
		}
		if((int) $length > self::MAX_BODY){
			$this->answer(413);
			return false;
		}
		$this->length = (int) $length;
		if(strtolower($this->headers["expect"] ?? "") === "100-continue"){
			$this->out = "HTTP/1.1 100 Continue\r\n\r\n";
			$this->write();
		}
		return true;
	}

	/** @param array<string, string> $headers */
	public function answer(int $status, string $json = "", array $headers = []) : void{
		if($this->answered){
			return;
		}
		$this->answered = true;
		$this->since = microtime(true);
		$this->out .= "HTTP/1.1 $status " . (self::REASONS[$status] ?? "Error") . "\r\nConnection: close\r\nCache-Control: no-store\r\nContent-Length: " . strlen($json) . "\r\n";
		if($json !== ""){
			$headers["Content-Type"] = "application/json";
		}
		foreach($headers as $name => $value){
			$this->out .= "$name: $value\r\n";
		}
		$this->out .= "\r\n" . $json;
		$this->write();
	}

	private function write() : void{
		while($this->out !== ""){
			$n = @fwrite($this->socket, substr($this->out, 0, 262144));
			if($n === false || $n === 0){
				return;
			}
			$this->out = substr($this->out, $n);
		}
	}

	/** Whether the connection is finished and can be forgotten. */
	public function tick() : bool{
		$this->write();
		if($this->answered && $this->out === ""){
			return true;
		}
		if($this->received && !$this->answered){
			return false; //a tool is working
		}
		return microtime(true) - $this->since > self::TIMEOUT || (!$this->answered && \feof($this->socket));
	}

	public function close() : void{
		@\stream_socket_shutdown($this->socket, \STREAM_SHUT_WR);
		@fclose($this->socket);
	}
}
