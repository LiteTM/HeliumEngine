<?php
declare(strict_types=1);

namespace HeliumPlus\duel;

enum MatchState : string{
	case WAITING = "waiting";
	case STARTING = "starting";
	case PLAYING = "playing";
	case ENDING = "ending";
	case CLEANUP = "cleanup";
	case CLOSED = "closed";

	public function canTransitionTo(self $next) : bool{
		return match ($this) {
			self::WAITING => $next === self::STARTING || $next === self::ENDING || $next === self::CLEANUP || $next === self::CLOSED,
			self::STARTING => $next === self::PLAYING || $next === self::ENDING || $next === self::CLEANUP,
			self::PLAYING => $next === self::ENDING,
			self::ENDING => $next === self::CLEANUP,
			self::CLEANUP => $next === self::CLOSED,
			self::CLOSED => false,
		};
	}

	public function isCombatActive() : bool{
		return $this === self::PLAYING;
	}

	public function isFinished() : bool{
		return $this === self::ENDING || $this === self::CLEANUP || $this === self::CLOSED;
	}
}
