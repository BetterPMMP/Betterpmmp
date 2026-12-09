<?php

/*
 * BetterPMMP - block network id hashes.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\convert;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use function hash;
use function hexdec;
use function ksort;
use function pack;
use function strlen;

/**
 * The id a Bedrock client gives a block state when the server says "block network ids are hashes": FNV-1a 32 of
 * the little-endian NBT {name, states (keys sorted)} without version. With hashes the client does not need the
 * server's block list in the same order, so clients of other versions see the same blocks.
 */
final class BlockNetworkHash{

	private function __construct(){}

	/** @param Tag[] $states */
	public static function hash(string $name, array $states) : int{
		if($name === "minecraft:unknown"){
			return -2;
		}
		ksort($states, SORT_STRING);
		$data = "\x0a\x00\x00" . "\x08" . self::str("name") . self::str($name) . "\x0a" . self::str("states");
		foreach($states as $key => $tag){
			$data .= match(true){
				$tag instanceof StringTag => "\x08" . self::str((string) $key) . self::str($tag->getValue()),
				$tag instanceof ByteTag => "\x01" . self::str((string) $key) . pack("C", $tag->getValue() & 0xff),
				$tag instanceof ShortTag => "\x02" . self::str((string) $key) . pack("v", $tag->getValue() & 0xffff),
				$tag instanceof IntTag => "\x03" . self::str((string) $key) . pack("V", $tag->getValue() & 0xffffffff),
				default => throw new \InvalidArgumentException("Unexpected block state property type " . $tag::class),
			};
		}
		$data .= "\x00\x00";
		$hash = (int) hexdec(hash("fnv1a32", $data));
		return $hash >= 0x80000000 ? $hash - 0x100000000 : $hash; //sent as a signed 32-bit number
	}

	private static function str(string $value) : string{
		return pack("v", strlen($value)) . $value;
	}
}
