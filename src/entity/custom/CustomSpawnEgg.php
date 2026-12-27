<?php

/*
 * BetterPMMP - spawns a custom entity, also from dispensers and in monster spawners.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\custom;

use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\SpawnEgg;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class CustomSpawnEgg extends SpawnEgg{

	public function __construct(ItemIdentifier $identifier, string $name, private string $entityId){
		parent::__construct($identifier, $name);
	}

	protected function createEntity(World $world, Vector3 $pos, float $yaw, float $pitch) : Entity{
		return CustomEntities::create($this->entityId, Location::fromObject($pos, $world, $yaw, $pitch));
	}

	protected function spawnerEntityId() : string{
		return $this->entityId;
	}
}
