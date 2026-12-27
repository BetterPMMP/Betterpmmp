<?php

/*
 * BetterPMMP - minecart with command block
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\object;

use pocketmine\block\ActivatorRail;
use pocketmine\block\VanillaCommandBlock;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;
use pocketmine\world\GameRules;
use function mb_strcut;

/** Runs its command every 4 ticks while it is on a powered activator rail; breaking it leaves an empty minecart. */
class CommandBlockMinecartEntity extends MinecartEntity{
	private const INTERVAL = 4;
	private const MAX_LENGTH = 32000;

	private string $command = "";
	private string $lastOutput = "";
	private bool $trackOutput = true;
	private int $successCount = 0;
	private int $wait = 0;

	public static function getNetworkTypeId() : string{ return EntityIds::COMMAND_BLOCK_MINECART; }

	public function getMaxRiders() : int{ return 0; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->command = $nbt->getString("Command", "");
		$this->lastOutput = $nbt->getString("LastOutput", "");
		$this->trackOutput = $nbt->getByte("TrackOutput", 1) === 1;
		$this->successCount = $nbt->getInt("SuccessCount", 0);
	}

	public function saveNBT() : CompoundTag{
		return parent::saveNBT()
			->setString("Command", $this->command)
			->setString("LastOutput", $this->lastOutput)
			->setByte("TrackOutput", $this->trackOutput ? 1 : 0)
			->setInt("SuccessCount", $this->successCount);
	}

	public function getCommand() : string{ return $this->command; }

	public function getSuccessCount() : int{ return $this->successCount; }

	public function setCommand(string $command, bool $trackOutput = true) : void{
		$this->command = mb_strcut($command, 0, self::MAX_LENGTH);
		$this->trackOutput = $trackOutput;
		$this->networkPropertiesDirty = true;
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if(!VanillaCommandBlock::canEdit($player)){
			return false;
		}
		$player->getNetworkSession()->sendDataPacket(ContainerOpenPacket::entityInv(0x7f, WindowTypes::COMMAND_BLOCK, $this->getId()));
		return true;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$update = parent::entityBaseTick($tickDiff);
		$this->wait -= $tickDiff;
		$rail = $this->getWorld()->getBlock($this->location);
		if($this->wait <= 0 && $this->command !== "" && $rail instanceof ActivatorRail && $rail->isPowered() && GameRules::bool($this->getWorld(), "commandblocksenabled")){
			$this->wait = self::INTERVAL;
			[$ok, $this->lastOutput] = VanillaCommandBlock::run($this->getPosition(), $this->command, $this->trackOutput, $this);
			$this->successCount = $ok ? 1 : 0;
			$this->networkPropertiesDirty = true;
		}
		return $update;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setByte(EntityMetadataProperties::HAS_COMMAND_BLOCK, 1);
		$properties->setString(EntityMetadataProperties::COMMAND_BLOCK_COMMAND, $this->command);
		$properties->setString(EntityMetadataProperties::COMMAND_BLOCK_LAST_OUTPUT, $this->trackOutput ? $this->lastOutput : "");
		$properties->setByte(EntityMetadataProperties::COMMAND_BLOCK_TRACK_OUTPUT, $this->trackOutput ? 1 : 0);
	}
}
