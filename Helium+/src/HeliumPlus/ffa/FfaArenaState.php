<?php
declare(strict_types=1);

namespace HeliumPlus\ffa;

use HeliumPlus\arena\BlockChangeTracker;
use function array_keys;
use function count;
use function strtolower;
use function time;

final class FfaArenaState{
	/** @var array<string, true> uuid => active flag */
	private array $players = [];
	/** @var array<string, int> uuid => spawn protection expiration timestamp */
	private array $spawnProtectionUntil = [];
	public readonly BlockChangeTracker $blockTracker;
	public int $lastCleanupAt = 0;

	public function __construct(
		public readonly string $arenaId,
	){
		$this->blockTracker = new BlockChangeTracker();
		$this->lastCleanupAt = time();
	}

	public function addPlayer(string $uuid, int $protectionSeconds, ?int $now = null) : void{
		$key = strtolower($uuid);
		$this->players[$key] = true;
		$this->grantSpawnProtection($key, $protectionSeconds, $now);
	}

	public function removePlayer(string $uuid) : void{
		$key = strtolower($uuid);
		unset($this->players[$key], $this->spawnProtectionUntil[$key]);
	}

	public function hasPlayer(string $uuid) : bool{
		return isset($this->players[strtolower($uuid)]);
	}

	/**
	 * @return list<string>
	 */
	public function getPlayers() : array{
		return array_keys($this->players);
	}

	public function getPlayerCount() : int{
		return count($this->players);
	}

	public function grantSpawnProtection(string $uuid, int $seconds, ?int $now = null) : void{
		if($seconds <= 0){
			unset($this->spawnProtectionUntil[strtolower($uuid)]);
			return;
		}
		$this->spawnProtectionUntil[strtolower($uuid)] = ($now ?? time()) + $seconds;
	}

	public function clearSpawnProtection(string $uuid) : void{
		unset($this->spawnProtectionUntil[strtolower($uuid)]);
	}

	public function hasSpawnProtection(string $uuid, ?int $now = null) : bool{
		$key = strtolower($uuid);
		if(!isset($this->spawnProtectionUntil[$key])){
			return false;
		}
		if(($now ?? time()) >= $this->spawnProtectionUntil[$key]){
			unset($this->spawnProtectionUntil[$key]);
			return false;
		}
		return true;
	}
}
