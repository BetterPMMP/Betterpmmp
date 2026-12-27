<?php

/*
 * BetterPMMP - copper chests and decorated pots.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block;

use pocketmine\block\tile\Chest as TileChest;
use pocketmine\block\tile\DecoratedPot as TileDecoratedPot;
use pocketmine\block\utils\CopperOxidation;
use pocketmine\block\utils\CopperWeathering;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\sound\VanillaSound;
use function array_search;
use function str_contains;
use function str_starts_with;

/** Copper chests: a normal 27-slot chest (core chest block entity) that faces the player. */
class VanillaCopperChest extends GenericBedrockBlock{
	use BedrockShapeStates;

	private const STAGES = ["" => CopperOxidation::NONE, "exposed_" => CopperOxidation::EXPOSED, "weathered_" => CopperOxidation::WEATHERED, "oxidized_" => CopperOxidation::OXIDIZED];

	public function isWaxed() : bool{
		return str_starts_with($this->getBedrockName(), "minecraft:waxed_");
	}

	public function getOxidation() : CopperOxidation{
		foreach(self::STAGES as $prefix => $stage){
			if($prefix !== "" && str_contains($this->getBedrockName(), $prefix)){
				return $stage;
			}
		}
		return CopperOxidation::NONE;
	}

	/** The same chest (direction, place) in another stage; every stage is a block of its own in Bedrock. */
	private function variant(CopperOxidation $oxidation, bool $waxed) : self{
		$prefix = array_search($oxidation, self::STAGES, true);
		$block = ExtraVanillaBlocks::get("minecraft:" . ($waxed ? "waxed_" : "") . $prefix . "copper_chest");
		if(!$block instanceof self){
			return $this;
		}
		$direction = $this->getStateData()->getState("minecraft:cardinal_direction");
		$new = $direction !== null ? $block->withProperties(["minecraft:cardinal_direction" => (string) $direction->getValue()]) : clone $block;
		if($this->position->isValid()){
			$new->position($this->position->getWorld(), $this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ());
		}
		return $new;
	}

	/** This chest with its front to a side (Facing::NORTH ...). */
	public function facing(int $facing) : self{
		return $this->withProperties(["minecraft:cardinal_direction" => self::cardinalName($facing)]);
	}

	public function setOxidation(CopperOxidation $oxidation) : self{ return $this->variant($oxidation, $this->isWaxed()); }

	public function setWaxed(bool $waxed) : self{ return $this->variant($this->getOxidation(), $waxed); }

	/** Honeycomb waxes the chest, an axe takes off the wax or a layer of oxidation. Returns whether it did something. */
	public function treat(Item $item, ?Player $player) : bool{
		if($item->getTypeId() === \pocketmine\item\ItemTypeIds::HONEYCOMB && !$this->isWaxed()){
			$new = $this->setWaxed(true);
			$item->pop();
			$sound = new \pocketmine\world\sound\CopperWaxApplySound();
			$step = "on";
		}elseif($item instanceof \pocketmine\item\Axe && $this->isWaxed()){
			$new = $this->setWaxed(false);
			$item->applyDamage(1);
			$sound = new \pocketmine\world\sound\CopperWaxRemoveSound();
			$step = "off";
		}elseif($item instanceof \pocketmine\item\Axe && ($younger = $this->getOxidation()->getPrevious()) !== null){
			$new = $this->setOxidation($younger);
			$item->applyDamage(1);
			$sound = new \pocketmine\world\sound\ScrapeSound();
			$step = null;
		}else{
			return false;
		}
		$world = $this->position->getWorld();
		CopperWeathering::replace($this, $new);
		$world->addSound($this->position, $sound);
		if($player !== null && $step !== null){
			\pocketmine\achievement\Achievements::step($player, "wax_on_wax_off", $step);
		}
		return true;
	}

	public function ticksRandomly() : bool{
		return !$this->isWaxed() && $this->getOxidation() !== CopperOxidation::OXIDIZED;
	}

	public function onRandomTick() : void{
		CopperWeathering::tick($this);
	}

	public function isSolid() : bool{ return false; }
	public function isTransparent() : bool{ return true; }

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(0.025, 0, 0.025)->trim(Facing::UP, 0.05)];
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$facing = $player !== null ? Facing::opposite($player->getHorizontalFacing()) : Facing::SOUTH;
		$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["minecraft:cardinal_direction" => self::cardinalName($facing)]));
		return true;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player === null || !$this->getSide(Facing::UP)->isTransparent()){
			return true;
		}
		$tile = $this->position->getWorld()->getTile($this->position);
		if($tile instanceof TileChest && $tile->canOpenWith($item->getCustomName())){
			$player->setCurrentWindow($tile->getInventory());
		}
		return true;
	}
}

/** Decorated pots: right-click puts one item in (up to a stack of one type); breaking drops them. */
class VanillaDecoratedPot extends GenericBedrockBlock{
	use BedrockShapeStates;

	public function isSolid() : bool{ return false; }
	public function isTransparent() : bool{ return true; }

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(1 / 16, 0, 1 / 16)];
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		// Bedrock "direction": 0 south, 1 west, 2 north, 3 east
		$facing = $player !== null ? Facing::opposite($player->getHorizontalFacing()) : Facing::SOUTH;
		$direction = match($facing){
			Facing::WEST => 1,
			Facing::NORTH => 2,
			Facing::EAST => 3,
			default => 0,
		};
		$tx->addBlock($blockReplace->getPosition(), $this->withProperties(["direction" => $direction]));
		return true;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDecoratedPot || $item->isNull()){
			return false;
		}
		$stored = $tile->getItem();
		if(!$stored->isNull() && (!$stored->canStackWith($item) || $stored->getCount() >= $stored->getMaxStackSize())){
			$world->addSound($this->position, new VanillaSound(LevelSoundEvent::BLOCK_DECORATED_POT_INSERT_FAIL));
			return true;
		}
		$one = (clone $item)->setCount(1);
		$tile->setItem($stored->isNull() ? $one : $stored->setCount($stored->getCount() + 1));
		if($player === null || $player->hasFiniteResources()){
			$item->pop();
		}
		$world->addSound($this->position, new VanillaSound(LevelSoundEvent::BLOCK_DECORATED_POT_INSERT));
		return true;
	}
}
