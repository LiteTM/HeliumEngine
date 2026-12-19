<?php
declare(strict_types=1);

namespace HeliumPlus\session;

enum SessionState : string{
	case LOBBY = "lobby";
	case QUEUED = "queued";
	case DUEL = "duel";
	case FFA = "ffa";
	case SPECTATING = "spectating";

	public function getDisplayName() : string{
		return match ($this) {
			self::LOBBY => "Lobby",
			self::QUEUED => "Queued",
			self::DUEL => "Duel",
			self::FFA => "FFA",
			self::SPECTATING => "Spectating",
		};
	}
}
