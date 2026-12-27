<?php

/*
 * BetterPMMP - ice crystals
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\utils\SupportType;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function array_search;

/** Ice crystal: grows out of any full face and glows a little. */
class VanillaIceCrystal extends GenericBedrockBlock{
	private const FACES = [Facing::DOWN => "down", Facing::UP => "up", Facing::NORTH => "north", Facing::SOUTH => "south", Facing::WEST => "west", Facing::EAST => "east"];

	public function isSolid() : bool{ return false; }

	public function isTransparent() : bool{ return true; }

	public function getSupportType(int $facing) : SupportType{ return SupportType::NONE; }

	private function held(Block $at, int $face) : bool{
		$base = $at->getSide(Facing::opposite($face));
		return !\pocketmine\world\generator\vanilla\VanillaTrees::isLeaves($base) && $base->getSupportType($face) === SupportType::FULL;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if(!$this->held($blockReplace, $face)){
			return false;
		}
		$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["minecraft:block_face" => self::FACES[$face]]));
		return true;
	}

	public function onNearbyBlockChange() : void{
		$face = array_search((string) $this->getStateData()->getStates()["minecraft:block_face"]->getValue(), self::FACES, true);
		if($face === false || !$this->held($this, $face)){
			$this->position->getWorld()->useBreakOn($this->position);
		}
	}
}
