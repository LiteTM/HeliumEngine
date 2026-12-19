<?php
declare(strict_types=1);

namespace HeliumPlus\matchmaking;

use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use function abs;
use function count;
use function strtolower;
use function time;

final class MatchmakingManager{
	/** @var array<string, array<string, QueueEntry>> queueKey => (uuid => QueueEntry) */
	private array $queues = [];
	/** @var array<string, string> uuid => queueKey */
	private array $playerQueue = [];

	public function __construct(
		private readonly SessionManager $sessionManager,
		private int $initialEloRange = 100,
		private int $expansionStep = 50,
		private int $expansionIntervalSeconds = 5,
		private int $maxEloRange = 1000,
		private bool $unrankedIgnoreElo = true,
	){
	}

	public function updateSettings(int $initialRange, int $step, int $intervalSeconds, int $maxRange, bool $unrankedIgnoreElo) : void{
		$this->initialEloRange = $initialRange;
		$this->expansionStep = $step;
		$this->expansionIntervalSeconds = $intervalSeconds;
		$this->maxEloRange = $maxRange;
		$this->unrankedIgnoreElo = $unrankedIgnoreElo;
	}

	public static function makeQueueKey(string $kitId, bool $ranked) : string{
		return strtolower($kitId) . ":" . ($ranked ? "ranked" : "unranked");
	}

	public function isQueued(string $uuid) : bool{
		return isset($this->playerQueue[strtolower($uuid)]);
	}

	public function getEntry(string $uuid) : ?QueueEntry{
		$key = strtolower($uuid);
		if(!isset($this->playerQueue[$key])){
			return null;
		}
		$queueKey = $this->playerQueue[$key];
		return $this->queues[$queueKey][$key] ?? null;
	}

	public function enqueue(
		string $uuid,
		string $playerName,
		string $kitId,
		bool $ranked,
		int $elo,
		?string $partyId = null,
		int $partySize = 1,
		?int $now = null,
	) : bool{
		$uuidKey = strtolower($uuid);
		if(isset($this->playerQueue[$uuidKey])){
			return false;
		}
		$session = $this->sessionManager->get($uuidKey);
		if($session === null || !$this->sessionManager->canTransition($session, SessionState::QUEUED)){
			return false;
		}

		$normalizedKit = strtolower($kitId);
		$queueKey = self::makeQueueKey($normalizedKit, $ranked);
		$entry = new QueueEntry(
			uuid: $uuidKey,
			playerName: $playerName,
			kitId: $normalizedKit,
			ranked: $ranked,
			elo: $elo,
			joinedAt: $now ?? time(),
			partyId: $partyId,
			partySize: $partySize,
		);
		$this->queues[$queueKey][$uuidKey] = $entry;
		$this->playerQueue[$uuidKey] = $queueKey;
		$session->setQueueKey($queueKey);
		$session->setLastQueueKitId($normalizedKit);
		$session->setLastQueueRanked($ranked);
		$this->sessionManager->transition($session, SessionState::QUEUED);
		return true;
	}

	public function dequeue(string $uuid, bool $transitionToLobby = true) : ?QueueEntry{
		$uuidKey = strtolower($uuid);
		if(!isset($this->playerQueue[$uuidKey])){
			return null;
		}
		$queueKey = $this->playerQueue[$uuidKey];
		$entry = $this->queues[$queueKey][$uuidKey] ?? null;
		unset($this->playerQueue[$uuidKey], $this->queues[$queueKey][$uuidKey]);
		if(empty($this->queues[$queueKey])){
			unset($this->queues[$queueKey]);
		}
		$session = $this->sessionManager->get($uuidKey);
		if($session !== null){
			$session->setQueueKey(null);
			if($transitionToLobby && $session->getState() === SessionState::QUEUED){
				$this->sessionManager->transition($session, SessionState::LOBBY);
			}
		}
		return $entry;
	}

	public function getQueueSize(string $kitId, bool $ranked) : int{
		$queueKey = self::makeQueueKey($kitId, $ranked);
		return count($this->queues[$queueKey] ?? []);
	}

	public function getTotalQueued() : int{
		return count($this->playerQueue);
	}

	/**
	 * Attempts to find compatible pairs across all queues using expanding ELO range.
	 * Does NOT dequeue automatically if arena allocation fails — caller calls confirmPair().
	 * @return list<array{0: QueueEntry, 1: QueueEntry}>
	 */
	public function findMatches(?int $now = null) : array{
		$current = $now ?? time();
		$pairs = [];
		$reserved = [];

		foreach($this->queues as $entries){
			$list = array_values($entries);
			$count = count($list);
			for($i = 0; $i < $count; $i++){
				$a = $list[$i];
				if(isset($reserved[$a->uuid])){
					continue;
				}
				$bestPartner = null;
				$bestDiff = PHP_INT_MAX;
				$rangeA = $a->getAllowedEloRange($current, $this->initialEloRange, $this->expansionStep, $this->expansionIntervalSeconds, $this->maxEloRange);

				for($j = $i + 1; $j < $count; $j++){
					$b = $list[$j];
					if(isset($reserved[$b->uuid])){
						continue;
					}
					if($a->partyId !== null && $a->partyId === $b->partyId){
						continue;
					}
					if($a->partySize !== $b->partySize){
						continue;
					}
					$diff = abs($a->elo - $b->elo);
					$eloOk = true;
					if($a->ranked || !$this->unrankedIgnoreElo){
						$rangeB = $b->getAllowedEloRange($current, $this->initialEloRange, $this->expansionStep, $this->expansionIntervalSeconds, $this->maxEloRange);
						$allowed = $rangeA > $rangeB ? $rangeA : $rangeB;
						$eloOk = $diff <= $allowed;
					}
					if($eloOk && $diff < $bestDiff){
						$bestDiff = $diff;
						$bestPartner = $b;
					}
				}

				if($bestPartner !== null){
					$reserved[$a->uuid] = true;
					$reserved[$bestPartner->uuid] = true;
					$pairs[] = [$a, $bestPartner];
				}
			}
		}

		return $pairs;
	}

	/**
	 * Removes matched entries from queues without reverting session to LOBBY.
	 */
	public function consumePair(QueueEntry $a, QueueEntry $b) : void{
		$this->dequeue($a->uuid, false);
		$this->dequeue($b->uuid, false);
	}

	public function clearAll() : void{
		foreach(array_keys($this->playerQueue) as $uuid){
			$this->dequeue($uuid, true);
		}
		$this->queues = [];
		$this->playerQueue = [];
	}

	public function getInitialEloRange() : int{ return $this->initialEloRange; }
	public function getExpansionStep() : int{ return $this->expansionStep; }
	public function getExpansionIntervalSeconds() : int{ return $this->expansionIntervalSeconds; }
	public function getMaxEloRange() : int{ return $this->maxEloRange; }
}
