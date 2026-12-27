<?php

/*
 * BetterPMMP - draws the spawn egg of a custom entity in its two colours.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use function abs;
use function crc32;
use function gzcompress;
use function hexdec;
use function max;
use function md5;
use function min;
use function pack;
use function sprintf;
use function strlen;
use function substr;

final class SpawnEggTexture{
	private const SIZE = 16;
	/** half the width of the egg in each row, from top to bottom */
	private const ROWS = [0, 2, 3, 4, 4, 5, 5, 6, 6, 6, 6, 6, 5, 4, 0, 0];
	/** x, y, width, height */
	private const SPOTS = [[6, 3, 2, 2], [10, 5, 2, 1], [4, 7, 2, 2], [8, 8, 3, 2], [12, 9, 1, 2], [5, 11, 2, 1], [9, 12, 2, 1]];

	private function __construct(){
		//NOOP
	}

	/** @return array{string, string} two colours that always are the same for an id */
	public static function defaultColors(string $id) : array{
		$hash = md5($id);
		$hue = hexdec(substr($hash, 0, 4)) % 360;
		return [self::hue($hue, 0.75), self::hue(($hue + 150 + hexdec(substr($hash, 4, 2)) % 60) % 360, 0.45)];
	}

	private static function hue(int $hue, float $value) : string{
		$parts = [];
		foreach([5, 3, 1] as $n){
			$k = ($n + $hue / 60) - 6 * (int) (($n + $hue / 60) / 6);
			$parts[] = (int) (255 * $value * (1 - 0.6 * max(0, min($k, 4 - $k, 1))));
		}
		return sprintf("#%02x%02x%02x", $parts[0], $parts[1], $parts[2]);
	}

	/** @return string PNG file */
	public static function draw(string $base, string $spots) : string{
		$pixels = "";
		for($y = 0; $y < self::SIZE; ++$y){
			$pixels .= "\0"; //no filter
			for($x = 0; $x < self::SIZE; ++$x){
				$half = self::ROWS[$y];
				$distance = abs($x - 7.5);
				if($distance > $half){
					$pixels .= "\0\0\0\0";
					continue;
				}
				$color = $base;
				foreach(self::SPOTS as [$sx, $sy, $w, $h]){
					if($x >= $sx && $x < $sx + $w && $y >= $sy && $y < $sy + $h){
						$color = $spots;
					}
				}
				//darker outline, lighter towards the top left
				$edge = $distance + 1 > $half || self::ROWS[$y - 1] < $distance || self::ROWS[$y + 1] < $distance;
				$light = $edge ? 0.55 : 1.12 - ($x + $y) * 0.016;
				foreach([1, 3, 5] as $offset){
					$pixels .= pack("C", (int) min(255, hexdec(substr($color, $offset, 2)) * $light));
				}
				$pixels .= "\xff";
			}
		}
		return "\x89PNG\r\n\x1a\n" .
			self::chunk("IHDR", pack("NNCCCCC", self::SIZE, self::SIZE, 8, 6, 0, 0, 0)) .
			self::chunk("IDAT", (string) gzcompress($pixels, 9)) .
			self::chunk("IEND", "");
	}

	private static function chunk(string $type, string $data) : string{
		return pack("N", strlen($data)) . $type . $data . pack("N", crc32($type . $data));
	}
}
