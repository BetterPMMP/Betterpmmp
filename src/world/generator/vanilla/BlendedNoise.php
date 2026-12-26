<?php

/*
 * BetterPMMP - blended terrain noise of the vanilla Nether and End.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use pocketmine\utils\Random;
use function floor;

/**
 * Terrain noise the way vanilla uses it for the Nether and the End: two 16
 * octave Perlin noises, blended by a third one with 8 octaves. The smearing
 * of the vertical axis is what gives both dimensions their ledges.
 */
final class BlendedNoise{
	private const GRADIENTS = [
		[1, 1, 0], [-1, 1, 0], [1, -1, 0], [-1, -1, 0], [1, 0, 1], [-1, 0, 1], [1, 0, -1], [-1, 0, -1],
		[0, 1, 1], [0, -1, 1], [0, 1, -1], [0, -1, -1], [1, 1, 0], [0, -1, 1], [-1, 1, 0], [0, -1, -1]
	];

	/** @var list<array{list<int>, float, float, float}> coarse octaves last */
	private array $min = [];
	/** @var list<array{list<int>, float, float, float}> */
	private array $max = [];
	/** @var list<array{list<int>, float, float, float}> */
	private array $main = [];
	private float $scaleXZ;
	private float $scaleY;

	public function __construct(Random $random, float $xzScale, float $yScale, private float $xzFactor, private float $yFactor, private float $smear){
		$this->scaleXZ = 684.412 * $xzScale;
		$this->scaleY = 684.412 * $yScale;
		for($i = 0; $i < 16; ++$i){
			$this->min[] = self::octave($random);
		}
		for($i = 0; $i < 16; ++$i){
			$this->max[] = self::octave($random);
		}
		for($i = 0; $i < 8; ++$i){
			$this->main[] = self::octave($random);
		}
	}

	/** @return array{list<int>, float, float, float} */
	private static function octave(Random $random) : array{
		$x = $random->nextFloat() * 256;
		$y = $random->nextFloat() * 256;
		$z = $random->nextFloat() * 256;
		$p = [];
		for($i = 0; $i < 256; ++$i){
			$p[$i] = $i;
		}
		for($i = 0; $i < 256; ++$i){
			$j = $i + $random->nextBoundedInt(256 - $i);
			[$p[$i], $p[$j]] = [$p[$j], $p[$i]];
		}
		for($i = 0; $i < 256; ++$i){
			$p[256 + $i] = $p[$i];
		}
		return [$p, $x, $y, $z];
	}

	/**
	 * Improved Perlin noise with vanilla's vertical smearing.
	 *
	 * @param array{list<int>, float, float, float} $octave
	 */
	private static function perlin(array $octave, float $x, float $y, float $z, float $step, float $limit) : float{
		[$p, $ox, $oy, $oz] = $octave;
		$x += $ox;
		$y += $oy;
		$z += $oz;
		$ix = floor($x);
		$iy = floor($y);
		$iz = floor($z);
		$x -= $ix;
		$y -= $iy;
		$z -= $iz;
		$sy = $y - floor(($limit >= 0 && $limit < $y ? $limit : $y) / $step + 1.0E-7) * $step;
		$ix = (int) $ix & 255;
		$iy = (int) $iy & 255;
		$iz = (int) $iz & 255;
		$a = $p[$ix] + $iy;
		$b = $p[$ix + 1] + $iy;
		$aa = $p[$a & 255] + $iz;
		$ab = $p[($a + 1) & 255] + $iz;
		$ba = $p[$b & 255] + $iz;
		$bb = $p[($b + 1) & 255] + $iz;
		$x1 = $x - 1;
		$y1 = $sy - 1;
		$z1 = $z - 1;
		$g = self::GRADIENTS;
		$u = $x * $x * $x * ($x * ($x * 6 - 15) + 10);
		$v = $y * $y * $y * ($y * ($y * 6 - 15) + 10);
		$w = $z * $z * $z * ($z * ($z * 6 - 15) + 10);
		$q = $g[$p[$aa & 255] & 15];
		$n0 = $q[0] * $x + $q[1] * $sy + $q[2] * $z;
		$q = $g[$p[$ba & 255] & 15];
		$n0 += $u * ($q[0] * $x1 + $q[1] * $sy + $q[2] * $z - $n0);
		$q = $g[$p[$ab & 255] & 15];
		$n1 = $q[0] * $x + $q[1] * $y1 + $q[2] * $z;
		$q = $g[$p[$bb & 255] & 15];
		$n1 += $u * ($q[0] * $x1 + $q[1] * $y1 + $q[2] * $z - $n1);
		$q = $g[$p[($aa + 1) & 255] & 15];
		$n2 = $q[0] * $x + $q[1] * $sy + $q[2] * $z1;
		$q = $g[$p[($ba + 1) & 255] & 15];
		$n2 += $u * ($q[0] * $x1 + $q[1] * $sy + $q[2] * $z1 - $n2);
		$q = $g[$p[($ab + 1) & 255] & 15];
		$n3 = $q[0] * $x + $q[1] * $y1 + $q[2] * $z1;
		$q = $g[$p[($bb + 1) & 255] & 15];
		$n3 += $u * ($q[0] * $x1 + $q[1] * $y1 + $q[2] * $z1 - $n3);
		$n0 += $v * ($n1 - $n0);
		$n2 += $v * ($n3 - $n2);
		return $n0 + $w * ($n2 - $n0);
	}

	public function get(float $x, float $y, float $z) : float{
		$x *= $this->scaleXZ;
		$y *= $this->scaleY;
		$z *= $this->scaleXZ;
		$mx = $x / $this->xzFactor;
		$my = $y / $this->yFactor;
		$mz = $z / $this->xzFactor;
		$step = $this->scaleY * $this->smear;
		$mainStep = $step / $this->yFactor;
		$sum = 0.0;
		$f = 1.0;
		foreach($this->main as $octave){
			$sum += self::perlin($octave, $mx * $f, $my * $f, $mz * $f, $mainStep * $f, $my * $f) / $f;
			$f /= 2;
		}
		$blend = ($sum / 10 + 1) / 2;
		$low = $high = 0.0;
		if($blend < 1){
			$f = 1.0;
			foreach($this->min as $octave){
				$low += self::perlin($octave, $x * $f, $y * $f, $z * $f, $step * $f, $y * $f) / $f;
				$f /= 2;
			}
		}
		if($blend > 0){
			$f = 1.0;
			foreach($this->max as $octave){
				$high += self::perlin($octave, $x * $f, $y * $f, $z * $f, $step * $f, $y * $f) / $f;
				$f /= 2;
			}
		}
		$blend = $blend < 0 ? 0.0 : ($blend > 1 ? 1.0 : $blend);
		return ($low + ($high - $low) * $blend) / 512 / 128;
	}
}
