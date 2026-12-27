<?php

/*
 * BetterPMMP - jigsaw blocks
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\tile\JigsawBlock as TileJigsawBlock;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;

/** Jigsaw block for operators in creative mode: the screen stores pool, names and joint; /structure keeps them. */
class VanillaJigsawBlock extends GenericBedrockBlock{

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$rotation = 0;
		if($player !== null && Facing::axis($face) === \pocketmine\math\Axis::Y){
			$rotation = match(Facing::opposite($player->getHorizontalFacing())){
				Facing::EAST => 1,
				Facing::SOUTH => 2,
				Facing::WEST => 3,
				default => 0
			};
		}
		$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["facing_direction" => $face, "rotation" => $rotation]));
		return true;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player === null || !VanillaCommandBlock::canEdit($player)){
			return false;
		}
		$player->getNetworkSession()->sendDataPacket(ContainerOpenPacket::blockInv(0x7f, WindowTypes::JIGSAW_EDITOR, BlockPosition::fromVector3($this->position)));
		return true;
	}

	/** What the screen sent when it was closed. */
	public function applySettings(Player $player, CompoundTag $nbt) : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if($tile instanceof TileJigsawBlock && VanillaCommandBlock::canEdit($player)){
			$tile->setSettings($nbt);
			$world->setBlock($this->position, $this);
		}
	}
}
