<?php
declare(strict_types=1);

namespace HeliumPlus\duel;

final readonly class DuelRequest{
	public function __construct(
		public string $senderUuid,
		public string $senderName,
		public string $targetUuid,
		public string $targetName,
		public string $kitId,
		public bool $ranked,
		public int $expiresAt,
	){
	}

	public function isExpired(int $now) : bool{
		return $now > $this->expiresAt;
	}
}
