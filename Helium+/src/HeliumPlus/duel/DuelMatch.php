<?php
declare(strict_types=1);

namespace HeliumPlus\duel;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\BlockChangeTracker;
use HeliumPlus\kit\Kit;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function strtolower;
use function time;

/**
 * Pure match state container storing player UUIDs (never stale Player instances).
 */
final class DuelMatch{
	private MatchState $state = MatchState::WAITING;
	/** @var array<string, string> uuid => cached playerName */
	private array $participants = [];
	/** @var array<string, int> uuid => teamIndex (0 or 1 for team duels; unique index for party FFA) */
	private array $teams = [];
	/** @var array<string, true> uuid => alive flag */
	private array $alive = [];
	/** @var array<string, true> uuid => spectator flag */
	private array $spectators = [];
	/** @var array<string, int> disconnected uuid => forfeit deadline unix timestamp */
	private array $disconnectedDeadlines = [];
	/** @var array<string, int> uuid => boxing hit count */
	private array $boxingHits = [];
	/** @var array<int, int> teamIndex => bridge score */
	private array $teamScores = [0 => 0, 1 => 0];
	/** @var BlockChangeTracker */
	public readonly BlockChangeTracker $blockTracker;

	public int $countdownRemaining;
	public int $durationSeconds;
	public int $endingRemaining;
	public int $cleanupRemaining;
	public int $startedAt = 0;
	public int $endedAt = 0;
	public ?int $winningTeam = null;
	public ?string $winnerUuid = null;
	public bool $isDraw = false;
	public bool $resultFinalized = false;
	public int $lastCountdownSent = -1;
	/** @var array<string, array{old: int, new: int, delta: int, division: string}> */
	public array $eloSummary = [];
	/** @var array<string, int> playerUuid => bridge respawn grace tick/timestamp */
	public array $respawnCooldowns = [];

	/**
	 * @param array<string, string> $teamA uuid => name
	 * @param array<string, string> $teamB uuid => name
	 */
	public function __construct(
		public readonly string $id,
		public readonly Kit $kit,
		public readonly Arena $arena,
		public readonly bool $ranked,
		public readonly bool $isPrivate,
		public readonly bool $isPartyFfa,
		array $teamA,
		array $teamB,
		int $countdownSeconds = 5,
		int $endingSeconds = 4,
		int $cleanupSeconds = 1,
	){
		$this->blockTracker = new BlockChangeTracker();
		$this->countdownRemaining = $countdownSeconds;
		$this->durationSeconds = $kit->durationSeconds;
		$this->endingRemaining = $endingSeconds;
		$this->cleanupRemaining = $cleanupSeconds;

		if($isPartyFfa){
			$idx = 0;
			foreach($teamA + $teamB as $uuid => $name){
				$key = strtolower($uuid);
				$this->participants[$key] = $name;
				$this->teams[$key] = $idx++;
				$this->alive[$key] = true;
				$this->boxingHits[$key] = 0;
			}
		}else{
			foreach($teamA as $uuid => $name){
				$key = strtolower($uuid);
				$this->participants[$key] = $name;
				$this->teams[$key] = 0;
				$this->alive[$key] = true;
				$this->boxingHits[$key] = 0;
			}
			foreach($teamB as $uuid => $name){
				$key = strtolower($uuid);
				$this->participants[$key] = $name;
				$this->teams[$key] = 1;
				$this->alive[$key] = true;
				$this->boxingHits[$key] = 0;
			}
		}
	}

	public function getState() : MatchState{
		return $this->state;
	}

	public function transitionTo(MatchState $next) : bool{
		if(!$this->state->canTransitionTo($next)){
			return false;
		}
		$this->state = $next;
		if($next === MatchState::PLAYING){
			$this->startedAt = time();
		}elseif($next === MatchState::ENDING){
			$this->endedAt = time();
		}
		return true;
	}

	/**
	 * @return array<string, string>
	 */
	public function getParticipants() : array{
		return $this->participants;
	}

	/**
	 * @return list<string>
	 */
	public function getParticipantUuids() : array{
		return array_keys($this->participants);
	}

	public function hasParticipant(string $uuid) : bool{
		return isset($this->participants[strtolower($uuid)]);
	}

	public function getParticipantName(string $uuid) : string{
		return $this->participants[strtolower($uuid)] ?? "Unknown";
	}

	public function getFirstParticipantName() : string{
		$first = array_values($this->participants)[0] ?? "Unknown";
		return $first;
	}

	public function getTeam(string $uuid) : int{
		return $this->teams[strtolower($uuid)] ?? -1;
	}

	public function areTeammates(string $uuidA, string $uuidB) : bool{
		$tA = $this->getTeam($uuidA);
		$tB = $this->getTeam($uuidB);
		return $tA !== -1 && $tA === $tB;
	}

	public function isOneVsOne() : bool{
		return !$this->isPartyFfa && count($this->participants) === 2;
	}

	public function getOpponentUuid(string $uuid) : ?string{
		$key = strtolower($uuid);
		if(!isset($this->participants[$key])){
			return null;
		}
		$myTeam = $this->teams[$key];
		foreach($this->participants as $otherUuid => $_){
			if($otherUuid !== $key && $this->teams[$otherUuid] !== $myTeam){
				return $otherUuid;
			}
		}
		return null;
	}

	public function getOpponentName(string $uuid) : string{
		$opp = $this->getOpponentUuid($uuid);
		return $opp !== null ? $this->getParticipantName($opp) : "Opponent";
	}

	public function isAlive(string $uuid) : bool{
		return isset($this->alive[strtolower($uuid)]);
	}

	public function eliminate(string $uuid) : void{
		unset($this->alive[strtolower($uuid)]);
	}

	public function respawnPlayer(string $uuid) : void{
		$key = strtolower($uuid);
		if(isset($this->participants[$key])){
			$this->alive[$key] = true;
		}
	}

	/**
	 * @return list<int>
	 */
	public function getAliveTeams() : array{
		$teams = [];
		foreach(array_keys($this->alive) as $uuid){
			$team = $this->teams[$uuid] ?? -1;
			if($team !== -1 && !in_array($team, $teams, true)){
				$teams[] = $team;
			}
		}
		return $teams;
	}

	/**
	 * @return list<string>
	 */
	public function getTeamMembers(int $teamIndex) : array{
		$members = [];
		foreach($this->teams as $uuid => $t){
			if($t === $teamIndex){
				$members[] = $uuid;
			}
		}
		return $members;
	}

	public function addBoxingHit(string $attackerUuid) : int{
		$key = strtolower($attackerUuid);
		$this->boxingHits[$key] = ($this->boxingHits[$key] ?? 0) + 1;
		return $this->boxingHits[$key];
	}

	public function getBoxingHits(string $uuid) : int{
		return $this->boxingHits[strtolower($uuid)] ?? 0;
	}

	public function addScore(int $teamIndex) : int{
		$this->teamScores[$teamIndex] = ($this->teamScores[$teamIndex] ?? 0) + 1;
		return $this->teamScores[$teamIndex];
	}

	public function getScore(int $teamIndex) : int{
		return $this->teamScores[$teamIndex] ?? 0;
	}

	public function addSpectator(string $uuid) : void{
		$this->spectators[strtolower($uuid)] = true;
	}

	public function removeSpectator(string $uuid) : void{
		unset($this->spectators[strtolower($uuid)]);
	}

	public function hasSpectator(string $uuid) : bool{
		return isset($this->spectators[strtolower($uuid)]);
	}

	/**
	 * @return list<string>
	 */
	public function getSpectators() : array{
		return array_keys($this->spectators);
	}

	public function markDisconnected(string $uuid, int $deadlineTimestamp) : void{
		$this->disconnectedDeadlines[strtolower($uuid)] = $deadlineTimestamp;
	}

	public function markReconnected(string $uuid) : void{
		unset($this->disconnectedDeadlines[strtolower($uuid)]);
	}

	public function isDisconnected(string $uuid) : bool{
		return isset($this->disconnectedDeadlines[strtolower($uuid)]);
	}

	/**
	 * @return array<string, int>
	 */
	public function getDisconnectedDeadlines() : array{
		return $this->disconnectedDeadlines;
	}

	public function getElapsedSeconds(?int $now = null) : int{
		if($this->startedAt <= 0){
			return 0;
		}
		$end = $this->endedAt > 0 ? $this->endedAt : ($now ?? time());
		return $end > $this->startedAt ? ($end - $this->startedAt) : 0;
	}

	public function getRemainingSeconds(?int $now = null) : int{
		$rem = $this->durationSeconds - $this->getElapsedSeconds($now);
		return $rem > 0 ? $rem : 0;
	}
}
