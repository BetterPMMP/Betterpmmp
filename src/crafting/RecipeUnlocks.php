<?php

/*
 * BetterPMMP - which recipes a player has to unlock, and how.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\crafting;

use pocketmine\data\bedrock\item\ItemTypeSerializeException;
use pocketmine\item\Item;
use pocketmine\network\mcpe\protocol\types\recipe\RecipeUnlockingContext;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use function array_keys;
use function array_search;
use function count;
use function spl_object_id;
use function str_ends_with;
use function str_replace;

/**
 * Unlock conditions and stable names of the crafting table recipes. Recipes nobody set a condition for (all
 * plugin recipes, for example) are unlocked from the start.
 */
final class RecipeUnlocks{

	/** @var array<int, list<RecipeIngredient>> recipe index => getting any of these unlocks it */
	private array $ingredients = [];
	/** @var array<int, RecipeUnlockingContext> */
	private array $contexts = [];
	/** @var array<int, string>|null */
	private ?array $names = null;
	/** @var array<string, int> */
	private array $indexes = [];
	/** @var array<int, list<string>> item state ID => recipe names */
	private array $itemCache = [];
	/** @var array<string, array<string, array{RecipeIngredient, list<int>}>>|null */
	private ?array $lookup = null;

	public function __construct(private readonly CraftingManager $manager){
		$manager->getRecipeRegisteredCallbacks()->add(function() : void{
			$this->names = null;
			$this->itemCache = [];
		});
	}

	/**
	 * Locks a registered recipe until the player gets one of the ingredients.
	 * @param RecipeIngredient[] $ingredients
	 * @phpstan-param list<RecipeIngredient> $ingredients
	 */
	public function setIngredients(CraftingRecipe $recipe, array $ingredients) : void{
		$index = array_search($recipe, $this->manager->getCraftingRecipeIndex(), true);
		if($index === false){
			throw new \InvalidArgumentException("The recipe has to be registered first");
		}
		$this->setByIndex($index, $ingredients);
	}

	/**
	 * @internal used while the vanilla recipes are loaded
	 * @param RecipeIngredient[] $ingredients
	 * @phpstan-param list<RecipeIngredient> $ingredients
	 */
	public function setByIndex(int $index, array $ingredients) : void{
		if(count($ingredients) === 0){
			unset($this->ingredients[$index]);
		}else{
			$this->ingredients[$index] = $ingredients;
		}
		$this->itemCache = [];
		$this->lookup = null;
	}

	/** @internal */
	public function setContext(int $index, RecipeUnlockingContext $context) : void{
		$this->contexts[$index] = $context;
	}

	/**
	 * @return RecipeIngredient[]|null
	 * @phpstan-return list<RecipeIngredient>|null
	 */
	public function getIngredients(int $index) : ?array{ return $this->ingredients[$index] ?? null; }

	public function getContext(int $index) : RecipeUnlockingContext{
		return isset($this->ingredients[$index]) ? RecipeUnlockingContext::NONE : ($this->contexts[$index] ?? RecipeUnlockingContext::ALWAYS_UNLOCKED);
	}

	public function isLockable(int $index) : bool{
		return $this->getContext($index) !== RecipeUnlockingContext::ALWAYS_UNLOCKED;
	}

	/** @return array<int, string> recipe index => name, e.g. minecraft:chest or minecraft:stick_2 */
	public function getNames() : array{
		if($this->names === null){
			$this->names = $this->indexes = $used = [];
			foreach($this->manager->getCraftingRecipeIndex() as $index => $recipe){
				$results = match(true){
					$recipe instanceof ShapedRecipe, $recipe instanceof ShapelessRecipe => $recipe->getResults(),
					default => []
				};
				$base = count($results) > 0 ? (self::itemName($results[0]) ?? "betterpmmp:recipe") : "betterpmmp:recipe";
				$number = $used[$base] = ($used[$base] ?? 0) + 1;
				$name = $number === 1 ? $base : $base . "_" . $number;
				while(isset($this->indexes[$name])){ //an item whose own name ends in a number
					$name .= "_r";
				}
				$this->names[$index] = $name;
				$this->indexes[$name] = $index;
			}
		}
		return $this->names;
	}

	public function getName(int $index) : ?string{ return $this->getNames()[$index] ?? null; }

	/** Finds a recipe by its name; "chest" means "minecraft:chest". */
	public function getIndex(string $name) : ?int{
		$this->getNames();
		return $this->indexes[$name] ?? $this->indexes["minecraft:" . $name] ?? null;
	}

	/**
	 * Most ingredients are one certain item; only tags and the like have to be asked for every item.
	 * @return array<string, array<string, array{RecipeIngredient, list<int>}>>
	 */
	private function getLookup() : array{
		if($this->lookup === null){
			$this->lookup = [];
			foreach($this->ingredients as $index => $ingredients){
				foreach($ingredients as $ingredient){
					$group = match(true){
						$ingredient instanceof MetaWildcardRecipeIngredient => "name:" . $ingredient->getItemId(),
						$ingredient instanceof ExactRecipeIngredient => "type:" . $ingredient->getItem()->getTypeId(),
						default => "other"
					};
					$key = $ingredient instanceof TagWildcardRecipeIngredient ? $ingredient->getTagName() : (string) spl_object_id($ingredient);
					$this->lookup[$group][$key][0] = $ingredient;
					$this->lookup[$group][$key][1][] = $index;
				}
			}
		}
		return $this->lookup;
	}

	/** @return list<string> names of the recipes this item unlocks */
	public function getUnlockedBy(Item $item) : array{
		$id = $item->getStateId();
		if(!isset($this->itemCache[$id])){
			$names = $this->getNames();
			$found = [];
			$lookup = $this->getLookup();
			foreach([$lookup["name:" . self::itemName($item)] ?? [], $lookup["type:" . $item->getTypeId()] ?? [], $lookup["other"] ?? []] as $candidates){
				foreach($candidates as [$ingredient, $indexes]){
					if($ingredient->accepts($item)){
						foreach($indexes as $index){
							if(isset($names[$index])){
								$found[$names[$index]] = true;
							}
						}
					}
				}
			}
			$found = array_keys($found);
			$this->itemCache[$id] = $found;
		}
		return $this->itemCache[$id];
	}

	/** @return list<string> names of the recipes a situation unlocks */
	public function getUnlockedByContext(RecipeUnlockingContext $context) : array{
		$names = $this->getNames();
		$found = [];
		foreach($this->contexts as $index => $c){
			if($c === $context && isset($names[$index])){
				$found[] = $names[$index];
			}
		}
		return $found;
	}

	/** @internal vanilla recipes without an unlock item: chests need a full inventory, boats need water */
	public static function vanillaContext(Item $result) : RecipeUnlockingContext{
		$name = str_replace("minecraft:", "", self::itemName($result) ?? "");
		return match(true){
			$name === "chest" => RecipeUnlockingContext::PLAYER_HAS_MANY_ITEMS,
			str_ends_with($name, "_boat"), str_ends_with($name, "_raft") => RecipeUnlockingContext::PLAYER_IN_WATER,
			default => RecipeUnlockingContext::ALWAYS_UNLOCKED
		};
	}

	public static function itemName(Item $item) : ?string{
		try{
			return GlobalItemDataHandlers::getSerializer()->serializeType($item)->getName();
		}catch(ItemTypeSerializeException){
			return null;
		}
	}
}
