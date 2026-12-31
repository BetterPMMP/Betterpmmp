<?php

/*
 * BetterPMMP - a picture as the result of a tool.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\ai;

use function chr;
use function crc32;
use function gzcompress;
use function pack;
use function str_repeat;
use function strlen;
use function substr;

final class AiImage{
	private string $pixels;

	public function __construct(
		public readonly int $width,
		public readonly int $height,
		public readonly string $caption = "",
		int $background = 0xb8d4f0
	){
		$this->pixels = str_repeat(self::rgb($background), $width * $height);
	}

	private static function rgb(int $color) : string{
		return chr(($color >> 16) & 0xff) . chr(($color >> 8) & 0xff) . chr($color & 0xff);
	}

	/** Fills a rectangle; what lies outside of the picture is left out. */
	public function rect(int $x, int $y, int $w, int $h, int $color) : void{
		$x2 = \min($this->width, $x + $w);
		$y2 = \min($this->height, $y + $h);
		$x = \max(0, $x);
		$rgb = self::rgb($color);
		for($py = \max(0, $y); $py < $y2; ++$py){
			for($px = $x; $px < $x2; ++$px){
				$i = ($py * $this->width + $px) * 3;
				$this->pixels[$i] = $rgb[0];
				$this->pixels[$i + 1] = $rgb[1];
				$this->pixels[$i + 2] = $rgb[2];
			}
		}
	}

	/** The colour with another brightness (1 = unchanged). */
	public static function shade(int $color, float $factor) : int{
		$part = static fn(int $value) : int => \max(0, \min(255, (int) ($value * $factor)));
		return ($part(($color >> 16) & 0xff) << 16) | ($part(($color >> 8) & 0xff) << 8) | $part($color & 0xff);
	}

	public function toPng() : string{
		$rows = "";
		for($y = 0; $y < $this->height; ++$y){
			$rows .= "\0" . substr($this->pixels, $y * $this->width * 3, $this->width * 3);
		}
		$chunk = static fn(string $type, string $data) : string => pack("N", strlen($data)) . $type . $data . pack("N", crc32($type . $data));
		return "\x89PNG\r\n\x1a\n" .
			$chunk("IHDR", pack("NNCCCCC", $this->width, $this->height, 8, 2, 0, 0, 0)) .
			$chunk("IDAT", (string) gzcompress($rows, 6)) .
			$chunk("IEND", "");
	}
}
