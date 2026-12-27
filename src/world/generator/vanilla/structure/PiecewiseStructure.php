<?php

/*
 * BetterPMMP - structures that grow room by room.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\world\generator\vanilla\structure;

use pocketmine\utils\Random;
use pocketmine\world\generator\vanilla\Overworld;

/**
 * A structure of rooms with one entrance and any number of open ends (fortress, stronghold). Rooms are drawn in
 * local coordinates: x to the right when seen in a plan, z forward from the entrance wall at z = 0.
 *
 * @phpstan-type Room array{int, int, int, int, int}
 * @phpstan-type Doorway array{int, int, int, int, bool}
 * @phpstan-type OpenEnd array{int, int, int, int, bool, int, string}
 */
abstract class PiecewiseStructure extends Structure{

	/** @return Room width, height, length, entrance x, y of the floor at the entrance */
	abstract protected function room(string $type) : array;

	/** @return list<Doorway> x, z of the wall, floor height difference, turn (-1 towards x = 0, 1 away from it, 0 ahead), flag for what follows */
	abstract protected function exits(string $type, Random $random) : array;

	/** @param list<Doorway> $exits */
	abstract protected function draw(string $type, Transform $t, Random $r, array $exits) : void;

	/**
	 * Draws a room type by weight.
	 * @param array<string, array{int, int, bool, int}> $weights type => [weight, how many at most (0 = any), may follow itself, depth from which on it appears]
	 * @param array<string, int>                        $counts
	 */
	protected static function pick(array $weights, array $counts, string $previous, int $depth, Random $random) : ?string{
		$total = 0;
		$open = [];
		foreach($weights as $type => [$weight, $limit, $row, $from]){
			if(($limit === 0 || ($counts[$type] ?? 0) < $limit) && ($row || $type !== $previous) && $depth >= $from){
				$open[$type] = $weight;
				$total += $weight;
			}
		}
		if($total === 0){
			return null;
		}
		$roll = $random->nextBoundedInt($total);
		foreach($open as $type => $weight){
			$roll -= $weight;
			if($roll < 0){
				return $type;
			}
		}
		return null;
	}

	/**
	 * Adds a room whose entrance is at a place, unless something else is there.
	 *
	 * @param list<OpenEnd> $queue open ends: x, floor y, z, rotation, flag, depth, type before
	 */
	protected function place(StructureStart $start, string $type, int $x, int $floor, int $z, int $rotation, int $depth, Random $random, array &$queue) : ?Transform{
		[$width, $height, $length, $doorX, $floorY] = $this->room($type);
		[$ox, $oz] = Transform::column($x, $z, $rotation, -$doorX, 0);
		$oy = $floor - $floorY;
		if($oy < Overworld::MIN_Y + 6 || $oy + $height > 120){
			return null;
		}
		[$minX, $minZ, $maxX, $maxZ] = Transform::bounds($ox, $oz, $rotation, $width, $length);
		$exits = $this->exits($type, $random);
		$piece = new StructurePiece($minX, $oy, $minZ, $maxX, $oy + $height - 1, $maxZ, function(StructureCanvas $c, Random $r) use ($type, $ox, $oy, $oz, $rotation, $exits) : void{
			$this->draw($type, new Transform($c, $ox, $oy, $oz, $rotation), $r, $exits);
		}, $random->nextInt());
		if($start->collides($piece)){
			return null;
		}
		$start->add($piece);
		foreach($exits as [$ex, $ez, $rise, $turn, $flag]){
			//the next room begins one block outside the wall
			[$nx, $nz] = Transform::column($ox, $oz, $rotation, $ex + $turn, $turn === 0 ? $ez + 1 : $ez);
			$queue[] = [$nx, $floor + $rise, $nz, ($rotation - $turn) & 3, $flag, $depth + 1, $type];
		}
		return new Transform(null, $ox, $oy, $oz, $rotation);
	}
}
