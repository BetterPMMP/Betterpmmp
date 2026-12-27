<?php

/*
 * BetterPMMP - vanilla ender dragon fight.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world;

use pocketmine\block\BlockTypeIds;
use pocketmine\block\ExtraVanillaBlocks;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\BossBarTracker;
use pocketmine\entity\EnderDragonMob;
use pocketmine\entity\Location;
use pocketmine\entity\object\EndCrystal;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\network\mcpe\protocol\types\BossBarColor;
use pocketmine\network\mcpe\protocol\types\BossBarOverlay;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\generator\the_end\TheEnd;
use pocketmine\world\generator\vanilla\VanillaEnd;
use pocketmine\world\particle\HugeExplodeSeedParticle;
use function abs;
use function array_map;
use function array_values;
use function count;
use function cos;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function floor;
use function in_array;
use function intdiv;
use function is_array;
use function json_decode;
use function json_encode;

use function mt_rand;
use function sin;
use function usort;
use function strtolower;

/**
 * Runs the dragon fight of an End world like vanilla's EndDragonFight:
 *
 * - When a player is in the End and the dragon was never killed, the centre
 *   of the island is kept loaded, the ten end crystals are placed once on the
 *   obsidian pillars and exactly one dragon is kept alive.
 * - The boss bar is shown to every player near the island.
 * - When the dragon dies, the exit portal opens, the first kill leaves the
 *   dragon egg on top of the portal pillar, and an end gateway appears.
 * - Four end crystals on the open portal bring the dragon back: the pillars
 *   are rebuilt one after the other and the fight starts again.
 *
 * The state is stored in the world folder, so a slain dragon stays slain.
 */
final class EndDragonFight implements ChunkLoader{

	private const STATE_FILE = "betterpmmp_dragon_fight.json";
	private const KEEP_LOADED_RADIUS = 5;
	private const ARENA_RADIUS = 192;

	/** @var self[] world id => fight */
	private static array $fights = [];

	private bool $killed = false;
	private bool $previouslyKilled = false;
	private bool $crystalsPlaced = false;
	/** @var int[] indexes of gateways already created */
	private array $gateways = [];
	private bool $loadersRegistered = false;
	private ?BossBarTracker $bossBar = null;
	private ?EnderDragonMob $bossBarDragon = null;
	private bool $populationRequested = false;
	/** dragon respawn ritual: null when none is running, otherwise its age in steps of 10 ticks */
	private ?int $ritual = null;
	/** the ritual was cut off by a restart: the portal has to be opened again */
	private bool $ritualInterrupted = false;
	/** @var EndCrystal[] the four crystals on the exit portal */
	private array $ritualCrystals = [];

	private function __construct(private World $world){
		$this->load();
	}

	public static function isEndWorld(World $world) : bool{
		return $world->getDimensionId() === DimensionIds::THE_END;
	}

	public static function get(World $world) : self{
		return self::$fights[$world->getId()] ??= new self($world);
	}

	public static function forget(World $world) : void{
		unset(self::$fights[$world->getId()]);
	}

	public function isDragonKilled() : bool{
		return $this->killed;
	}

	public function wasPreviouslyKilled() : bool{
		return $this->previouslyKilled;
	}

	private function stateFile() : string{
		return $this->world->getProvider()->getPath() . "/" . self::STATE_FILE;
	}

	private function load() : void{
		$file = $this->stateFile();
		if(!file_exists($file)){
			return;
		}
		$data = json_decode((string) file_get_contents($file), true);
		if(!is_array($data)){
			return;
		}
		$this->killed = (bool) ($data["killed"] ?? false);
		$this->previouslyKilled = (bool) ($data["previouslyKilled"] ?? false);
		$this->crystalsPlaced = (bool) ($data["crystalsPlaced"] ?? false);
		$this->ritualInterrupted = (bool) ($data["ritual"] ?? false);
		$this->gateways = array_values(array_map('intval', (array) ($data["gateways"] ?? [])));
	}

	private function save() : void{
		@file_put_contents($this->stateFile(), json_encode([
			"killed" => $this->killed,
			"previouslyKilled" => $this->previouslyKilled,
			"crystalsPlaced" => $this->crystalsPlaced,
			"gateways" => $this->gateways,
			"ritual" => $this->ritual !== null || $this->ritualInterrupted,
		]));
	}

	/**
	 * Pillars of this End: [x, z, height above 65, caged].
	 * @return list<array{int, int, int, bool}>
	 */
	public function getPillars() : array{
		$pillars = [];
		$vanilla = false;
		try{
			$vanilla = \pocketmine\world\generator\vanilla\structure\WorldStructures::generatorClass($this->world) === VanillaEnd::class;
		}catch(\Throwable){
		}
		foreach($vanilla ? VanillaEnd::getPillars() : TheEnd::getPillars() as $pillar){
			$pillars[] = [$pillar[0], $pillar[1], $pillar[2], (bool) $pillar[3]];
		}
		return $pillars;
	}

	/** @return EnderDragonMob[] */
	private function dragons() : array{
		$dragons = [];
		foreach($this->world->getEntities() as $entity){
			if($entity instanceof EnderDragonMob && !$entity->isClosed() && $entity->isAlive()){
				$dragons[] = $entity;
			}
		}
		return $dragons;
	}

	/** The last dragon is still playing its ten seconds of death; it must not be replaced meanwhile. */
	private function isDragonDying() : bool{
		foreach($this->world->getEntities() as $entity){
			if($entity instanceof EnderDragonMob && !$entity->isClosed() && !$entity->isFlaggedForDespawn() && !$entity->isAlive()){
				return true;
			}
		}
		return false;
	}

	/** @return EndCrystal[] */
	public function getPillarCrystals() : array{
		$crystals = [];
		foreach($this->world->getEntities() as $entity){
			if($entity instanceof EndCrystal && !$entity->isClosed() && $entity->isAlive()){
				$pos = $entity->getPosition();
				if($pos->x * $pos->x + $pos->z * $pos->z < 70 * 70){
					$crystals[] = $entity;
				}
			}
		}
		return $crystals;
	}

	private function playersInArena() : int{
		$count = 0;
		foreach($this->world->getPlayers() as $player){
			$pos = $player->getPosition();
			if($player->isConnected() && $pos->x * $pos->x + $pos->z * $pos->z <= self::ARENA_RADIUS * self::ARENA_RADIUS){
				++$count;
			}
		}
		return $count;
	}

	private function registerLoaders() : void{
		if($this->loadersRegistered){
			return;
		}
		$this->loadersRegistered = true;
		for($x = -self::KEEP_LOADED_RADIUS; $x <= self::KEEP_LOADED_RADIUS; ++$x){
			for($z = -self::KEEP_LOADED_RADIUS; $z <= self::KEEP_LOADED_RADIUS; ++$z){
				$this->world->registerChunkLoader($this, $x, $z, true);
			}
		}
	}

	private function unregisterLoaders() : void{
		if(!$this->loadersRegistered){
			return;
		}
		$this->loadersRegistered = false;
		for($x = -self::KEEP_LOADED_RADIUS; $x <= self::KEEP_LOADED_RADIUS; ++$x){
			for($z = -self::KEEP_LOADED_RADIUS; $z <= self::KEEP_LOADED_RADIUS; ++$z){
				$this->world->unregisterChunkLoader($this, $x, $z);
			}
		}
	}

	/** Called about twice a second by the world manager. */
	public function tick() : void{
		if(!$this->world->isLoaded()){
			return;
		}
		if($this->playersInArena() === 0){
			$this->unregisterLoaders();
			$this->bossBar?->hideAll();
			return;
		}
		if($this->ritualInterrupted && $this->world->isChunkPopulated(0, 0)){
			$this->ritualInterrupted = false;
			if($this->killed){
				$this->placePodium(true);
			}
			$this->save();
		}
		if($this->killed && $this->ritual !== null){
			$this->registerLoaders();
			$this->tickRitual($this->ritual++);
			return;
		}
		if($this->killed){
			$this->unregisterLoaders();
			$this->bossBar?->hideAll();
			$this->bossBar = null;
			return;
		}
		$this->registerLoaders();
		if(!$this->populationRequested){
			$this->populationRequested = true;
			foreach($this->getPillars() as [$x, $z]){
				$this->world->requestChunkPopulation($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE, null);
			}
			$this->world->requestChunkPopulation(0, 0, null);
		}

		if(!$this->crystalsPlaced){
			$ready = $this->world->isChunkPopulated(0, 0);
			foreach($this->getPillars() as [$x, $z]){
				$ready = $ready && $this->world->isChunkPopulated($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
			}
			if(!$ready){
				return;
			}
			foreach($this->getPillars() as [$x, $z, $height]){
				$crystal = new EndCrystal(new Location($x + 0.5, 66 + $height, $z + 0.5, $this->world, 0.0, 0.0));
				$crystal->setShowBase(true);
				$crystal->spawnToAll();
			}
			$this->crystalsPlaced = true;
			$this->save();
		}

		// vanilla: an end crystal keeps a fire burning under itself
		foreach($this->getPillarCrystals() as $crystal){
			$at = $crystal->getPosition()->floor();
			if($this->world->isChunkLoaded($at->x >> 4, $at->z >> 4) && $this->world->getBlock($at)->getTypeId() === BlockTypeIds::AIR){
				$this->world->setBlock($at, VanillaBlocks::FIRE());
			}
		}

		$dragons = $this->dragons();
		if(count($dragons) === 0){
			if(!$this->world->isChunkLoaded(0, 0) || $this->isDragonDying() || !MobEvents::allowed($this->world->getServer(), MobEvents::DRAGON)){
				return;
			}
			$dragon = new EnderDragonMob(new Location(0.5, 128.0, 0.5, $this->world, 0.0, 0.0));
			$dragon->spawnToAll();
			$dragons = [$dragon];
		}
		// a world from an older build may contain stray dragons: keep the one closest to the centre
		if(count($dragons) > 1){
			usort($dragons, fn(EnderDragonMob $a, EnderDragonMob $b) => ($a->getPosition()->x ** 2 + $a->getPosition()->z ** 2) <=> ($b->getPosition()->x ** 2 + $b->getPosition()->z ** 2));
			for($i = 1; $i < count($dragons); ++$i){
				$dragons[$i]->flagForDespawn();
			}
		}
		$dragon = $dragons[0];
		if($this->bossBarDragon !== $dragon){
			$this->bossBar?->hideAll();
			$this->bossBar = new BossBarTracker($dragon, "Enderdrache", BossBarColor::PINK, BossBarOverlay::PROGRESS, self::ARENA_RADIUS);
			$this->bossBarDragon = $dragon;
		}
		$this->bossBar?->sync();
	}

	/** Called by the dragon when its death animation ends. */
	public function onDragonKilled(EnderDragonMob $dragon) : void{
		$this->bossBar?->hideAll();
		$this->bossBar = null;
		$this->bossBarDragon = null;
		$first = !$this->previouslyKilled;
		$this->killed = true;
		$this->previouslyKilled = true;
		$this->openExitPortal($first);
		$this->spawnGateway();
		$this->save();
	}

	/** Vanilla: the exit portal opens inside the bedrock bowl; the first kill leaves the egg. */
	private function openExitPortal(bool $placeEgg) : void{
		$this->placePodium(true);
		if($placeEgg){
			$this->world->setBlockAt(0, 69, 0, VanillaBlocks::DRAGON_EGG());
		}
	}

	/** The bedrock bowl with its pillar and torches; open means filled with the 20 portal blocks. */
	private function placePodium(bool $open) : void{
		$world = $this->world;
		$bedrock = VanillaBlocks::BEDROCK();
		$inside = $open ? VanillaBlocks::END_PORTAL() : VanillaBlocks::AIR();
		for($dx = -3; $dx <= 3; ++$dx){
			for($dz = -3; $dz <= 3; ++$dz){
				$d = $dx * $dx + $dz * $dz;
				if($d > 10 || $d === 0){
					continue;
				}
				$world->setBlockAt($dx, 64, $dz, $d > 5 ? VanillaBlocks::END_STONE() : $bedrock, false);
				$world->setBlockAt($dx, 65, $dz, $d > 5 ? $bedrock : $inside, false);
			}
		}
		for($y = 64; $y <= 68; ++$y){
			$world->setBlockAt(0, $y, 0, $bedrock, false);
		}
		foreach(Facing::HORIZONTAL as $face){
			[$ox, , $oz] = Facing::OFFSET[$face];
			$world->setBlockAt($ox, 67, $oz, VanillaBlocks::TORCH()->setFacing($face), false);
		}
	}

	/** Vanilla: four end crystals on the edges of the open exit portal bring the dragon back. */
	public function tryRespawn() : void{
		if(!$this->killed || $this->ritual !== null || count($this->dragons()) > 0){
			return;
		}
		$found = [];
		foreach($this->getPillarCrystals() as $crystal){
			$pos = $crystal->getPosition()->floor();
			if($pos->y === 66 && (($pos->x === 0 && abs($pos->z) === 3) || ($pos->z === 0 && abs($pos->x) === 3))){
				$found[$pos->x . ":" . $pos->z] = $crystal;
			}
		}
		if(count($found) < 4){
			return;
		}
		$this->ritualCrystals = array_values($found);
		$this->ritual = 0;
		$this->placePodium(false);
		$this->registerLoaders();
		foreach($this->getPillars() as [$x, $z]){
			$this->world->requestChunkPopulation($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE, null);
		}
		$this->save();
	}

	private function beams(?Vector3 $target) : void{
		foreach($this->ritualCrystals as $crystal){
			$crystal->setBeamTarget($target);
		}
	}

	private function growl() : void{
		NetworkBroadcastUtils::broadcastPackets($this->world->getPlayers(), [PlaySoundPacket::create("mob.enderdragon.growl", 0.5, 100.0, 0.5, 20.0, 0.9, 0, false, null, null)]);
	}

	/**
	 * Ten steps of beams into the sky, then every two seconds one pillar blows up and
	 * stands there again with a new crystal, then the dragon arrives.
	 */
	private function tickRitual(int $step) : void{
		foreach($this->ritualCrystals as $crystal){
			if($crystal->isClosed() || !$crystal->isAlive()){
				$this->endRitual(false);
				return;
			}
		}
		$sky = new Vector3(0, 128, 0);
		$pillars = $this->getPillars();
		if($step < 10){
			if($step === 0){ $this->beams($sky); }
			if($step === 0 || $step === 5 || $step === 9){ $this->growl(); }
			return;
		}
		$index = intdiv($step - 10, 4);
		if($index < count($pillars)){
			[$x, $z, $height] = $pillars[$index];
			$top = 65 + $height;
			$phase = ($step - 10) % 4;
			if($phase === 0){
				$this->beams(new Vector3($x, $top + 1, $z));
			}elseif($phase === 3){
				if(!$this->areaLoaded($x, $z)){
					--$this->ritual; // wait until the pillar's chunks are there
					return;
				}
				$this->rebuildPillar($pillars[$index]);
			}
			return;
		}
		$rest = $step - 10 - count($pillars) * 4;
		if($rest === 0){ $this->beams($sky); }
		if($rest === 0 || $rest >= 8){ $this->growl(); }
		if($rest >= 10){
			$this->endRitual(true);
		}
	}

	private function areaLoaded(int $x, int $z) : bool{
		foreach([[-10, -10], [10, -10], [-10, 10], [10, 10]] as [$ox, $oz]){
			if(!$this->world->isChunkLoaded(($x + $ox) >> 4, ($z + $oz) >> 4)){
				return false;
			}
		}
		return true;
	}

	/** @param array{int, int, int, bool} $pillar */
	private function rebuildPillar(array $pillar) : void{
		[$x, $z, $height, $caged] = $pillar;
		$world = $this->world;
		$top = 65 + $height;
		foreach($this->getPillarCrystals() as $crystal){
			$pos = $crystal->getPosition();
			if(abs($pos->x - $x) < 5 && abs($pos->z - $z) < 5){
				$crystal->flagForDespawn();
			}
		}
		$air = VanillaBlocks::AIR();
		for($bx = $x - 10; $bx <= $x + 10; ++$bx){
			for($bz = $z - 10; $bz <= $z + 10; ++$bz){
				for($y = $top - 10; $y <= $top + 10; ++$y){
					if($world->getBlockAt($bx, $y, $bz, false, false)->getTypeId() !== BlockTypeIds::AIR){
						$world->setBlockAt($bx, $y, $bz, $air, false);
					}
				}
			}
		}
		(new Explosion(new Position($x + 0.5, $top, $z + 0.5, $world), 5))->explodeB();
		$radius = 2 + intdiv(intdiv($top - 76, 3), 3);
		$obsidian = VanillaBlocks::OBSIDIAN();
		$bars = VanillaBlocks::IRON_BARS();
		for($dx = -$radius; $dx <= $radius; ++$dx){
			for($dz = -$radius; $dz <= $radius; ++$dz){
				if($dx * $dx + $dz * $dz <= $radius * $radius + 1){
					for($y = 0; $y < $top; ++$y){
						if($world->getBlockAt($x + $dx, $y, $z + $dz, false, false)->getTypeId() !== BlockTypeIds::OBSIDIAN){
							$world->setBlockAt($x + $dx, $y, $z + $dz, $obsidian, false);
						}
					}
				}
			}
		}
		if($caged){
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					for($y = 0; $y <= 3; ++$y){
						if(abs($dx) === 2 || abs($dz) === 2 || $y === 3){
							$world->setBlockAt($x + $dx, $top + $y, $z + $dz, $bars, false);
						}
					}
				}
			}
		}
		$world->setBlockAt($x, $top, $z, VanillaBlocks::BEDROCK(), false);
		$world->setBlockAt($x, $top + 1, $z, VanillaBlocks::FIRE());
		$crystal = new EndCrystal(new Location($x + 0.5, $top + 1, $z + 0.5, $world, 0.0, 0.0));
		$crystal->setShowBase(true);
		$crystal->setInvulnerable(true);
		$crystal->setBeamTarget(new Vector3(0, 128, 0));
		$crystal->spawnToAll();
	}

	private function endRitual(bool $success) : void{
		$this->ritual = null;
		$portalCrystals = $this->ritualCrystals;
		$this->ritualCrystals = [];
		foreach($this->getPillarCrystals() as $crystal){
			$crystal->setInvulnerable(false);
			$crystal->setBeamTarget(null);
		}
		if($success){
			$this->killed = false; // the next tick lets the dragon in
			$this->crystalsPlaced = true;
			foreach($portalCrystals as $crystal){
				(new Explosion($crystal->getPosition(), 6, $crystal))->explodeB();
				$crystal->flagForDespawn();
			}
		}else{
			$this->placePodium(true);
		}
		$this->save();
	}

	/**
	 * Bedrock around an end gateway: a plus above and below it and a tip at each end.
	 * @return list<array{int, int, int}>
	 */
	public static function gatewayShape() : array{
		$shape = [[0, -2, 0], [0, 2, 0]];
		foreach([-1, 1] as $dy){
			foreach([[0, 0], [1, 0], [-1, 0], [0, 1], [0, -1]] as [$ox, $oz]){
				$shape[] = [$ox, $dy, $oz];
			}
		}
		return $shape;
	}

	/** One of the 20 end gateways in a ring at radius 96, y 75, like vanilla. */
	private function spawnGateway() : void{
		$free = [];
		for($i = 0; $i < 20; ++$i){
			if(!in_array($i, $this->gateways, true)){
				$free[] = $i;
			}
		}
		if(count($free) === 0){
			return;
		}
		$index = $free[mt_rand(0, count($free) - 1)];
		$this->gateways[] = $index;
		[$x, $z] = self::gatewayPosition($index);
		$y = 75;
		$world = $this->world;
		$world->requestChunkPopulation($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE, null)->onCompletion(
			static function() use ($world, $x, $y, $z) : void{
				if(!$world->isLoaded()){
					return;
				}
				$gateway = ExtraVanillaBlocks::get("minecraft:end_gateway");
				$bedrock = VanillaBlocks::BEDROCK();
				foreach(self::gatewayShape() as [$ox, $oy, $oz]){
					$world->setBlockAt($x + $ox, $y + $oy, $z + $oz, $bedrock);
				}
				$world->addParticle(new Vector3($x + 0.5, $y + 0.5, $z + 0.5), new HugeExplodeSeedParticle());
				$world->setBlockAt($x, $y, $z, $gateway ?? VanillaBlocks::END_PORTAL());
			},
			static function() : void{}
		);
	}

	/** @return array{int, int} */
	public static function gatewayPosition(int $index) : array{
		$angle = 2.0 * (-M_PI + 0.15707963267948966 * $index);
		return [(int) floor(96.0 * cos($angle)), (int) floor(96.0 * sin($angle))];
	}

	/** Whether (x, z) is the position of one of the main-island gateways. */
	public static function isGatewayColumn(int $x, int $z) : bool{
		for($i = 0; $i < 20; ++$i){
			[$gx, $gz] = self::gatewayPosition($i);
			if($gx === $x && $gz === $z){
				return true;
			}
		}
		return false;
	}
}
