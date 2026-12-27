<?php

/*
 * BetterPMMP - jigsaw layout: puts structures together from template pools.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\OverworldClimate;
use function array_column;
use function array_unique;
use function array_shift;
use function count;
use function intdiv;
use function is_string;
use function krsort;
use function max;
use function min;
use function usort;

/**
 * Follows the rules of the game: every template has jigsaw blocks naming a pool of templates that may be attached
 * there. Starting with one template, a random fitting one is attached to each jigsaw block as long as it does not
 * overlap anything, until the maximum depth is reached.
 */
final class Jigsaw{
	private const OFFSET = ["north" => [0, 0, -1], "south" => [0, 0, 1], "west" => [-1, 0, 0], "east" => [1, 0, 0], "up" => [0, 1, 0], "down" => [0, -1, 0]];
	private const CLOCKWISE = ["north" => "east", "east" => "south", "south" => "west", "west" => "north", "up" => "up", "down" => "down"];
	private const OPPOSITE = ["north" => "south", "east" => "west", "south" => "north", "west" => "east", "up" => "down", "down" => "up"];

	/** @var array<string, list<array<string, mixed>>> pool name => elements, repeated by weight */
	private static array $pools = [];
	/** @var array<string, int> */
	private static array $maxHeight = [];

	/** @var array<string, array<int, array{int, int, int, int, int, int}>> element key => rotation => box at 0, 0, 0 */
	private static array $boxes = [];
	/** @var array<string, bool> element key => whether its jigsaw blocks have different selection priorities */
	private static array $sorted = [];

	/** @var array<string, array<int, int>> element key => rotation => room to keep free above it */
	private array $expansions = [];
	/** @var list<JigsawPiece> */
	private array $pieces = [];

	/**
	 * @param array<string, string> $aliases pool names replaced for this structure
	 */
	private function __construct(
		private StructureContext $ctx,
		private Random $random,
		private int $maxDepth,
		private bool $expansionHack,
		private array $aliases
	){}

	/**
	 * @param array<string, string> $aliases
	 * @param int|null $y height of the start, null = on the surface (plus $offset)
	 * @return list<JigsawPiece>
	 */
	public static function layout(StructureContext $ctx, Random $random, string $startPool, int $x, ?int $y, int $offset, int $z, int $maxDepth, int $maxDistance, bool $expansionHack, array $aliases = [], ?string $startJigsaw = null) : array{
		$self = new self($ctx, $random, $maxDepth, $expansionHack, $aliases);
		$elements = $self->elements($startPool);
		if($elements === []){
			return [];
		}
		$element = $elements[$random->nextBoundedInt(count($elements))];
		if($element["element_type"] === "minecraft:empty_pool_element"){
			return [];
		}
		$rotation = $random->nextBoundedInt(4);
		$px = $x;
		$py = $y ?? 0;
		$pz = $z;
		if($startJigsaw !== null){
			foreach(self::jigsaws($element, $rotation) as $jigsaw){
				if($jigsaw["name"] === $startJigsaw){
					$px -= $jigsaw["pos"][0];
					$py -= $jigsaw["pos"][1];
					$pz -= $jigsaw["pos"][2];
					break;
				}
			}
		}
		$box = self::box($element, $px, $py, $pz, $rotation);
		$centerX = intdiv($box[0] + $box[3], 2);
		$centerZ = intdiv($box[2] + $box[5], 2);
		if($y === null){
			$shift = self::surface($ctx, $centerX, $centerZ) + 1 + $offset - ($box[1] + 1);
			$py += $shift;
			$box[1] += $shift;
			$box[4] += $shift;
		}
		$start = new JigsawPiece($element, $px, $py, $pz, $rotation, $box, 1);
		$self->pieces[] = $start;
		if($maxDepth > 0){
			$centerY = $py;
			$limit = [$centerX - $maxDistance, $centerY - $maxDistance, $centerZ - $maxDistance, $centerX + $maxDistance, $centerY + $maxDistance, $centerZ + $maxDistance];
			$self->run($start, new JigsawSpace($limit, [$box]));
		}
		return $self->pieces;
	}

	/** Highest block of a column, ground or water. */
	public static function surface(StructureContext $ctx, int $x, int $z) : int{
		return max(OverworldClimate::SEA_LEVEL, $ctx->heightAt($x, $z));
	}

	private function run(JigsawPiece $start, JigsawSpace $space) : void{
		$queue = [0 => [[$start, $space, 0]]];
		while($queue !== []){
			krsort($queue);
			foreach($queue as $priority => $entries){
				[$piece, $free, $depth] = array_shift($entries);
				if($entries === []){
					unset($queue[$priority]);
				}else{
					$queue[$priority] = $entries;
				}
				break;
			}
			foreach($this->attach($piece, $free, $depth) as [$priority, $entry]){
				$queue[$priority][] = $entry;
			}
		}
	}

	/** @return list<array{int, array{JigsawPiece, JigsawSpace, int}}> */
	private function attach(JigsawPiece $piece, JigsawSpace $outside, int $depth) : array{
		$placed = [];
		$inside = null;
		$box = $piece->box;
		$rigid = $piece->isRigid();
		foreach($this->shuffledJigsaws($piece->element, $piece->rotation) as $jigsaw){
			$pool = $this->aliases[$jigsaw["pool"]] ?? $jigsaw["pool"];
			$data = $pool === "empty" ? null : VanillaTemplates::pool($pool);
			if($data === null){
				continue;
			}
			[$dx, $dy, $dz] = self::OFFSET[$jigsaw["front"]];
			$jx = $piece->x + $jigsaw["pos"][0];
			$jy = $piece->y + $jigsaw["pos"][1];
			$jz = $piece->z + $jigsaw["pos"][2];
			$tx = $jx + $dx;
			$ty = $jy + $dy;
			$tz = $jz + $dz;
			$relative = $jy - $box[1];
			if($tx >= $box[0] && $tx <= $box[3] && $ty >= $box[1] && $ty <= $box[4] && $tz >= $box[2] && $tz <= $box[5]){
				$space = $inside ??= new JigsawSpace($box, []);
			}else{
				$space = $outside;
			}
			$candidates = $depth !== $this->maxDepth ? $this->shuffle($this->elements($pool)) : [];
			foreach($this->shuffle($this->elements((string) ($data["fallback"] ?? "empty"))) as $element){
				$candidates[] = $element;
			}
			$surface = null;
			$tried = [];
			foreach($candidates as $element){
				if($element["element_type"] === "minecraft:empty_pool_element"){
					break;
				}
				if(isset($tried[$element["key"]])){
					continue; //the same template did not fit before
				}
				$tried[$element["key"]] = true;
				foreach($this->shuffle([0, 1, 2, 3]) as $rotation){
					if(!self::canAttach($jigsaw, $element, $rotation)){
						//the order of its jigsaw blocks does not matter, but the random numbers for it have to be used up:
						//otherwise structures that are already partly generated would continue differently
						for($i = count(self::jigsaws($element, $rotation)) - 1; $i > 0; --$i){
							$this->random->nextInt();
						}
						continue;
					}
					$others = $this->shuffledJigsaws($element, $rotation);
					$key = $element["key"];
					$local = self::$boxes[$key][$rotation] ??= self::box($element, 0, 0, 0, $rotation);
					$expand = $this->expansionHack && $local[4] - $local[1] + 1 <= 16 ? $this->expansions[$key][$rotation] ??= $this->expansion($others, $local) : 0;
					foreach($others as $other){
						if(!self::matches($jigsaw, $other)){
							continue;
						}
						$px = $tx - $other["pos"][0];
						$py = $ty - $other["pos"][1];
						$pz = $tz - $other["pos"][2];
						$newBox = [$local[0] + $px, $local[1] + $py, $local[2] + $pz, $local[3] + $px, $local[4] + $py, $local[5] + $pz];
						$newRigid = ($element["projection"] ?? "rigid") === "rigid";
						$step = $relative - $other["pos"][1] + $dy;
						if($rigid && $newRigid){
							$minY = $box[1] + $step;
						}else{
							$surface ??= self::surface($this->ctx, $jx, $jz) + 1;
							$minY = $surface - $other["pos"][1];
						}
						$shift = $minY - $newBox[1];
						$newBox[1] += $shift;
						$newBox[4] += $shift;
						if($expand > 0){
							$newBox[4] = max($newBox[4], $newBox[1] + max($expand + 1, $newBox[4] - $newBox[1]));
						}
						if(!$space->fits($newBox)){
							continue;
						}
						$space->used[] = $newBox;
						$new = new JigsawPiece($element, $px, $py + $shift, $pz, $rotation, $newBox, $newRigid ? $piece->groundDelta - $step : 1);
						$this->pieces[] = $new;
						if($depth + 1 <= $this->maxDepth){
							$placed[] = [$jigsaw["placement"], [$new, $space, $depth + 1]];
						}
						continue 4;
					}
				}
			}
		}
		return $placed;
	}

	/**
	 * @param array<string, mixed> $jigsaw
	 * @param array<string, mixed> $other
	 */
	private static function matches(array $jigsaw, array $other) : bool{
		return $jigsaw["target"] === $other["name"] && $other["front"] === self::OPPOSITE[$jigsaw["front"]] && ($jigsaw["rollable"] || $jigsaw["top"] === $other["top"]);
	}

	/**
	 * Whether an element has any jigsaw block that fits, whatever the order.
	 *
	 * @param array<string, mixed> $jigsaw
	 * @param array<string, mixed> $element
	 */
	private static function canAttach(array $jigsaw, array $element, int $rotation) : bool{
		foreach(self::jigsaws($element, $rotation) as $other){
			if(self::matches($jigsaw, $other)){
				return true;
			}
		}
		return false;
	}

	/** Room to keep free above a template for what may be attached inside it later (roofs of houses on streets). */
	private function expansion(array $jigsaws, array $box) : int{
		$height = 0;
		foreach($jigsaws as $jigsaw){
			[$dx, $dy, $dz] = self::OFFSET[$jigsaw["front"]];
			$x = $jigsaw["pos"][0] + $dx;
			$y = $jigsaw["pos"][1] + $dy;
			$z = $jigsaw["pos"][2] + $dz;
			if($x >= $box[0] && $x <= $box[3] && $y >= $box[1] && $y <= $box[4] && $z >= $box[2] && $z <= $box[5]){
				$pool = $this->aliases[$jigsaw["pool"]] ?? $jigsaw["pool"];
				$height = max($height, $this->poolHeight($pool), $this->poolHeight((string) (VanillaTemplates::pool($pool)["fallback"] ?? "empty")));
			}
		}
		return $height;
	}

	private function poolHeight(string $pool) : int{
		if(!isset(self::$maxHeight[$pool])){
			$height = 0;
			foreach($this->elements($pool) as $element){
				if($element["element_type"] !== "minecraft:empty_pool_element"){
					$box = self::box($element, 0, 0, 0, 0);
					$height = max($height, $box[4] - $box[1] + 1);
				}
			}
			self::$maxHeight[$pool] = $height;
		}
		return self::$maxHeight[$pool];
	}

	/** @return list<array<string, mixed>> */
	private function elements(string $pool) : array{
		$pool = VanillaTemplates::name($pool);
		if(!isset(self::$pools[$pool])){
			$elements = [];
			foreach(VanillaTemplates::pool($pool)["elements"] ?? [] as $index => $entry){
				$element = $entry["element"];
				$element["key"] = $pool . "#" . $index;
				for($i = 0; $i < ($entry["weight"] ?? 1); ++$i){
					$elements[] = $element;
				}
			}
			self::$pools[$pool] = $elements;
		}
		return self::$pools[$pool];
	}

	/**
	 * @template T
	 * @param list<T> $list
	 * @return list<T>
	 */
	private function shuffle(array $list) : array{
		for($i = count($list) - 1; $i > 0; --$i){
			$j = $this->random->nextBoundedInt($i + 1);
			[$list[$i], $list[$j]] = [$list[$j], $list[$i]];
		}
		return $list;
	}

	/** @return list<array<string, mixed>> */
	private function shuffledJigsaws(array $element, int $rotation) : array{
		$list = $this->shuffle(self::jigsaws($element, $rotation));
		if(self::$sorted[$element["key"]] ??= count(array_unique(array_column($list, "selection"))) > 1){
			usort($list, static fn(array $a, array $b) : int => $b["selection"] <=> $a["selection"]);
		}
		return $list;
	}

	/** Templates of an element: one, several drawn over each other (list) or none (feature). @return list<array<string, mixed>> */
	public static function parts(array $element) : array{
		return match($element["element_type"]){
			"minecraft:single_pool_element", "minecraft:legacy_single_pool_element" => [$element],
			"minecraft:list_pool_element" => $element["elements"],
			default => [],
		};
	}

	/** @return list<array<string, mixed>> jigsaw blocks of an element, turned by the rotation */
	public static function jigsaws(array $element, int $rotation) : array{
		static $cache = [];
		$key = $element["key"] . ":" . $rotation;
		if(isset($cache[$key])){
			return $cache[$key];
		}
		if($element["element_type"] === "minecraft:feature_pool_element"){
			$list = [["pos" => [0, 0, 0], "front" => "down", "top" => "south", "name" => "bottom", "target" => "empty", "pool" => "empty", "rollable" => true, "final" => "minecraft:air", "selection" => 0, "placement" => 0]];
		}else{
			$part = self::parts($element)[0] ?? null;
			$list = $part !== null && is_string($part["location"] ?? null) ? VanillaTemplates::info($part["location"])["jigsaws"] ?? [] : [];
		}
		foreach($list as &$jigsaw){
			[$x, $z] = self::rotate($jigsaw["pos"][0], $jigsaw["pos"][2], $rotation);
			$jigsaw["pos"] = [$x, $jigsaw["pos"][1], $z];
			for($i = 0; $i < $rotation; ++$i){
				$jigsaw["front"] = self::CLOCKWISE[$jigsaw["front"]];
				$jigsaw["top"] = self::CLOCKWISE[$jigsaw["top"]];
			}
		}
		unset($jigsaw);
		return $cache[$key] = $list;
	}

	/** @return array{int, int, int, int, int, int} */
	public static function box(array $element, int $x, int $y, int $z, int $rotation) : array{
		$box = null;
		foreach(self::parts($element) as $part){
			$size = VanillaTemplates::info($part["location"])["size"] ?? [1, 1, 1];
			[$ex, $ez] = self::rotate(max(0, $size[0] - 1), max(0, $size[2] - 1), $rotation);
			$new = [$x + min(0, $ex), $y, $z + min(0, $ez), $x + max(0, $ex), $y + max(0, $size[1] - 1), $z + max(0, $ez)];
			$box = $box === null ? $new : [min($box[0], $new[0]), min($box[1], $new[1]), min($box[2], $new[2]), max($box[3], $new[3]), max($box[4], $new[4]), max($box[5], $new[5])];
		}
		return $box ?? [$x, $y, $z, $x, $y, $z];
	}

	/** @return array{int, int} */
	public static function rotate(int $x, int $z, int $rotation) : array{
		return match($rotation & 3){
			1 => [-$z, $x],
			2 => [-$x, -$z],
			3 => [$z, -$x],
			default => [$x, $z],
		};
	}
}

/** Free room for new pieces: a box minus the pieces already in it. */
final class JigsawSpace{

	/**
	 * @param array{int, int, int, int, int, int} $limit
	 * @param list<array{int, int, int, int, int, int}> $used
	 */
	public function __construct(private array $limit, public array $used){}

	/** @param array{int, int, int, int, int, int} $box */
	public function fits(array $box) : bool{
		$l = $this->limit;
		if($box[0] < $l[0] || $box[1] < $l[1] || $box[2] < $l[2] || $box[3] > $l[3] || $box[4] > $l[4] || $box[5] > $l[5]){
			return false;
		}
		foreach($this->used as $u){
			if($box[3] >= $u[0] && $box[0] <= $u[3] && $box[4] >= $u[1] && $box[1] <= $u[4] && $box[5] >= $u[2] && $box[2] <= $u[5]){
				return false;
			}
		}
		return true;
	}
}
