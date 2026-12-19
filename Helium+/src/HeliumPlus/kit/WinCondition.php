<?php
declare(strict_types=1);

namespace HeliumPlus\kit;

enum WinCondition : string{
	case ELIMINATION = "elimination";
	case BOXING_HITS = "boxing_hits";
	case BRIDGE_SCORE = "bridge_score";
	case SUMO_OUT = "sumo_out";

	public static function fromString(string $value) : self{
		return match (strtolower(trim($value))) {
			"boxing_hits", "boxing" => self::BOXING_HITS,
			"bridge_score", "bridge" => self::BRIDGE_SCORE,
			"sumo_out", "sumo" => self::SUMO_OUT,
			default => self::ELIMINATION,
		};
	}
}
