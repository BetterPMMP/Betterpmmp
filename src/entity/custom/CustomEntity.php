<?php

/*
 * BetterPMMP - what every custom entity can do, no matter how it moves.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\riding\Rideable;

interface CustomEntity extends Rideable{

	public function getIdentifier() : string;

	public function getCustomType() : CustomEntityType;

	/** Index into the "textures" list of the settings. */
	public function getVariant() : int;

	public function setVariant(int $variant) : void;

	/**
	 * Plays an animation once for everyone who sees the entity.
	 *
	 * @param string $name a name from "animations" in the settings, or the full name in the animation file
	 */
	public function playAnimation(string $name) : void;

	/** Plays one of the entity's sounds: ambient, hurt, death, attack or shoot. */
	public function playSound(string $event) : void;
}
