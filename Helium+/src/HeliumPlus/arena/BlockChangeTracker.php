<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\world\World;
use function array_pop;
use function count;

/**
 * Tracks original block state IDs before a block is modified inside a match or FFA arena.
 * Restores only changed blocks in reverse order (optionally batched per tick) without touching world files.
 */
final class BlockChangeTracker{
	/** @var array<string, array{x: int, y: int, z: int, stateId: int}> first-seen original block state keyed by "x:y:z" */
	private array $originals = [];
	/** @var array<string, true> coordinates placed by players (for selective breaking rules) */
	private array $placedCoords = [];
	/** @var list<array{x: int, y: int, z: int, stateId: int}> */
	private array $pendingRestore = [];

	private static function key(int $x, int $y, int $z) : string{
		return $x . ":" . $y . ":" . $z;
	}

	public function recordOriginal(int $x, int $y, int $z, int $originalStateId, bool $playerPlaced = false) : void{
		$k = self::key($x, $y, $z);
		if(!isset($this->originals[$k])){
			$this->originals[$k] = [
				"x" => $x,
				"y" => $y,
				"z" => $z,
				"stateId" => $originalStateId,
			];
		}
		if($playerPlaced){
			$this->placedCoords[$k] = true;
		}
	}

	public function unmarkPlaced(int $x, int $y, int $z) : void{
		unset($this->placedCoords[self::key($x, $y, $z)]);
	}

	public function isPlayerPlaced(int $x, int $y, int $z) : bool{
		return isset($this->placedCoords[self::key($x, $y, $z)]);
	}

	public function hasOriginal(int $x, int $y, int $z) : bool{
		return isset($this->originals[self::key($x, $y, $z)]);
	}

	public function getTrackedCount() : int{
		return count($this->originals);
	}

	public function prepareRestore() : void{
		$this->pendingRestore = array_values($this->originals);
		$this->originals = [];
		$this->placedCoords = [];
	}

	public function hasPendingRestore() : bool{
		return !empty($this->pendingRestore);
	}

	/**
	 * Restores up to $limit blocks on the given world. Returns the number of restored blocks.
	 */
	public function restoreBatch(World $world, int $limit = 250) : int{
		if(empty($this->pendingRestore)){
			return 0;
		}
		$registry = RuntimeBlockStateRegistry::getInstance();
		$restored = 0;
		while($restored < $limit && !empty($this->pendingRestore)){
			$entry = array_pop($this->pendingRestore);
			$block = $registry->fromStateId($entry["stateId"]);
			$world->setBlockAt($entry["x"], $entry["y"], $entry["z"], $block, false);
			$restored++;
		}
		return $restored;
	}

	public function restoreAllImmediately(World $world) : int{
		$this->prepareRestore();
		return $this->restoreBatch($world, count($this->pendingRestore) + 1);
	}

	public function clear() : void{
		$this->originals = [];
		$this->placedCoords = [];
		$this->pendingRestore = [];
	}

	/**
	 * Exposes raw tracked snapshot for pure unit tests.
	 * @return list<array{x: int, y: int, z: int, stateId: int}>
	 */
	public function getOriginalsSnapshot() : array{
		return array_values($this->originals);
	}
}
