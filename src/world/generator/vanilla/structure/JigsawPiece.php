<?php

/*
 * BetterPMMP - one placed template of a jigsaw structure.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

final class JigsawPiece{

	/**
	 * @param array<string, mixed> $element pool element
	 * @param array{int, int, int, int, int, int} $box
	 * @param int $groundDelta height of the ground above the lowest layer of the piece
	 */
	public function __construct(
		public readonly array $element,
		public readonly int $x,
		public readonly int $y,
		public readonly int $z,
		public readonly int $rotation,
		public readonly array $box,
		public readonly int $groundDelta
	){}

	/** Rigid pieces keep their shape (houses), others follow the ground (streets). */
	public function isRigid() : bool{
		return ($this->element["projection"] ?? "rigid") === "rigid";
	}

	public function isFeature() : bool{
		return $this->element["element_type"] === "minecraft:feature_pool_element";
	}
}
