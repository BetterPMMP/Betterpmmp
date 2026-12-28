<?php

/*
 * BetterPMMP - Java Edition bridge (managed ViaProxy).
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\network;

use pocketmine\BetterPMMPConfig;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\utils\Internet;
use Symfony\Component\Filesystem\Path;
use function array_push;
use function array_search;
use function array_slice;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function end;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function fopen;
use function glob;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function php_uname;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function rename;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function stream_get_contents;
use function strlen;
use function strtolower;
use function substr;
use function time;
use function trim;
use function unlink;
use function usleep;
use const PHP_OS_FAMILY;

/**
 * Lets Java Edition players join without any extra setup: BetterPMMP gets a
 * Java runtime (if none is installed) and ViaProxy, starts ViaProxy together
 * with the server (Java port -> local Bedrock port), restarts it if it crashes
 * and stops it on shutdown.
 *
 * Players coming through this proxy (from 127.0.0.1, no Xbox account) skip the
 * Xbox check; ViaProxy checks their Mojang account instead (online-mode) and
 * their names get a prefix so they cannot take a Bedrock player's name.
 * Configured in the "java-bridge" section of betterpmmp.yml.
 */
final class JavaBridge{

	private const RELEASES_URL = "https://api.github.com/repos/ViaVersion/ViaProxy/releases/latest";
	private const CI_JOB = "https://ci.viaversion.com/job/ViaProxy/";
	/** ViaProxy dev build the BetterViaBedrock plugin was tested with ("viaproxy-build: latest" uses the newest one) */
	public const TESTED_BUILD = 981;
	private const PLUGIN = "BetterViaBedrock.jar";
	/** BetterViaBedrock: BetterPMMP's Java bridge (the plugin in resources/java-bridge, powered by ViaProxy/ViaVersion/ViaBedrock) */
	public const BRIDGE_NAME = "BetterViaBedrock";
	public const BRIDGE_VERSION = "2.1.1";
	public const BRIDGE_JAVA_VERSIONS = "1.7.2 - 26.4.1";
	/** Name of the plugin jar before it became BetterViaBedrock (removed so it is not loaded twice) */
	private const LEGACY_PLUGIN = "BetterPMMP-Bridge.jar";
	private const JRE_URL = "https://api.adoptium.net/v3/binary/latest/21/ga/linux/%s/jre/hotspot/normal/eclipse";
	private const JAR = "ViaProxy.jar";
	private const MAX_RESTARTS = 5;

	/** @var resource|null */
	private static $process = null;
	private static bool $active = false;
	private static int $restarts = 0;
	/** @var list<string> */
	private static array $command = [];
	private static string $dir = "";
	private static int $logOffset = 0;
	/** How far proxy.log was copied into the server console */
	private static int $mirrorOffset = 0;
	private static int $lastProbeNotice = 0;
	private static ?\Logger $logger = null;
	private static bool $mismatchReported = false;
	private static int $versionChecks = 0;

	public static function isEnabled() : bool{
		return BetterPMMPConfig::flag("java-bridge", "enabled", true);
	}

	/** Whether a connection from this address comes through the proxy started by BetterPMMP. */
	public static function isBridgeAddress(string $ip) : bool{
		return self::$active && self::$process !== null && ($ip === "127.0.0.1" || $ip === "::1");
	}

	/**
	 * Diagnosis for Java building, written to the normal server log (no debug level needed).
	 * Turned off with java-bridge.build-log: false in betterpmmp.yml.
	 */
	public static function buildLog(string $message) : void{
		if(BetterPMMPConfig::flag("java-bridge", "build-log", true)){
			\GlobalLogger::get()->info("[Java-Bau] " . $message);
		}
	}

	/** Whether this player plays Java Edition through the bridge (no Xbox account, connected via the local proxy). */
	public static function isJavaPlayer(\pocketmine\player\Player $player) : bool{
		return $player->getXuid() === "" && self::isBridgeAddress($player->getNetworkSession()->getIp());
	}

	/** In-game name of a Java player (prefix + name, at most 16 characters). */
	public static function bridgeName(string $username) : string{
		$name = BetterPMMPConfig::string("java-bridge", "name-prefix", "J_") . $username;
		return strlen($name) > 16 ? substr($name, 0, 16) : $name;
	}

	/** Explains in the console why Java players get "Outdated client!" (ViaProxy speaks an older Bedrock version). */
	public static function reportProtocolMismatch(string $ip, int $protocol) : void{
		if(!self::isBridgeAddress($ip) || self::$mismatchReported){
			return;
		}
		self::$mismatchReported = true;
		$needed = \pocketmine\network\mcpe\protocol\ProtocolInfo::CURRENT_PROTOCOL;
		Server::getInstance()->getLogger()->warning("[BetterViaBedrock] ViaProxy spricht Bedrock-Protokoll $protocol, BetterPMMP braucht $needed (" . \pocketmine\network\mcpe\protocol\ProtocolInfo::MINECRAFT_VERSION_NETWORK . "). " .
			"Java-Spieler sehen \"Outdated client\". BetterPMMP sucht beim nächsten Start ein neueres ViaProxy (viaproxy-channel: dev).");
	}

	public static function start(Server $server) : void{
		if(!self::isEnabled() || self::$process !== null){
			return;
		}
		$logger = $server->getLogger();
		self::$dir = Path::join($server->getDataPath(), "java-bridge");
		if(!is_dir(self::$dir) && !@mkdir(self::$dir, 0777, true)){
			$logger->error("[BetterViaBedrock] Ordner " . self::$dir . " kann nicht erstellt werden");
			return;
		}
		$java = self::findJava($server);
		if($java === null){
			return;
		}
		$jar = Path::join(self::$dir, self::JAR);
		if(!self::ensureViaProxy($jar, $logger)){
			return;
		}
		self::installPlugin($logger);
		self::configureResourcePacks($logger);
		$port = BetterPMMPConfig::int("java-bridge", "port", 25565);
		$online = BetterPMMPConfig::flag("java-bridge", "online-mode", true);
		self::$command = [
			$java,
			"-Xmx" . BetterPMMPConfig::string("java-bridge", "memory", "512M"),
			"-Dbetterpmmp.fastBuildFix=" . (BetterPMMPConfig::flag("java-bridge", "fast-build-fix", true) ? "true" : "false"),
			"-Dbetterviabedrock.tabList=" . (BetterPMMPConfig::flag("java-bridge", "tab-branding", true) ? "true" : "false"),
			"-jar", $jar, "cli",
			"--bind-address", "0.0.0.0:" . $port,
			"--target-address", "127.0.0.1:" . $server->getPort(),
			"--target-version", BetterPMMPConfig::string("java-bridge", "target-version", "Bedrock 1.26.70"),
			"--proxy-online-mode", $online ? "true" : "false",
			"--auth-method", "NONE",
		];
		if(BetterPMMPConfig::flag("java-bridge", "all-java-versions", true)){
			//every Java version from 1.7.2 to the newest joins (ViaVersion, ViaBackwards, ViaRewind); a packet an older
			//client cannot translate is dropped instead of kicking the player
			array_push(self::$command, "--ignore-protocol-translation-errors", "true", "--suppress-client-protocol-errors", "true");
		}
		if(!self::launch()){
			$logger->error("[BetterViaBedrock] ViaProxy konnte nicht gestartet werden");
			return;
		}
		self::$active = true;
		$logger->info("[BetterViaBedrock] BetterViaBedrock läuft: Java-Spieler (Java 1.7.2 bis 26.4) können jetzt joinen, Port $port (Log: java-bridge/proxy.log)");
		if(!$online){
			$logger->warning("[BetterViaBedrock] online-mode ist aus: Java-Spieler können jeden Namen benutzen.");
		}
	}

	private static function launch() : bool{
		$log = Path::join(self::$dir, "proxy.log");
		clearstatcache();
		self::$logOffset = file_exists($log) ? (int) filesize($log) : 0;
		self::$mirrorOffset = self::$logOffset;
		$out = @fopen($log, "ab");
		if($out === false){
			return false;
		}
		$process = @proc_open(self::$command, [0 => ["pipe", "r"], 1 => $out, 2 => $out], $pipes, self::$dir);
		fclose($out);
		if(!is_resource($process)){
			return false;
		}
		self::$process = $process;
		return true;
	}

	/** Whether the bridge runs, and which ViaProxy build it uses (for /version). */
	public static function status() : array{
		$info = self::$dir === "" ? null : json_decode((string) @file_get_contents(Path::join(self::$dir, "viaproxy.json")), true);
		return [
			"running" => self::$active && self::$process !== null,
			"viaproxy" => is_array($info) && is_string($info["label"] ?? null) ? $info["label"] : null,
		];
	}

	/**
	 * Copies new lines of java-bridge/proxy.log into the server console, so BetterPMMP and BetterViaBedrock share
	 * one console (called every second; betterpmmp.yml java-bridge.console). Stack traces stay in proxy.log only.
	 */
	public static function mirrorConsole(Server $server) : void{
		if(self::$process === null || self::$dir === "" || !BetterPMMPConfig::flag("java-bridge", "console", true)){
			return;
		}
		$file = Path::join(self::$dir, "proxy.log");
		clearstatcache(false, $file);
		$size = @filesize($file);
		if($size === false || $size <= self::$mirrorOffset){
			if($size !== false && $size < self::$mirrorOffset){
				self::$mirrorOffset = 0; //log was replaced
			}
			return;
		}
		$data = @file_get_contents($file, false, null, self::$mirrorOffset, min($size - self::$mirrorOffset, 65536));
		if(!is_string($data) || $data === ""){
			return;
		}
		$end = strrpos($data, "\n");
		if($end === false){
			if(strlen($data) < 65536){
				return; //wait for the end of the line
			}
			$end = strlen($data) - 1;
		}
		self::$mirrorOffset += $end + 1;
		$logger = $server->getLogger();
		$shown = 0;
		foreach(self::withoutProbes(explode("\n", substr($data, 0, $end)), $logger) as $line){
			$line = rtrim((string) preg_replace('/\x1b\[[0-9;]*m/', '', $line));
			if($line === "" || preg_match('/^\s+(at |\.\.\. \d+ more)/', $line) === 1 || preg_match('/^[A-Z][a-z]{2}\.? \d{1,2}, \d{4} /', $line) === 1){
				continue; //stack trace lines, java.util.logging date lines
			}
			if(++$shown > 40){
				$logger->info("[" . self::BRIDGE_NAME . "] ... (mehr in java-bridge/proxy.log)");
				break;
			}
			$level = "info";
			if(preg_match('/^\[\d\d:\d\d:\d\d\] \[[^\]]*\/(INFO|WARN|ERROR|DEBUG)\] (?:\(([^)]*)\) )?(.*)$/', $line, $m) === 1){
				$level = match($m[1]){ "WARN" => "warning", "ERROR" => "error", "DEBUG" => "debug", default => "info" };
				$line = ($m[2] !== "" ? "(" . $m[2] . ") " : "") . $m[3];
			}elseif(preg_match('/^(INFORMATION|INFO|WARNUNG|WARNING|SCHWERWIEGEND|SEVERE): (.*)$/', $line, $m) === 1){
				$level = match($m[1]){ "WARNUNG", "WARNING" => "warning", "SCHWERWIEGEND", "SEVERE" => "error", default => "info" };
				$line = $m[2];
			}
			$line = str_replace("[BetterViaBedrock] ", "", $line);
			$logger->$level("[" . self::BRIDGE_NAME . "] " . TextFormat::clean($line));
		}
	}

	/**
	 * Port scanners send data that is no Minecraft handshake, and ViaVersion answers each with a long error. Those
	 * errors become one line every ten minutes at most; proxy.log keeps them in full.
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function withoutProbes(array $lines, \Logger $logger) : array{
		$isEntry = static fn(string $line) : bool => preg_match('/^(\x1b\[[0-9;]*m)*\[\d\d:\d\d:\d\d\] \[/', $line) === 1;
		$result = [];
		$found = false;
		for($i = 0, $count = count($lines); $i < $count; $i = $end){
			//a log entry and the lines of its error
			$end = $i + 1;
			while($end < $count && !$isEntry($lines[$end])){
				++$end;
			}
			$entry = array_slice($lines, $i, $end - $i);
			$text = implode("\n", $entry);
			if(str_contains($text, "InformativeException") && str_contains($text, "CLIENT_INTENTION") && str_contains($text, "IndexOutOfBoundsException")){
				$found = true;
			}else{
				array_push($result, ...$entry);
			}
		}
		if($found && time() - self::$lastProbeNotice >= 600){
			self::$lastProbeNotice = time();
			$logger->info("[" . self::BRIDGE_NAME . "] Ungültige Anfrage am Java-Port abgewiesen (meist ein Port-Scanner aus dem Internet, kein Spieler). Details: java-bridge/proxy.log");
		}
		return $result;
	}

	/** Restarts ViaProxy if it stopped (called every 10 seconds from the server tick). */
	public static function watchdog(Server $server) : void{
		if(self::$process === null || !self::$active){
			return;
		}
		if(self::$versionChecks < 6){ // first minute after start
			++self::$versionChecks;
			if(self::fixTargetVersion($server->getLogger())){
				self::$versionChecks = 0;
				return;
			}
		}
		$status = proc_get_status(self::$process);
		if($status["running"]){
			return;
		}
		proc_close(self::$process);
		self::$process = null;
		if(++self::$restarts > self::MAX_RESTARTS){
			self::$active = false;
			$server->getLogger()->error("[BetterViaBedrock] ViaProxy stürzt immer wieder ab (Exit-Code " . $status["exitcode"] . "), siehe java-bridge/proxy.log");
			return;
		}
		$server->getLogger()->warning("[BetterViaBedrock] ViaProxy wurde beendet (Exit-Code " . $status["exitcode"] . "), starte neu...");
		if(!self::launch()){
			self::$active = false;
		}
	}

	public static function stop() : void{
		self::$active = false;
		if(self::$process === null){
			return;
		}
		$process = self::$process;
		self::$process = null;
		@proc_terminate($process);
		for($i = 0; $i < 30 && proc_get_status($process)["running"]; ++$i){
			usleep(100_000);
		}
		if(proc_get_status($process)["running"]){
			@proc_terminate($process, 9);
		}
		proc_close($process);
	}

	/**
	 * ViaProxy renames its Bedrock version with every update ("Bedrock 1.26.70" ...).
	 * If it did not know the configured name it prints its list of versions:
	 * take the Bedrock one from there and restart with it.
	 */
	private static function fixTargetVersion(\Logger $logger) : bool{
		$log = @file_get_contents(Path::join(self::$dir, "proxy.log"), false, null, self::$logOffset);
		if(!is_string($log) || !str_contains($log, "Invalid target server version")){
			return false;
		}
		if(preg_match_all('/(Bedrock[^\r\n]*?\d+\.\d+(?:\.\d+)*)\s*$/m', $log, $m) < 1){
			return false;
		}
		$version = trim(end($m[1]));
		$index = array_search("--target-version", self::$command, true);
		if($index === false || !isset(self::$command[$index + 1]) || self::$command[$index + 1] === $version){
			return false;
		}
		self::$command[$index + 1] = $version;
		$logger->info("[BetterViaBedrock] ViaProxy nutzt jetzt \"$version\", starte neu...");
		$process = self::$process;
		self::$process = null;
		if($process !== null){
			@proc_terminate($process);
			for($i = 0; $i < 30 && proc_get_status($process)["running"]; ++$i){
				usleep(100_000);
			}
			proc_close($process);
		}
		if(!self::launch()){
			self::$active = false;
		}
		return true;
	}

	/** Java 17+ from java-path, the bundled runtime, or a freshly downloaded one. */
	private static function findJava(Server $server) : ?string{
		$logger = $server->getLogger();
		$configured = BetterPMMPConfig::string("java-bridge", "java-path", "java");
		foreach([$configured, self::bundledJava()] as $candidate){
			if($candidate !== null && ($version = self::javaVersion($candidate)) !== null && $version >= 17){
				return $candidate;
			}
		}
		if(!BetterPMMPConfig::flag("java-bridge", "auto-download", true)){
			$logger->error("[BetterViaBedrock] Java 17 oder neuer fehlt. Installieren oder java-path in betterpmmp.yml setzen.");
			return null;
		}
		if(PHP_OS_FAMILY !== "Linux"){
			$logger->error("[BetterViaBedrock] Java 17 oder neuer fehlt und kann nur unter Linux automatisch geladen werden. Bitte Java installieren.");
			return null;
		}
		$arch = strtolower(php_uname("m"));
		$arch = match(true){
			$arch === "x86_64" || $arch === "amd64" => "x64",
			$arch === "aarch64" || $arch === "arm64" => "aarch64",
			default => null,
		};
		if($arch === null){
			$logger->error("[BetterViaBedrock] Java fehlt und für diese CPU gibt es keinen automatischen Download. Bitte Java 17+ installieren.");
			return null;
		}
		$logger->info("[BetterViaBedrock] Java nicht gefunden, lade Java 21 (Eclipse Temurin) herunter...");
		$archive = Path::join(self::$dir, "jre.tar.gz");
		$result = Internet::getURL(sprintf(self::JRE_URL, $arch), 300, ["User-Agent: BetterPMMP"], $err);
		if($result === null || $result->getCode() !== 200 || strlen($result->getBody()) < 1_000_000 || @file_put_contents($archive, $result->getBody()) === false){
			$logger->error("[BetterViaBedrock] Java-Download fehlgeschlagen" . (is_string($err) && $err !== "" ? ": $err" : "") . ". Bitte Java 17+ installieren.");
			return null;
		}
		try{
			(new \PharData($archive))->extractTo(Path::join(self::$dir, "jre"), null, true);
		}catch(\Throwable $e){
			$logger->error("[BetterViaBedrock] Java konnte nicht entpackt werden: " . $e->getMessage());
			return null;
		}finally{
			@unlink($archive);
			@unlink(Path::join(self::$dir, "jre.tar"));
		}
		$java = self::bundledJava();
		if($java === null){
			$logger->error("[BetterViaBedrock] Entpacktes Java nicht gefunden");
			return null;
		}
		@chmod($java, 0755);
		foreach(glob(Path::join(dirname($java, 2), "lib", "jspawnhelper")) ?: [] as $helper){
			@chmod($helper, 0755);
		}
		if(self::javaVersion($java) === null){
			$logger->error("[BetterViaBedrock] Heruntergeladenes Java startet nicht");
			return null;
		}
		$logger->info("[BetterViaBedrock] Java 21 bereit");
		return $java;
	}

	private static function bundledJava() : ?string{
		$found = glob(Path::join(self::$dir, "jre", "*", "bin", "java"));
		return is_array($found) && isset($found[0]) ? $found[0] : null;
	}

	private static function javaVersion(string $java) : ?int{
		$process = @proc_open([$java, "-version"], [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
		if(!is_resource($process)){
			return null;
		}
		$output = stream_get_contents($pipes[2]) . stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		if(proc_close($process) !== 0 || preg_match('/version "(\d+)(?:\.(\d+))?/', (string) $output, $m) !== 1){
			return null;
		}
		return $m[1] === "1" && isset($m[2]) ? (int) $m[2] : (int) $m[1];
	}

	/**
	 * Makes sure java-bridge/ViaProxy.jar exists and is up to date. BetterPMMP
	 * always speaks the newest Bedrock protocol, which the stable ViaProxy
	 * releases often support only weeks later ("Outdated client!"), so the
	 * dev builds from the ViaVersion CI are used by default (channel "dev").
	 * Checked on every start; without internet the existing jar is kept.
	 */
	private static function ensureViaProxy(string $jar, \Logger $logger) : bool{
		$exists = file_exists($jar);
		if(!BetterPMMPConfig::flag("java-bridge", "auto-download", true)){
			if(!$exists){
				$logger->error("[BetterViaBedrock] $jar fehlt. ViaProxy.jar herunterladen und dort ablegen (oder auto-download: true).");
			}
			return $exists;
		}
		$infoFile = Path::join(self::$dir, "viaproxy.json");
		$info = $exists ? json_decode((string) @file_get_contents($infoFile), true) : null;
		$installed = is_array($info) && is_string($info["id"] ?? null) ? $info["id"] : "";

		$channel = strtolower(BetterPMMPConfig::string("java-bridge", "viaproxy-channel", "dev"));
		$candidate = $channel === "stable" ? self::latestRelease() : (self::latestDevBuild() ?? self::latestRelease());
		if($candidate === null){
			if($exists){
				$logger->warning("[BetterViaBedrock] Keine Verbindung zum ViaProxy-Download, nutze vorhandene ViaProxy.jar");
				return true;
			}
			$logger->error("[BetterViaBedrock] ViaProxy konnte nicht gefunden werden. ViaProxy.jar selbst in java-bridge/ ablegen.");
			return false;
		}
		[$id, $url, $label] = $candidate;
		if($exists && $installed === $id){
			return true;
		}
		$logger->info("[BetterViaBedrock] Lade $label herunter...");
		$result = Internet::getURL($url, 180, ["User-Agent: BetterPMMP"], $err);
		if($result === null || $result->getCode() !== 200 || strlen($result->getBody()) < 100_000 || substr($result->getBody(), 0, 2) !== "PK"){
			$logger->error("[BetterViaBedrock] Download von $label fehlgeschlagen" . (is_string($err) && $err !== "" ? ": $err" : ""));
			return $exists;
		}
		$tmp = $jar . ".new";
		if(@file_put_contents($tmp, $result->getBody()) === false || !@rename($tmp, $jar)){
			@unlink($tmp);
			$logger->error("[BetterViaBedrock] $jar kann nicht gespeichert werden");
			return $exists;
		}
		@file_put_contents($infoFile, json_encode(["id" => $id, "label" => $label]));
		$logger->info("[BetterViaBedrock] $label installiert (" . (int) (strlen($result->getBody()) / 1024) . " KB)");
		return true;
	}

	/**
	 * Puts the BetterViaBedrock plugin (shipped with BetterPMMP) into java-bridge/plugins/. It adds what
	 * ViaBedrock is missing: chest menus of every size and inventory clicks (performed by BetterPMMP).
	 */
	private static function installPlugin(\Logger $logger) : void{
		$source = Path::join(\pocketmine\RESOURCE_PATH, "java-bridge", self::PLUGIN);
		$data = @file_get_contents($source);
		if($data === false){
			$logger->warning("[BetterViaBedrock] " . self::PLUGIN . " fehlt in BetterPMMP, Kisten-Menüs und Inventar-Klicks gehen für Java-Spieler nicht");
			return;
		}
		$dir = Path::join(self::$dir, "plugins");
		$target = Path::join($dir, self::PLUGIN);
		$legacy = Path::join($dir, self::LEGACY_PLUGIN);
		if(file_exists($legacy)){
			@unlink($legacy);
		}
		if(file_exists($target) && @file_get_contents($target) === $data){
			return;
		}
		if((!is_dir($dir) && !@mkdir($dir, 0777, true)) || @file_put_contents($target, $data) === false){
			$logger->warning("[BetterViaBedrock] " . self::PLUGIN . " konnte nicht nach $dir kopiert werden");
			return;
		}
		$logger->info("[BetterViaBedrock] " . self::PLUGIN . " installiert (BetterViaBedrock: Java 26.4, Kisten-Menüs, Inventar und Handel für Java-Spieler, powered by ViaProxy, ViaVersion und ViaBedrock)");
	}

	/**
	 * ViaBedrock converts the server's Bedrock resource pack for Java clients and offers it from a small HTTP
	 * server. By default that server listens on 127.0.0.1 only, which a remote Java client cannot reach
	 * ("Client resource pack download/load failed"). Make it public on a fixed port with the server's address.
	 */
	private static function configureResourcePacks(\Logger $logger) : void{
		$port = BetterPMMPConfig::int("java-bridge", "resource-pack-port", 25566);
		if($port <= 0){
			return; // switched off
		}
		$address = trim(BetterPMMPConfig::string("java-bridge", "public-address", ""));
		if($address === ""){
			$ip = Internet::getIP();
			$address = is_string($ip) ? trim($ip) : "";
		}
		if(preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $address) !== 1){
			$address = ""; //a newline or space in the address breaks viabedrock.yml and ViaProxy does not start
		}
		if($address === ""){
			$logger->warning("[BetterViaBedrock] Öffentliche Adresse unbekannt, Texture-Packs für Java aus. Bitte java-bridge.public-address in betterpmmp.yml setzen.");
			return;
		}
		$file = Path::join(self::$dir, "viabedrock.yml");
		$yaml = file_exists($file) ? (string) @file_get_contents($file) : "";
		//repair files broken by older versions (address with a line break): drop lines that are not "key: value"
		$yaml = implode("\n", array_filter(explode("\n", str_replace("\r", "", $yaml)), fn(string $l) : bool =>
			$l === "" || preg_match('/^(\s|#|[A-Za-z0-9_.\-]+:)/', $l) === 1));
		$values = [
			"translate-resource-packs" => "true",
			"resource-pack-host" => "0.0.0.0",
			"resource-pack-port" => (string) $port,
			"resource-pack-url" => '"http://' . $address . ':' . $port . '/"',
		];
		foreach($values as $key => $value){
			$line = $key . ": " . $value;
			$count = 0;
			$yaml = (string) preg_replace('/^' . preg_quote($key, '/') . ':.*$/m', $line, $yaml, 1, $count);
			if($count === 0){
				$yaml = rtrim($yaml) . ($yaml === "" ? "" : "\n") . $line . "\n";
			}
		}
		if(@file_put_contents($file, $yaml) === false){
			$logger->warning("[BetterViaBedrock] $file kann nicht geschrieben werden");
			return;
		}
		$logger->info("[BetterViaBedrock] Texture-Packs für Java: http://$address:$port/ (Port $port TCP freigeben)");
	}

	/** @return array{string, string, string}|null [id, download url, label] of the ViaProxy dev build to use */
	private static function latestDevBuild() : ?array{
		$wanted = strtolower(BetterPMMPConfig::string("java-bridge", "viaproxy-build", (string) self::TESTED_BUILD));
		//a build older than the one the bundled BetterViaBedrock plugin was built against breaks it (Java 26.4 login)
		$builds = $wanted === "latest" ? ["lastSuccessfulBuild"] : [(string) max((int) $wanted, self::TESTED_BUILD), "lastSuccessfulBuild"];
		foreach($builds as $build){
			$found = self::devBuild(self::CI_JOB . $build . "/");
			if($found !== null){
				return $found;
			}
		}
		return null;
	}

	/** @return array{string, string, string}|null */
	private static function devBuild(string $buildUrl) : ?array{
		$result = Internet::getURL($buildUrl . "api/json?tree=number,artifacts%5BfileName,relativePath%5D", 15, ["User-Agent: BetterPMMP"]);
		$data = $result === null || $result->getCode() !== 200 ? null : json_decode($result->getBody(), true);
		if(!is_array($data) || !is_array($data["artifacts"] ?? null)){
			return null;
		}
		$number = (int) ($data["number"] ?? 0);
		foreach($data["artifacts"] as $artifact){
			$name = is_array($artifact) && is_string($artifact["fileName"] ?? null) ? $artifact["fileName"] : "";
			$path = is_array($artifact) && is_string($artifact["relativePath"] ?? null) ? $artifact["relativePath"] : "";
			$lower = strtolower($name);
			if(str_ends_with($lower, ".jar") && !str_contains($lower, "java8") && !str_contains($lower, "sources") && !str_contains($lower, "javadoc")){
				return ["dev-$number", $buildUrl . "artifact/" . $path, "ViaProxy Dev-Build #$number ($name)"];
			}
		}
		return null;
	}

	/** @return array{string, string, string}|null [id, download url, label] of the newest stable ViaProxy release */
	private static function latestRelease() : ?array{
		$result = Internet::getURL(self::RELEASES_URL, 15, ["User-Agent: BetterPMMP", "Accept: application/vnd.github+json"]);
		$data = $result === null || $result->getCode() !== 200 ? null : json_decode($result->getBody(), true);
		if(!is_array($data) || !is_array($data["assets"] ?? null)){
			return null;
		}
		$tag = is_string($data["tag_name"] ?? null) ? $data["tag_name"] : "?";
		foreach($data["assets"] as $asset){
			$name = is_array($asset) && is_string($asset["name"] ?? null) ? $asset["name"] : "";
			if(str_ends_with($name, ".jar") && !str_contains(strtolower($name), "java8") && is_string($asset["browser_download_url"] ?? null)){
				return ["release-$tag", $asset["browser_download_url"], "ViaProxy $tag ($name)"];
			}
		}
		return null;
	}
}
