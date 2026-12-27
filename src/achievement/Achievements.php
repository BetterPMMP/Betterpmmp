<?php

/*
 * BetterPMMP - the achievements and what earns them.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\achievement;

use pocketmine\BetterPMMPConfig;
use pocketmine\block\Wool;
use pocketmine\crafting\RecipeUnlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Living;
use pocketmine\entity\object\MinecartEntity;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\riding\RidingManager;
use pocketmine\entity\trade\TradeOffer;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\player\PlayerAchievementAwardedEvent;
use pocketmine\item\Armor;
use pocketmine\item\Item;
use pocketmine\item\VanillaArmorMaterials;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\JavaBridge;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat;
use pocketmine\world\sound\XpLevelUpSound;
use pocketmine\world\World;
use function count;
use function preg_match;
use function sqrt;
use function str_ends_with;
use function strtolower;
use function substr;

/**
 * BetterPMMP's own achievements, close to the ones of the game. They are kept on the server: the game does not
 * let a server give Xbox achievements. Plugins add theirs with register() and give them with
 * $player->getAchievements()->award(), add() or addUnique().
 */
final class Achievements{

	/** id => [title, description, German title, German description, goal] */
	private const VANILLA = [
		"taking_inventory" => ["Taking Inventory", "Open your inventory.", "Erst mal sortieren", "Öffne dein Inventar."],
		"getting_wood" => ["Getting Wood", "Collect a log.", "Holz holen", "Sammle einen Baumstamm."],
		"benchmaking" => ["Benchmaking", "Craft a crafting table.", "An die Werkbank", "Baue eine Werkbank."],
		"time_to_mine" => ["Time to Mine!", "Craft a pickaxe.", "Ab in die Mine!", "Baue eine Spitzhacke."],
		"time_to_farm" => ["Time to Farm!", "Craft a hoe.", "Ab aufs Feld!", "Baue eine Hacke."],
		"time_to_strike" => ["Time to Strike!", "Craft a sword.", "Zeit zum Zuschlagen!", "Baue ein Schwert."],
		"getting_an_upgrade" => ["Getting an Upgrade", "Craft a stone pickaxe.", "Schon besser", "Baue eine Steinspitzhacke."],
		"moar_tools" => ["MOAR Tools", "Craft a pickaxe, an axe, a shovel and a hoe.", "Mehr Werkzeug", "Baue Spitzhacke, Axt, Schaufel und Hacke.", 4],
		"hot_topic" => ["Hot Topic", "Craft a furnace.", "Heißes Thema", "Baue einen Ofen."],
		"acquire_hardware" => ["Acquire Hardware", "Get an iron ingot.", "Eisenhart", "Hol dir einen Eisenbarren."],
		"bake_bread" => ["Bake Bread", "Craft bread.", "Frisch gebacken", "Backe ein Brot."],
		"the_lie" => ["The Lie", "Craft a cake.", "Die Lüge", "Backe einen Kuchen."],
		"delicious_fish" => ["Delicious Fish", "Get a cooked fish.", "Lecker Fisch", "Hol dir einen gebratenen Fisch."],
		"pork_chop" => ["Pork Chop", "Eat a cooked porkchop.", "Schnitzelzeit", "Iss ein gebratenes Schweinefleisch."],
		"iron_belly" => ["Iron Belly", "Eat rotten flesh while you are starving.", "Eisenmagen", "Iss verrottetes Fleisch, wenn du am Verhungern bist."],
		"overpowered" => ["Overpowered", "Eat an enchanted golden apple.", "Übermächtig", "Iss einen verzauberten goldenen Apfel."],
		"cow_tipper" => ["Cow Tipper", "Collect leather.", "Alles Leder", "Sammle Leder."],
		"diamonds" => ["DIAMONDS!", "Get a diamond.", "DIAMANTEN!", "Hol dir einen Diamanten."],
		"diamonds_to_you" => ["Diamonds to you!", "Craft a piece of diamond armor.", "In Diamant gekleidet", "Baue ein Rüstungsteil aus Diamant."],
		"dispense_with_this" => ["Dispense With This", "Craft a dispenser.", "Bitte bedienen", "Baue einen Werfer."],
		"librarian" => ["Librarian", "Craft a bookshelf.", "Bücherwurm", "Baue ein Bücherregal."],
		"enchanter" => ["Enchanter", "Craft an enchanting table.", "Zauberlehrling", "Baue einen Zaubertisch."],
		"enchanted" => ["A Touch of Magic", "Enchant an item at an enchanting table.", "Ein Hauch Magie", "Verzaubere etwas am Zaubertisch."],
		"rainbow_collection" => ["Rainbow Collection", "Collect wool in all 16 colors.", "Regenbogen", "Sammle Wolle in allen 16 Farben.", 16],
		"shearful_day" => ["Have a Shearful Day", "Shear a sheep.", "Frisch geschoren", "Schere ein Schaf."],
		"repopulation" => ["Repopulation", "Breed two animals.", "Nachwuchs", "Züchte zwei Tiere."],
		"best_friends" => ["Best Friends", "Tame an animal.", "Beste Freunde", "Zähme ein Tier."],
		"leader_of_the_pack" => ["Leader of the Pack", "Tame five wolves.", "Rudelführer", "Zähme fünf Wölfe.", 5],
		"saddle_up" => ["Saddle Up", "Tame a horse.", "Im Sattel", "Zähme ein Pferd."],
		"monster_hunter" => ["Monster Hunter", "Kill a monster.", "Monsterjäger", "Besiege ein Monster."],
		"archer" => ["Archer", "Kill a creeper with an arrow.", "Bogenschütze", "Besiege einen Creeper mit einem Pfeil."],
		"sniper_duel" => ["Sniper Duel", "Kill a skeleton with an arrow from 50 blocks away.", "Scharfschütze", "Besiege ein Skelett mit einem Pfeil aus 50 Blöcken."],
		"overkill" => ["Overkill", "Deal nine hearts of damage with one hit.", "Volltreffer", "Mach neun Herzen Schaden mit einem Schlag."],
		"cheating_death" => ["Cheating Death", "Let a totem of undying save you.", "Dem Tod entkommen", "Lass dich von einem Totem der Unsterblichkeit retten."],
		"sweet_dreams" => ["Sweet Dreams", "Lie down in a bed.", "Süße Träume", "Leg dich in ein Bett."],
		"passing_the_time" => ["Passing the Time", "Play for 100 Minecraft days.", "Wie die Zeit vergeht", "Spiele 100 Minecraft-Tage lang.", 120000],
		"adventuring_time" => ["Adventuring Time", "Visit 17 biomes.", "Abenteuerzeit", "Besuche 17 Biome.", 17],
		"on_a_rail" => ["On a Rail", "Travel 500 blocks by minecart.", "Auf Schienen", "Fahre 500 Blöcke mit einer Lore."],
		"haggler" => ["The Haggler", "Get or spend 30 emeralds by trading.", "Feilscher", "Verdiene oder bezahle 30 Smaragde beim Handeln.", 30],
		"star_trader" => ["Star Trader", "Trade with a villager at the top of the world.", "Sternenhändler", "Handle mit einem Dorfbewohner ganz oben in der Welt."],
		"zombie_doctor" => ["Zombie Doctor", "Cure a zombie villager.", "Zombiedoktor", "Heile einen Zombiedorfbewohner."],
		"hero_of_the_village" => ["Hero of the Village", "Defend a village against a raid.", "Held des Dorfes", "Verteidige ein Dorf gegen einen Überfall."],
		"wax_on_wax_off" => ["Wax On, Wax Off", "Wax a copper block and scrape the wax off again.", "Auftragen, abkratzen", "Wachse einen Kupferblock und kratze das Wachs wieder ab.", 2],
		"into_the_nether" => ["Into the Nether", "Enter the Nether.", "Ab in den Nether", "Betritt den Nether."],
		"into_fire" => ["Into Fire", "Get a blaze rod.", "Ins Feuer", "Hol dir eine Lohenrute."],
		"return_to_sender" => ["Return to Sender", "Kill a ghast with its own fireball.", "Zurück an den Absender", "Besiege einen Ghast mit seiner eigenen Feuerkugel."],
		"stayin_frosty" => ["Stayin' Frosty", "Swim in lava with fire resistance.", "Ganz cool bleiben", "Schwimme mit Feuerschutz in Lava."],
		"hidden_in_the_depths" => ["Hidden in the Depths", "Get ancient debris.", "Verborgen in der Tiefe", "Hol dir antiken Schrott."],
		"cover_me_in_debris" => ["Cover Me in Debris", "Wear a full set of netherite armor.", "Ganz in Netherit", "Trage eine komplette Netheritrüstung."],
		"the_beginning" => ["The Beginning?", "Kill the Wither.", "Der Anfang?", "Besiege den Wither."],
		"the_end_door" => ["The End?", "Enter the End.", "Das Ende?", "Betritt das Ende."],
		"the_end" => ["The End", "Kill the ender dragon.", "Das Ende", "Besiege den Enderdrachen."],
		"next_generation" => ["The Next Generation", "Get the dragon egg.", "Die nächste Generation", "Hol dir das Drachenei."],
		"you_need_a_mint" => ["You Need a Mint", "Collect dragon's breath.", "Du brauchst ein Bonbon", "Sammle Drachenatem."],
		"skys_the_limit" => ["Sky's the Limit", "Find elytra.", "Grenzenlos", "Finde Elytren."],
	];

	/** item name => achievement for getting it */
	private const ITEMS = [
		"iron_ingot" => "acquire_hardware",
		"diamond" => "diamonds",
		"leather" => "cow_tipper",
		"blaze_rod" => "into_fire",
		"cooked_cod" => "delicious_fish",
		"cooked_salmon" => "delicious_fish",
		"ancient_debris" => "hidden_in_the_depths",
		"dragon_egg" => "next_generation",
		"dragon_breath" => "you_need_a_mint",
		"elytra" => "skys_the_limit",
	];

	/** item name => achievement for crafting it */
	private const CRAFTED = [
		"crafting_table" => "benchmaking",
		"stone_pickaxe" => "getting_an_upgrade",
		"furnace" => "hot_topic",
		"bread" => "bake_bread",
		"cake" => "the_lie",
		"dispenser" => "dispense_with_this",
		"bookshelf" => "librarian",
		"enchanting_table" => "enchanter",
		"diamond_helmet" => "diamonds_to_you",
		"diamond_chestplate" => "diamonds_to_you",
		"diamond_leggings" => "diamonds_to_you",
		"diamond_boots" => "diamonds_to_you",
	];

	/** @var array<string, Achievement>|null */
	private static ?array $all = null;
	private static bool $enabled = true;
	/** @phpstan-var \WeakMap<Player, Vector3>|null where the current minecart ride began */
	private static ?\WeakMap $rides = null;

	private function __construct(){}

	/** @return array<string, Achievement> */
	public static function getAll() : array{
		if(self::$all === null){
			self::$all = [];
			self::$enabled = BetterPMMPConfig::flag("achievements", "enabled", true);
			if(self::$enabled && BetterPMMPConfig::flag("achievements", "vanilla", true)){
				foreach(self::VANILLA as $id => $row){
					self::$all[$id] = new Achievement($id, $row[0], $row[1], $row[4] ?? 1, $row[2], $row[3]);
				}
			}
		}
		return self::$all;
	}

	public static function get(string $id) : ?Achievement{ return self::getAll()[$id] ?? null; }

	/** Adds an achievement of a plugin. */
	public static function register(Achievement $achievement) : void{
		$all = self::getAll();
		if(isset($all[$achievement->id])){
			throw new \InvalidArgumentException("There already is an achievement called " . $achievement->id);
		}
		$all[$achievement->id] = $achievement;
		self::$all = $all;
	}

	/** @internal asks the plugins and tells the players; false = a plugin cancelled it */
	public static function announce(Player $player, Achievement $achievement) : bool{
		if(!self::$enabled){
			return false;
		}
		$ev = new PlayerAchievementAwardedEvent($player, $achievement, BetterPMMPConfig::flag("achievements", "broadcast", true));
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$locale = $player->getLocale();
		$title = $achievement->getTitle($locale);
		if(!JavaBridge::isJavaPlayer($player)){
			$player->sendToastNotification(TextFormat::YELLOW . (Achievement::isGerman($locale) ? "Erfolg erzielt!" : "Achievement get!"), $title);
		}
		$player->getWorld()->addSound($player->getPosition(), new XpLevelUpSound(5), [$player]);
		foreach($ev->isBroadcast() ? $player->getServer()->getOnlinePlayers() : [$player] as $viewer){
			$locale = $viewer->getLocale();
			$name = TextFormat::GREEN . "[" . $achievement->getTitle($locale) . "]" . TextFormat::RESET;
			$viewer->sendMessage(Achievement::isGerman($locale) ?
				$player->getDisplayName() . TextFormat::RESET . " hat den Erfolg " . $name . " erzielt" :
				$player->getDisplayName() . TextFormat::RESET . " has earned the achievement " . $name);
		}
		return true;
	}

	/** Creative players and spectators earn nothing by playing. */
	private static function counts(Player $player) : bool{
		return $player->hasFiniteResources() && count(self::getAll()) > 0;
	}

	private static function shortName(Item $item) : string{
		$name = RecipeUnlocks::itemName($item) ?? "";
		return substr($name, 0, 10) === "minecraft:" ? substr($name, 10) : "";
	}

	/** Gives an achievement for something the player did. */
	public static function earn(Player $player, string $id) : void{
		if(self::counts($player)){
			$player->getAchievements()->award($id);
		}
	}

	/** Gives an achievement when every one of its steps was done; the order does not matter. */
	public static function step(Player $player, string $id, string $step) : void{
		if(self::counts($player)){
			$player->getAchievements()->addUnique($id, $step);
		}
	}

	public static function onItem(Player $player, Item $item) : void{
		if($item->isNull() || !self::counts($player) || !$player->getAchievements()->see($item->getStateId())){
			return;
		}
		$achievements = $player->getAchievements();
		$name = self::shortName($item);
		if(isset(self::ITEMS[$name])){
			$achievements->award(self::ITEMS[$name]);
		}elseif(preg_match('/_(log|wood|stem|hyphae)$/', $name) === 1){
			$achievements->award("getting_wood");
		}elseif(($block = $item->getBlock()) instanceof Wool){
			$achievements->addUnique("rainbow_collection", strtolower($block->getColor()->name));
		}
	}

	/** @param Item[] $results */
	public static function onCraft(Player $player, array $results) : void{
		if(!self::counts($player)){
			return;
		}
		$achievements = $player->getAchievements();
		foreach($results as $item){
			$name = self::shortName($item);
			if(isset(self::CRAFTED[$name])){
				$achievements->award(self::CRAFTED[$name]);
			}
			foreach(["_pickaxe" => "time_to_mine", "_hoe" => "time_to_farm", "_sword" => "time_to_strike", "_axe" => null, "_shovel" => null] as $end => $id){
				if(str_ends_with($name, $end)){
					if($id !== null){
						$achievements->award($id);
					}
					if($end !== "_sword"){
						$achievements->addUnique("moar_tools", $end);
					}
				}
			}
		}
	}

	/** @param float $hunger hunger bar before eating */
	public static function onConsume(Player $player, Item $item, float $hunger) : void{
		$type = $item->getTypeId();
		if($type === VanillaItems::ENCHANTED_GOLDEN_APPLE()->getTypeId()){
			self::earn($player, "overpowered");
		}elseif($type === VanillaItems::COOKED_PORKCHOP()->getTypeId()){
			self::earn($player, "pork_chop");
		}elseif($type === VanillaItems::ROTTEN_FLESH()->getTypeId() && $hunger < 1){
			self::earn($player, "iron_belly");
		}
	}

	public static function onDamage(EntityDamageByEntityEvent $event) : void{
		$player = $event->getDamager();
		if($player instanceof Player && $event->getEntity() !== $player && $event->getFinalDamage() >= 18 && !$event instanceof EntityDamageByChildEntityEvent){
			self::earn($player, "overkill");
		}
	}

	public static function onKill(Living $victim) : void{
		$cause = $victim->getLastDamageCause();
		if(!$cause instanceof EntityDamageByEntityEvent || !($player = $cause->getDamager()) instanceof Player || $victim instanceof Player){
			return;
		}
		$type = $victim::getNetworkTypeId();
		$projectile = $cause instanceof EntityDamageByChildEntityEvent ? $cause->getChild() : null;
		if(self::isMonster($victim)){
			self::earn($player, "monster_hunter");
		}
		if($type === EntityIds::WITHER){
			self::earn($player, "the_beginning");
		}elseif($type === EntityIds::ENDER_DRAGON){
			self::earn($player, "the_end");
		}elseif($type === EntityIds::GHAST && $projectile !== null && $projectile::getNetworkTypeId() === EntityIds::FIREBALL){
			self::earn($player, "return_to_sender");
		}elseif($projectile instanceof Arrow){
			if($type === EntityIds::CREEPER){
				self::earn($player, "archer");
			}elseif($type === EntityIds::SKELETON && $player->getWorld() === $victim->getWorld() && $player->getPosition()->distanceSquared($victim->getPosition()) >= 2500){
				self::earn($player, "sniper_duel");
			}
		}
	}

	private static function isMonster(Entity $entity) : bool{
		return $entity instanceof \pocketmine\entity\GenericHostileMob || $entity instanceof \pocketmine\entity\GenericHostileFlyingMob || $entity instanceof \pocketmine\entity\Zombie;
	}

	public static function onTame(Player $player, Entity $animal) : void{
		$type = $animal::getNetworkTypeId();
		self::earn($player, "best_friends");
		if($type === EntityIds::HORSE){
			self::earn($player, "saddle_up");
		}elseif($type === EntityIds::WOLF && self::counts($player)){
			$player->getAchievements()->add("leader_of_the_pack");
		}
	}

	public static function onTrade(Player $player, TradeOffer $offer, int $times) : void{
		if(!self::counts($player)){
			return;
		}
		$emerald = VanillaItems::EMERALD()->getTypeId();
		$emeralds = 0;
		foreach([$offer->getBuyAFor($player), $offer->getBuyB(), $offer->getSell()] as $item){
			if($item !== null && $item->getTypeId() === $emerald){
				$emeralds += $item->getCount() * $times;
			}
		}
		if($emeralds > 0){
			$player->getAchievements()->add("haggler", $emeralds);
		}
		if($player->getPosition()->y >= World::Y_MAX - 1){
			$player->getAchievements()->award("star_trader");
		}
	}

	/** Called once a second. */
	public static function tick(Player $player) : void{
		if(!self::counts($player)){
			return;
		}
		$achievements = $player->getAchievements();
		$world = $player->getWorld();
		$pos = $player->getPosition();
		$achievements->add("passing_the_time"); //100 days of 20 minutes, in seconds

		$dimension = $world->getDimensionId();
		if($dimension === DimensionIds::NETHER){
			$achievements->award("into_the_nether");
		}elseif($dimension === DimensionIds::THE_END){
			$achievements->award("the_end_door");
		}
		if(!$achievements->has("adventuring_time")){
			$achievements->addUnique("adventuring_time", (string) $world->getBiomeId($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		}
		if(!$achievements->has("stayin_frosty") && $player->getEffects()->has(VanillaEffects::FIRE_RESISTANCE()) && $world->getBlock($pos) instanceof \pocketmine\block\Lava){
			$achievements->award("stayin_frosty");
		}
		if(!$achievements->has("cover_me_in_debris")){
			$pieces = 0;
			foreach($player->getArmorInventory()->getContents() as $item){
				if($item instanceof Armor && $item->getMaterial() === VanillaArmorMaterials::NETHERITE()){
					++$pieces;
				}
			}
			if($pieces === 4){
				$achievements->award("cover_me_in_debris");
			}
		}
		if(!$achievements->has("on_a_rail")){
			self::$rides ??= new \WeakMap();
			if(!RidingManager::getVehicle($player) instanceof MinecartEntity){
				unset(self::$rides[$player]);
			}elseif(!isset(self::$rides[$player])){
				self::$rides[$player] = $pos->asVector3();
			}else{
				$start = self::$rides[$player];
				if(sqrt(($pos->x - $start->x) ** 2 + ($pos->z - $start->z) ** 2) >= 500){
					$achievements->award("on_a_rail");
				}
			}
		}
	}
}
