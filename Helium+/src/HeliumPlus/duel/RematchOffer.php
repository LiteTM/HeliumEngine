<?php
declare(strict_types=1);

namespace HeliumPlus\duel;

final readonly class RematchOffer{
	public function __construct(
		public string $playerAUuid,
		public string $playerAName,
		public string $playerBUuid,
		public string $playerBName,
		public string $kitId,
		public bool $ranked,
		public int $expiresAt,
	){
	}

	public function isExpired(int $now) : bool{
		return $now > $this->expiresAt;
	}

	public function getOpponentUuid(string $uuid) : ?string{
		$lower = strtolower($uuid);
		if($lower === strtolower($this->playerAUuid)){
			return $this->playerBUuid;
		}
		if($lower === strtolower($this->playerBUuid)){
			return $this->playerAUuid;
		}
		return null;
	}
}
