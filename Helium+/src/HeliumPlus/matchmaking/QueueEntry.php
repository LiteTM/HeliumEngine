<?php
declare(strict_types=1);

namespace HeliumPlus\matchmaking;

final class QueueEntry{
	public function __construct(
		public readonly string $uuid,
		public readonly string $playerName,
		public readonly string $kitId,
		public readonly bool $ranked,
		public readonly int $elo,
		public readonly int $joinedAt,
		public readonly ?string $partyId = null,
		public readonly int $partySize = 1,
	){
	}

	public function getQueueKey() : string{
		return MatchmakingManager::makeQueueKey($this->kitId, $this->ranked);
	}

	public function getWaitSeconds(int $now) : int{
		return $now > $this->joinedAt ? ($now - $this->joinedAt) : 0;
	}

	public function getAllowedEloRange(int $now, int $initialRange, int $step, int $intervalSeconds, int $maxRange) : int{
		if($intervalSeconds <= 0){
			return $maxRange;
		}
		$wait = $this->getWaitSeconds($now);
		$expansions = intdiv($wait, $intervalSeconds);
		$range = $initialRange + ($expansions * $step);
		return $range > $maxRange ? $maxRange : $range;
	}
}
