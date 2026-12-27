<?php

/*
 * BetterPMMP - a block from custom_blocks.yml or registered by a plugin.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\block\custom;

use pocketmine\block\Block;
use pocketmine\block\BlockIdentifier;
use pocketmine\block\BlockTypeInfo;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\IntTag;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function array_map;
use function array_search;
use function count;
use function max;
use function min;
use function mt_getrandmax;
use function mt_rand;

/**
 * Plugins can extend this class for own behaviour (onInteract(), onScheduledUpdate(), getDropsForCompatibleTool(), ...)
 * and pass it to {@link CustomBlocks::register()}. The block's states come from its settings (rotation and variants);
 * a subclass must not add more, since worker threads only know the settings. Use a tile for further data.
 */
class CustomBlock extends Block{
	/** saved states, also the names the client knows */
	public const STATE_ROTATION = "betterpmmp:rotation";
	public const STATE_VARIANT = "betterpmmp:variant";

	/** value of the rotation state => direction the front looks to */
	private const FACINGS = [Facing::NORTH, Facing::WEST, Facing::SOUTH, Facing::EAST, Facing::UP, Facing::DOWN];
	private const AXES = [Axis::Y, Axis::X, Axis::Z];
	/** quarter turns around x, y and z for the values of the rotation state */
	private const FACING_TURNS = [[0, 0, 0], [0, 1, 0], [0, 2, 0], [0, 3, 0], [1, 0, 0], [3, 0, 0]];
	private const AXIS_TURNS = [[0, 0, 0], [0, 0, 1], [1, 0, 0]];

	private int $facing = Facing::NORTH;
	private int $axis = Axis::Y;
	private int $variant = 0;

	final public function __construct(private CustomBlockDefinition $definition){
		parent::__construct(new BlockIdentifier($definition->typeId), $definition->name, new BlockTypeInfo($definition->createBreakInfo()));
	}

	public function getDefinition() : CustomBlockDefinition{
		return $this->definition;
	}

	/** The id with namespace, e.g. "myserver:ruby_block". */
	public function getIdentifier() : string{
		return $this->definition->id;
	}

	final protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		match($this->definition->rotation){
			CustomBlockDefinition::ROTATION_HORIZONTAL => $w->horizontalFacing($this->facing),
			CustomBlockDefinition::ROTATION_ALL => $w->facing($this->facing),
			CustomBlockDefinition::ROTATION_AXIS => $w->axis($this->axis),
			default => null
		};
		if($this->definition->getVariantCount() > 1){
			$w->boundedIntAuto(0, $this->definition->getVariantCount() - 1, $this->variant);
		}
	}

	/** Direction the front looks to (rotation "horizontal" or "all"), see {@link Facing}. */
	public function getFacing() : int{ return $this->facing; }

	/** @return $this */
	public function setFacing(int $facing) : self{
		Facing::validate($facing);
		if($this->definition->rotation !== CustomBlockDefinition::ROTATION_ALL && Facing::axis($facing) === Axis::Y){
			throw new \InvalidArgumentException("This block can only look to the four sides");
		}
		$this->facing = $facing;
		return $this;
	}

	/** Axis the block lies along (rotation "axis"), see {@link Axis}. */
	public function getAxis() : int{ return $this->axis; }

	/** @return $this */
	public function setAxis(int $axis) : self{
		$this->axis = $axis;
		return $this;
	}

	/** 0 = the block's own look, 1 and up = its variants. */
	public function getVariant() : int{ return $this->variant; }

	/** @return $this */
	public function setVariant(int $variant) : self{
		if($variant < 0 || $variant >= $this->definition->getVariantCount()){
			throw new \InvalidArgumentException("This block has the variants 0 to " . ($this->definition->getVariantCount() - 1));
		}
		$this->variant = $variant;
		return $this;
	}

	/** Number of values the rotation state has. */
	public static function rotationCount(string $rotation) : int{
		return match($rotation){
			CustomBlockDefinition::ROTATION_HORIZONTAL => 4,
			CustomBlockDefinition::ROTATION_ALL => 6,
			CustomBlockDefinition::ROTATION_AXIS => 3,
			default => 1
		};
	}

	/** @return array{int, int, int} quarter turns around x, y and z */
	public static function turns(string $rotation, int $value) : array{
		return $rotation === CustomBlockDefinition::ROTATION_AXIS ? self::AXIS_TURNS[$value] : self::FACING_TURNS[$value];
	}

	private function rotationValue() : int{
		return (int) match($this->definition->rotation){
			CustomBlockDefinition::ROTATION_NONE => 0,
			CustomBlockDefinition::ROTATION_AXIS => array_search($this->axis, self::AXES, true),
			default => array_search($this->facing, self::FACINGS, true)
		};
	}

	/**
	 * @internal
	 * @return array<string, IntTag> the states saved in worlds and known to the client
	 */
	final public function writeStates() : array{
		$states = [];
		if($this->definition->rotation !== CustomBlockDefinition::ROTATION_NONE){
			$states[self::STATE_ROTATION] = new IntTag($this->rotationValue());
		}
		if($this->definition->getVariantCount() > 1){
			$states[self::STATE_VARIANT] = new IntTag($this->variant);
		}
		return $states;
	}

	/**
	 * @internal
	 * Takes over saved states. States the block no longer or not yet has are ignored: the owner may have changed its
	 * rotation or variants since the world was saved.
	 * @param array<string, \pocketmine\nbt\tag\Tag> $states
	 */
	final public function readStates(array $states) : void{
		$rotation = $states[self::STATE_ROTATION] ?? null;
		$value = $rotation instanceof IntTag && $rotation->getValue() >= 0 && $rotation->getValue() < self::rotationCount($this->definition->rotation) ? $rotation->getValue() : 0;
		if($this->definition->rotation === CustomBlockDefinition::ROTATION_AXIS){
			$this->axis = self::AXES[$value];
		}else{
			$this->facing = self::FACINGS[$value];
		}
		$variant = $states[self::STATE_VARIANT] ?? null;
		$this->variant = $variant instanceof IntTag ? max(0, min($this->definition->getVariantCount() - 1, $variant->getValue())) : 0;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->axis = Facing::axis($face);
		if($player !== null){
			$pitch = $player->getLocation()->getPitch();
			$this->facing = match(true){
				$this->definition->rotation === CustomBlockDefinition::ROTATION_ALL && $pitch > 45 => Facing::UP,
				$this->definition->rotation === CustomBlockDefinition::ROTATION_ALL && $pitch < -45 => Facing::DOWN,
				default => Facing::opposite($player->getHorizontalFacing())
			};
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!$this->definition->interact){
			return false;
		}
		$this->variant = ($this->variant + 1) % $this->definition->getVariantCount();
		$this->position->getWorld()->setBlock($this->position, $this);
		return true;
	}

	/** @return AxisAlignedBB[] */
	protected function recalculateCollisionBoxes() : array{
		$turns = self::turns($this->definition->rotation, $this->rotationValue());
		return array_map(fn(array $box) => self::turnBox($box, $turns), $this->definition->collision);
	}

	/**
	 * Turns a box around the block's centre like the client does with the model.
	 * @param array<mixed>         $box in pixels
	 * @param array{int, int, int} $turns
	 *
	 * @phpstan-param array{float, float, float, float, float, float} $box
	 */
	private static function turnBox(array $box, array $turns) : AxisAlignedBB{
		$a = [$box[0] - 8, $box[1] - 8, $box[2] - 8];
		$b = [$box[3] - 8, $box[4] - 8, $box[5] - 8];
		foreach([[1, 2], [2, 0], [0, 1]] as $axis => [$u, $v]){
			for($i = 0; $i < $turns[$axis]; ++$i){
				[$a[$u], $a[$v]] = [-$a[$v], $a[$u]];
				[$b[$u], $b[$v]] = [-$b[$v], $b[$u]];
			}
		}
		return new AxisAlignedBB(
			(min($a[0], $b[0]) + 8) / 16, (min($a[1], $b[1]) + 8) / 16, (min($a[2], $b[2]) + 8) / 16,
			(max($a[0], $b[0]) + 8) / 16, (max($a[1], $b[1]) + 8) / 16, (max($a[2], $b[2]) + 8) / 16
		);
	}

	public function getLightLevel() : int{
		return $this->definition->looks[$this->variant]["light"];
	}

	public function isTransparent() : bool{
		return !$this->definition->isOpaqueCube();
	}

	public function getLightFilter() : int{
		return $this->definition->lightFilter;
	}

	public function isSolid() : bool{
		return count($this->definition->collision) > 0;
	}

	public function canBeFlowedInto() : bool{
		return count($this->definition->collision) === 0;
	}

	public function canBeReplaced() : bool{
		return $this->definition->replaceable;
	}

	public function getSupportType(int $facing) : SupportType{
		return $this->definition->collision === [[0.0, 0.0, 0.0, 16.0, 16.0, 16.0]] ? SupportType::FULL : SupportType::NONE;
	}

	public function getFrictionFactor() : float{
		return $this->definition->friction;
	}

	public function getFlameEncouragement() : int{
		return $this->definition->flameEncouragement;
	}

	public function getFlammability() : int{
		return $this->definition->flammability;
	}

	public function getFuelTime() : int{
		return $this->definition->fuelTicks;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		if($this->definition->drops === null){
			return parent::getDropsForCompatibleTool($item);
		}
		$drops = [];
		foreach($this->definition->drops as $name => [$min, $max, $chance]){
			$drop = StringToItemParser::getInstance()->parse((string) $name);
			$count = mt_rand($min, $max);
			if($drop !== null && $count > 0 && ($chance >= 1 || mt_rand() / mt_getrandmax() < $chance)){
				$drops[] = $drop->setCount($count);
			}
		}
		return $drops;
	}

	public function isAffectedBySilkTouch() : bool{
		return $this->definition->silkTouch;
	}

	protected function getXpDropAmount() : int{
		return mt_rand(...$this->definition->experience);
	}
}
