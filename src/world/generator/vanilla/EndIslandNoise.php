<?php

/*
 * BetterPMMP - placement noise of the outer End islands.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla;

use function floor;
use function sqrt;

/**
 * Two dimensional simplex noise sampled on whole chunk coordinates, seeded the way the vanilla End is.
 * The random offset other noises use must not be added here: on whole numbers it would limit the values
 * the noise can reach, and with many seeds no outer island would ever appear.
 */
final class EndIslandNoise{
	private const GRADIENTS = [
		[1, 1], [-1, 1], [1, -1], [-1, -1], [1, 0], [-1, 0], [1, 0], [-1, 0], [0, 1], [0, -1], [0, 1], [0, -1]
	];
	private const MASK = (1 << 48) - 1;
	private const SKIPPED_CALLS = 17292;

	/** @var list<int> */
	private array $perm = [];
	private int $state;

	public function __construct(int $seed){
		$this->state = ($seed ^ 0x5DEECE66D) & self::MASK;
		for($i = 0; $i < self::SKIPPED_CALLS + 6; ++$i){ // the last six are the three unused offsets
			$this->next();
		}
		for($i = 0; $i < 256; ++$i){
			$this->perm[] = $i;
		}
		for($i = 0; $i < 256; ++$i){
			$j = $i + $this->nextInt(256 - $i);
			[$this->perm[$i], $this->perm[$j]] = [$this->perm[$j], $this->perm[$i]];
		}
	}

	/** 31 random bits of the 48 bit generator; split multiplication keeps it inside PHP's integers. */
	private function next() : int{
		$low = $this->state & 0xffffff;
		$high = $this->state >> 24;
		$this->state = ($low * 0x5DEECE66D + ((($high * 0xECE66D) & 0xffffff) << 24) + 0xB) & self::MASK;
		return $this->state >> 17;
	}

	private function nextInt(int $bound) : int{
		if(($bound & -$bound) === $bound){
			return ($bound * $this->next()) >> 31;
		}
		do{
			$bits = $this->next();
			$value = $bits % $bound;
		}while($bits - $value + $bound - 1 > 0x7fffffff);
		return $value;
	}

	private function corner(int $hash, float $x, float $y) : float{
		$t = 0.5 - $x * $x - $y * $y;
		if($t < 0){
			return 0.0;
		}
		[$gx, $gy] = self::GRADIENTS[$hash % 12];
		return $t * $t * $t * $t * ($gx * $x + $gy * $y);
	}

	/** Between -1 and 1. */
	public function get(int $x, int $z) : float{
		$f2 = 0.5 * (sqrt(3.0) - 1.0);
		$g2 = (3.0 - sqrt(3.0)) / 6.0;
		$s = ($x + $z) * $f2;
		$i = (int) floor($x + $s);
		$j = (int) floor($z + $s);
		$t = ($i + $j) * $g2;
		$x0 = $x - ($i - $t);
		$z0 = $z - ($j - $t);
		$i1 = $x0 > $z0 ? 1 : 0;
		$j1 = 1 - $i1;
		$p = $this->perm;
		$ii = $i & 255;
		$jj = $j & 255;
		return 70.0 * (
			$this->corner($p[($ii + $p[$jj]) & 255], $x0, $z0)
			+ $this->corner($p[($ii + $i1 + $p[($jj + $j1) & 255]) & 255], $x0 - $i1 + $g2, $z0 - $j1 + $g2)
			+ $this->corner($p[($ii + 1 + $p[($jj + 1) & 255]) & 255], $x0 - 1 + 2 * $g2, $z0 - 1 + 2 * $g2)
		);
	}
}
