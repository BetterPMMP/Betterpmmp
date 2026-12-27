<?php

/*
 * BetterPMMP - the NPC of the game
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\entity\npc;

use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_substr;
use function strtolower;

/**
 * An NPC has a scene of its own (what operators type into it in creative mode) and can be told to show a scene of the
 * dialogue files instead, to everybody or to single players (/dialogue change).
 */
trait NpcTrait{
	private NpcScene $ownScene;
	private string $sceneTag = "";
	/** @var array<string, string> lowercase player name => scene tag */
	private array $playerScenes = [];
	private int $npcSkin = 0;

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->ownScene = NpcScene::load($nbt->getString("BetterPMMPNpcScene", "{}"));
		$this->sceneTag = $nbt->getString("BetterPMMPNpcSceneTag", "");
		$this->npcSkin = $nbt->getInt("BetterPMMPNpcSkin", 0);
		$scenes = json_decode($nbt->getString("BetterPMMPNpcPlayerScenes", "[]"), true);
		foreach(is_array($scenes) ? $scenes : [] as $player => $tag){
			if(is_string($tag)){
				$this->playerScenes[(string) $player] = $tag;
			}
		}
		if($this->getNameTag() === ""){
			$this->setNameTag("NPC");
		}
		$this->setNameTagAlwaysVisible();
		$this->setPersistent();
	}

	public function saveNBT() : CompoundTag{
		return parent::saveNBT()
			->setString("BetterPMMPNpcScene", $this->ownScene->save())
			->setString("BetterPMMPNpcSceneTag", $this->sceneTag)
			->setString("BetterPMMPNpcPlayerScenes", json_encode($this->playerScenes, \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT))
			->setInt("BetterPMMPNpcSkin", $this->npcSkin);
	}

	public function getOwnScene() : NpcScene{ return $this->ownScene; }

	public function setOwnScene(NpcScene $scene) : void{ $this->ownScene = $scene; }

	/** Tag of the scene a player gets to see; "" = the NPC's own. */
	public function getSceneTag(Player $player) : string{
		return $this->playerScenes[strtolower($player->getName())] ?? $this->sceneTag;
	}

	/** @param Player|null $player null = for everybody */
	public function setSceneTag(string $tag, ?Player $player = null) : void{
		if($player === null){
			$this->sceneTag = $tag;
			$this->playerScenes = [];
		}else{
			$this->playerScenes[strtolower($player->getName())] = $tag;
		}
	}

	/** Look of the NPC, a number of the list in its editor. */
	public function setNpcSkin(int $skin) : void{
		$this->npcSkin = $skin;
		$this->networkPropertiesDirty = true;
	}

	public function rename(string $name) : void{
		$this->setNameTag(mb_substr($name, 0, 128));
	}

	protected function tickWandering(int $tickDiff) : void{
		$player = \pocketmine\entity\ai\MobBehaviours::nearestPlayer($this, 8.0);
		if($player !== null){
			$this->lookAt($player->getEyePos());
		}
	}

	/** Only creative players, /kill and the void get rid of an NPC. */
	public function attack(EntityDamageEvent $source) : void{
		$byCreative = $source instanceof EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Player && $damager->isCreative();
		if(!$byCreative && $source->getCause() !== EntityDamageEvent::CAUSE_VOID && $source->getCause() !== EntityDamageEvent::CAUSE_SUICIDE){
			$source->cancel();
		}
		parent::attack($source);
	}

	public function knockBack(float $x, float $z, float $force = self::DEFAULT_KNOCKBACK_FORCE, ?float $verticalLimit = self::DEFAULT_KNOCKBACK_VERTICAL_LIMIT) : void{}

	public function canBreathe() : bool{ return true; }

	public function canCollideWith(Entity $entity) : bool{ return false; }

	/** @return \pocketmine\item\Item[] */
	public function getDrops() : array{ return []; }

	public function getXpDropAmount() : int{ return 0; }

	public function getInteractButtonText(Player $player) : string{ return "action.interact.talk"; }

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		return $this->isAlive() && NpcDialogues::open($this, $player);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setByte(EntityMetadataProperties::HAS_NPC_COMPONENT, 1);
		$properties->setInt(EntityMetadataProperties::VARIANT, $this->npcSkin);
	}
}
