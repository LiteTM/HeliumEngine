<?php
declare(strict_types=1);

namespace HeliumPlus\combat;

use function array_shift;
use function count;
use function microtime;
use function round;
use function strtolower;

/**
 * Tracks approximate server-side combat telemetry (CPS, combo, attack attempts, successful hits, reach).
 * Never treats these approximate server-side statistics as definitive cheat proof.
 */
final class CombatTracker{
	/** @var array<string, list<float>> uuid => list of click timestamps (seconds) */
	private array $clicks = [];
	/** @var array<string, int> uuid => current combo count */
	private array $combos = [];
	/** @var array<string, int> uuid => best combo in current match */
	private array $bestCombos = [];
	/** @var array<string, float> uuid => last hit timestamp (seconds) */
	private array $lastHitAt = [];
	/** @var array<string, int> uuid => attack attempts (current match) */
	private array $attackAttempts = [];
	/** @var array<string, int> uuid => successful hits (current match) */
	private array $successfulHits = [];
	/** @var array<string, float> uuid => sum of hit distances */
	private array $reachSum = [];
	/** @var array<string, float> uuid => max approximate hit distance */
	private array $reachMax = [];
	/** @var array<string, string> victimUuid => attackerUuid */
	private array $lastAttacker = [];
	/** @var array<string, float> victimUuid => combat tag expiry (unix seconds) */
	private array $combatTagUntil = [];
	/** @var array<string, float> victimUuid => last damage received timestamp */
	private array $lastDamagedAt = [];

	public function __construct(
		private readonly int $cpsWindowMs = 1000,
		private readonly int $comboResetMs = 3500,
	){
	}

	public function recordClick(string $uuid, ?float $now = null) : void{
		$key = strtolower($uuid);
		$ts = $now ?? microtime(true);
		$this->clicks[$key][] = $ts;
		$this->pruneClicks($key, $ts);
	}

	public function getCps(string $uuid, ?float $now = null) : int{
		$key = strtolower($uuid);
		$ts = $now ?? microtime(true);
		$this->pruneClicks($key, $ts);
		return count($this->clicks[$key] ?? []);
	}

	private function pruneClicks(string $key, float $now) : void{
		$window = $this->cpsWindowMs / 1000.0;
		$cutoff = $now - $window;
		while(!empty($this->clicks[$key]) && $this->clicks[$key][0] < $cutoff){
			array_shift($this->clicks[$key]);
		}
	}

	public function recordAttackAttempt(string $attackerUuid) : void{
		$key = strtolower($attackerUuid);
		$this->attackAttempts[$key] = ($this->attackAttempts[$key] ?? 0) + 1;
	}

	public function recordSuccessfulHit(string $attackerUuid, string $victimUuid, float $distance, ?float $now = null) : void{
		$att = strtolower($attackerUuid);
		$vic = strtolower($victimUuid);
		$ts = $now ?? microtime(true);

		$this->successfulHits[$att] = ($this->successfulHits[$att] ?? 0) + 1;
		// Ensure attempts are always >= successful hits even if called directly.
		if(($this->attackAttempts[$att] ?? 0) < $this->successfulHits[$att]){
			$this->attackAttempts[$att] = $this->successfulHits[$att];
		}

		$this->reachSum[$att] = ($this->reachSum[$att] ?? 0.0) + $distance;
		if($distance > ($this->reachMax[$att] ?? 0.0)){
			$this->reachMax[$att] = $distance;
		}

		$resetSec = $this->comboResetMs / 1000.0;
		if(isset($this->lastHitAt[$att]) && ($ts - $this->lastHitAt[$att]) <= $resetSec){
			$this->combos[$att] = ($this->combos[$att] ?? 0) + 1;
		}else{
			$this->combos[$att] = 1;
		}
		$this->lastHitAt[$att] = $ts;

		if($this->combos[$att] > ($this->bestCombos[$att] ?? 0)){
			$this->bestCombos[$att] = $this->combos[$att];
		}

		// Reset victim's combo on taking a hit.
		$this->combos[$vic] = 0;
		$this->lastAttacker[$vic] = $att;
		$this->lastDamagedAt[$vic] = $ts;
	}

	public function getCombo(string $uuid, ?float $now = null) : int{
		$key = strtolower($uuid);
		$ts = $now ?? microtime(true);
		$resetSec = $this->comboResetMs / 1000.0;
		if(isset($this->lastHitAt[$key]) && ($ts - $this->lastHitAt[$key]) > $resetSec){
			$this->combos[$key] = 0;
		}
		return $this->combos[$key] ?? 0;
	}

	public function getBestCombo(string $uuid) : int{
		return $this->bestCombos[strtolower($uuid)] ?? 0;
	}

	public function getHits(string $uuid) : int{
		return $this->successfulHits[strtolower($uuid)] ?? 0;
	}

	public function getAttempts(string $uuid) : int{
		return $this->attackAttempts[strtolower($uuid)] ?? 0;
	}

	public function getAccuracy(string $uuid) : float{
		$key = strtolower($uuid);
		$attempts = $this->attackAttempts[$key] ?? 0;
		if($attempts <= 0){
			return 0.0;
		}
		$hits = $this->successfulHits[$key] ?? 0;
		return round(min(100.0, ($hits / $attempts) * 100.0), 1);
	}

	public function getAverageReach(string $uuid) : float{
		$key = strtolower($uuid);
		$hits = $this->successfulHits[$key] ?? 0;
		if($hits <= 0){
			return 0.0;
		}
		return round(($this->reachSum[$key] ?? 0.0) / $hits, 2);
	}

	public function getMaxReach(string $uuid) : float{
		return round($this->reachMax[strtolower($uuid)] ?? 0.0, 2);
	}

	public function getLastAttacker(string $victimUuid, float $maxAgeSeconds = 15.0, ?float $now = null) : ?string{
		$key = strtolower($victimUuid);
		if(!isset($this->lastAttacker[$key], $this->lastDamagedAt[$key])){
			return null;
		}
		$ts = $now ?? microtime(true);
		if(($ts - $this->lastDamagedAt[$key]) > $maxAgeSeconds){
			return null;
		}
		return $this->lastAttacker[$key];
	}

	public function setCombatTag(string $uuid, int $seconds, ?float $now = null) : void{
		$ts = $now ?? microtime(true);
		$this->combatTagUntil[strtolower($uuid)] = $ts + $seconds;
	}

	public function isCombatTagged(string $uuid, ?float $now = null) : bool{
		$key = strtolower($uuid);
		if(!isset($this->combatTagUntil[$key])){
			return false;
		}
		return ($now ?? microtime(true)) < $this->combatTagUntil[$key];
	}

	public function getRemainingCombatTag(string $uuid, ?float $now = null) : int{
		$key = strtolower($uuid);
		if(!isset($this->combatTagUntil[$key])){
			return 0;
		}
		$rem = $this->combatTagUntil[$key] - ($now ?? microtime(true));
		return $rem > 0 ? (int) ceil($rem) : 0;
	}

	public function clearCombatTag(string $uuid) : void{
		unset($this->combatTagUntil[strtolower($uuid)], $this->lastAttacker[strtolower($uuid)], $this->lastDamagedAt[strtolower($uuid)]);
	}

	public function resetMatchStats(string $uuid) : void{
		$key = strtolower($uuid);
		$this->combos[$key] = 0;
		$this->bestCombos[$key] = 0;
		$this->attackAttempts[$key] = 0;
		$this->successfulHits[$key] = 0;
		$this->reachSum[$key] = 0.0;
		$this->reachMax[$key] = 0.0;
		unset($this->lastHitAt[$key], $this->lastAttacker[$key], $this->lastDamagedAt[$key]);
	}

	public function removePlayer(string $uuid) : void{
		$key = strtolower($uuid);
		$this->resetMatchStats($key);
		unset($this->clicks[$key], $this->combatTagUntil[$key]);
	}
}
