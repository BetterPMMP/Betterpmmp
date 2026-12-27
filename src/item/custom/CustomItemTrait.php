<?php

/*
 * BetterPMMP - settings every kind of custom item can have.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\item\custom;

use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;

trait CustomItemTrait{
	private int $fuelTicks = 0;
	private int $cooldownTicks = 0;
	private ?string $cooldownTag = null;
	private bool $fireProof = false;
	private ?string $repairMaterial = null;

	/** @return $this */
	public function applySettings(CustomItemSettings $settings) : self{
		$this->fuelTicks = $settings->fuelTicks;
		$this->cooldownTicks = $settings->cooldownTicks;
		$this->cooldownTag = $settings->cooldownTicks > 0 ? $settings->cooldownCategory : null;
		$this->fireProof = $settings->fireProof;
		$this->repairMaterial = $settings->repairMaterial;
		if($settings->lore !== []){
			$this->setLore($settings->lore);
		}
		return $this;
	}

	public function getFuelTime() : int{
		return $this->fuelTicks > 0 ? $this->fuelTicks : parent::getFuelTime();
	}

	public function getCooldownTicks() : int{
		return $this->cooldownTicks;
	}

	public function getCooldownTag() : ?string{
		return $this->cooldownTag;
	}

	public function isFireProof() : bool{
		return $this->fireProof || parent::isFireProof();
	}

	/** Whether the anvil repairs this item with the given one; null = the usual rules of its tier. */
	public function isRepairedWith(Item $material) : ?bool{
		if($this->repairMaterial === null){
			return null;
		}
		return StringToItemParser::getInstance()->parse($this->repairMaterial)?->getTypeId() === $material->getTypeId();
	}
}
