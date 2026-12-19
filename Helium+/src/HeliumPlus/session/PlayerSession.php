<?php
declare(strict_types=1);

namespace HeliumPlus\session;

final class PlayerSession{
	private SessionState $state = SessionState::LOBBY;
	private ?string $queueKey = null;
	private ?string $matchId = null;
	private ?string $ffaArenaId = null;
	private ?string $spectatingMatchId = null;
	private ?string $partyId = null;
	private ?string $lastMessagePartnerUuid = null;
	private int $lastDoubleJumpMs = 0;
	private int $lastPearlThrowMs = 0;
	private ?string $lastQueueKitId = null;
	private bool $lastQueueRanked = false;
	private int $lastQueueNoticeAt = 0;

	public function __construct(
		public readonly string $uuid,
		public string $playerName,
	){
	}

	public function getState() : SessionState{
		return $this->state;
	}

	public function setState(SessionState $state) : void{
		$this->state = $state;
	}

	public function getQueueKey() : ?string{ return $this->queueKey; }
	public function setQueueKey(?string $queueKey) : void{ $this->queueKey = $queueKey; }

	public function getMatchId() : ?string{ return $this->matchId; }
	public function setMatchId(?string $matchId) : void{ $this->matchId = $matchId; }

	public function getFfaArenaId() : ?string{ return $this->ffaArenaId; }
	public function setFfaArenaId(?string $ffaArenaId) : void{ $this->ffaArenaId = $ffaArenaId; }

	public function getSpectatingMatchId() : ?string{ return $this->spectatingMatchId; }
	public function setSpectatingMatchId(?string $matchId) : void{ $this->spectatingMatchId = $matchId; }

	public function getPartyId() : ?string{ return $this->partyId; }
	public function setPartyId(?string $partyId) : void{ $this->partyId = $partyId; }

	public function getLastMessagePartnerUuid() : ?string{ return $this->lastMessagePartnerUuid; }
	public function setLastMessagePartnerUuid(?string $uuid) : void{ $this->lastMessagePartnerUuid = $uuid; }

	public function getLastDoubleJumpMs() : int{ return $this->lastDoubleJumpMs; }
	public function setLastDoubleJumpMs(int $ms) : void{ $this->lastDoubleJumpMs = $ms; }

	public function getLastPearlThrowMs() : int{ return $this->lastPearlThrowMs; }
	public function setLastPearlThrowMs(int $ms) : void{ $this->lastPearlThrowMs = $ms; }

	public function getLastQueueKitId() : ?string{ return $this->lastQueueKitId; }
	public function setLastQueueKitId(?string $kitId) : void{ $this->lastQueueKitId = $kitId; }

	public function isLastQueueRanked() : bool{ return $this->lastQueueRanked; }
	public function setLastQueueRanked(bool $ranked) : void{ $this->lastQueueRanked = $ranked; }

	public function getLastQueueNoticeAt() : int{ return $this->lastQueueNoticeAt; }
	public function setLastQueueNoticeAt(int $timestamp) : void{ $this->lastQueueNoticeAt = $timestamp; }

	public function isInLobby() : bool{ return $this->state === SessionState::LOBBY; }
	public function isQueued() : bool{ return $this->state === SessionState::QUEUED; }
	public function isInDuel() : bool{ return $this->state === SessionState::DUEL; }
	public function isInFfa() : bool{ return $this->state === SessionState::FFA; }
	public function isSpectating() : bool{ return $this->state === SessionState::SPECTATING; }

	public function clearActivityBindings() : void{
		$this->queueKey = null;
		$this->matchId = null;
		$this->ffaArenaId = null;
		$this->spectatingMatchId = null;
	}
}
