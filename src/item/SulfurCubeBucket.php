<?php

/*
 * BetterPMMP - bucket with a sulfur cube
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item;

use pocketmine\block\Block;
use pocketmine\entity\Location;
use pocketmine\entity\SulfurCubeMob;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\sound\VanillaSound;
use function mt_rand;

/** A caught sulfur cube with the block it holds; there is no water in this bucket. */
class SulfurCubeBucket extends GenericBedrockItem{
	private const TAG_CUBE = "BetterPMMPCube";

	public static function of(SulfurCubeMob $cube) : ?Item{
		$bucket = ExtraVanillaItems::get("minecraft:sulfur_cube_bucket");
		if($bucket === null){
			return null;
		}
		$data = CompoundTag::create()->setFloat("Health", $cube->getHealth());
		if(!$cube->getAbsorbed()->isNull()){
			$data->setTag("Absorbed", $cube->getAbsorbed()->nbtSerialize());
		}
		$bucket->setNamedTag($bucket->getNamedTag()->setTag(self::TAG_CUBE, $data));
		if($cube->getNameTag() !== ""){
			$bucket->setCustomName($cube->getNameTag());
		}
		return $bucket;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		if(!$blockReplace->canBeReplaced()){
			return ItemUseResult::NONE;
		}
		$world = $player->getWorld();
		$pos = $blockReplace->getPosition();
		$cube = new SulfurCubeMob(Location::fromObject($pos->add(0.5, 0.05, 0.5), $world, mt_rand(0, 359), 0));
		$cube->setCubeSize(2);
		$cube->setPersistent();
		$data = $this->getNamedTag()->getCompoundTag(self::TAG_CUBE);
		if($data !== null){
			$absorbed = $data->getCompoundTag("Absorbed");
			if($absorbed !== null){
				$cube->absorb(Item::safeNbtDeserialize($absorbed, "bucket of " . $player->getName()));
			}
			$cube->setHealth($data->getFloat("Health", 8.0));
		}
		if($this->hasCustomName()){
			$cube->setNameTag($this->getCustomName());
		}
		$cube->spawnToAll();
		$world->addSound($pos->add(0.5, 0.5, 0.5), new VanillaSound(LevelSoundEvent::BUCKET_EMPTY_FISH));
		if($player->hasFiniteResources()){
			$this->pop();
			$returnedItems[] = VanillaItems::BUCKET();
		}
		return ItemUseResult::SUCCESS;
	}
}
