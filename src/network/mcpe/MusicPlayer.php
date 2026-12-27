<?php

/*
 * BetterPMMP - the music of /music
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe;

use pocketmine\block\tile\Jukebox;
use pocketmine\network\mcpe\protocol\ClientboundUpdateSoundDataPacket;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\network\mcpe\protocol\StopSoundPacket;
use pocketmine\network\mcpe\protocol\types\sound\SoundDataEvent;
use pocketmine\Server;
use function array_shift;
use function count;
use function max;

/**
 * One track for everybody on the server. It is played as a sound with a handle, attached to every listener, so it can
 * be faded, changed in volume and stopped while it plays.
 */
final class MusicPlayer{
	/** Handles far away from those of jukeboxes ({@link \pocketmine\world\World::getNextSoundHandleId()}) */
	private const FIRST_HANDLE = 1 << 40;
	/** "loop" as a number of repetitions */
	private const LOOPS = 1_000_000;
	/** a sound started at volume 0 might be dropped by the client instead of faded in */
	private const SILENT = 0.01;

	private static int $handle = self::FIRST_HANDLE;
	/** @var array{string, int, bool}|null track, server tick of the start, loop */
	private static ?array $current = null;
	/** @var array{int, int}|null handle and server tick at which a faded out track is stopped */
	private static ?array $fading = null;
	/** @var list<array{string, float, float, bool}> track, volume, fade, loop */
	private static array $queue = [];

	/** Plays a track now; what is played or queued ends. */
	public static function play(Server $server, string $track, float $volume, float $fade, bool $loop) : void{
		self::$queue = [];
		self::start($server, $track, $volume, $fade, $loop);
	}

	/**
	 * Plays a track after the current one. The client does not tell when a track is over, so this needs one whose
	 * length is known (music discs); false if it is not.
	 */
	public static function queue(Server $server, string $track, float $volume, float $fade, bool $loop) : bool{
		if(self::remaining($server) === 0){
			self::play($server, $track, $volume, $fade, $loop);
			return true;
		}
		$last = self::$queue === [] ? self::$current : self::$queue[count(self::$queue) - 1];
		if($last === null || Jukebox::lengthOf($last[0]) === null){
			return false;
		}
		if(self::$queue === [] && self::$current !== null && self::$current[2]){
			//a loop: the next track starts when the round it is in ends
			$length = (int) Jukebox::lengthOf($last[0]) * 20;
			self::$current[1] = $server->getTick() - ($server->getTick() - self::$current[1]) % $length;
		}
		self::$queue[] = [$track, $volume, $fade, $loop];
		return true;
	}

	public static function stop(Server $server, float $fade) : void{
		self::$queue = [];
		self::end($server, $fade);
	}

	public static function setVolume(Server $server, float $volume) : void{
		if(self::$current !== null){
			self::update($server, self::$handle, SoundDataEvent::setVolume($volume));
		}
	}

	/** Called every server tick. */
	public static function tick(Server $server) : void{
		if(self::$fading !== null && $server->getTick() >= self::$fading[1]){
			self::update($server, self::$fading[0], SoundDataEvent::stop());
			self::$fading = null;
		}
		if(self::$current !== null && self::remaining($server) === 0){
			self::$current = null;
			$next = array_shift(self::$queue);
			if($next !== null){
				self::start($server, ...$next);
			}
		}
	}

	/** Ticks until the current track, or the current round of a loop that something is queued after, is over; null = not known. */
	private static function remaining(Server $server) : ?int{
		if(self::$current === null){
			return 0;
		}
		[$track, $since, $loop] = self::$current;
		$length = Jukebox::lengthOf($track);
		if($length === null || ($loop && self::$queue === [])){
			return null;
		}
		return max(0, $since + $length * 20 - $server->getTick());
	}

	private static function start(Server $server, string $track, float $volume, float $fade, bool $loop) : void{
		self::end($server, $fade);
		self::$current = [$track, $server->getTick(), $loop];
		++self::$handle;
		foreach($server->getOnlinePlayers() as $player){
			$session = $player->getNetworkSession();
			$session->sendDataPacket(StopSoundPacket::create("", false, true)); //the music of the game itself
			$at = $player->getPosition();
			$packet = PlaySoundPacket::create($track, $at->x, $at->y, $at->z, $fade > 0 ? self::SILENT : $volume, 1.0, $loop ? self::LOOPS : 0, true, self::$handle, null);
			$packet->attachedActorRuntimeId = $player->getId();
			$session->sendDataPacket($packet);
		}
		if($fade > 0){
			self::update($server, self::$handle, SoundDataEvent::fade($fade, $volume));
		}
	}

	private static function end(Server $server, float $fade) : void{
		if(self::$fading !== null){
			self::update($server, self::$fading[0], SoundDataEvent::stop());
			self::$fading = null;
		}
		if(self::$current === null){
			return;
		}
		self::$current = null;
		if($fade > 0){
			self::update($server, self::$handle, SoundDataEvent::fade($fade, 0.0));
			self::$fading = [self::$handle, $server->getTick() + (int) ($fade * 20)];
		}else{
			self::update($server, self::$handle, SoundDataEvent::stop());
		}
	}

	private static function update(Server $server, int $handle, SoundDataEvent $event) : void{
		$packet = ClientboundUpdateSoundDataPacket::create($handle, $event);
		foreach($server->getOnlinePlayers() as $player){
			$player->getNetworkSession()->sendDataPacket($packet);
		}
	}
}
