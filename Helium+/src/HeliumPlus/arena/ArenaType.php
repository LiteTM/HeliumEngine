<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

enum ArenaType : string{
	case DUEL = "duel";
	case FFA = "ffa";
	case SUMO = "sumo";
	case BRIDGE = "bridge";

	public function getDisplayName() : string{
		return match ($this) {
			self::DUEL => "Duel",
			self::FFA => "FFA",
			self::SUMO => "Sumo",
			self::BRIDGE => "Bridge",
		};
	}

	public static function fromString(string $value) : self{
		return match (strtolower(trim($value))) {
			"ffa" => self::FFA,
			"sumo" => self::SUMO,
			"bridge" => self::BRIDGE,
			default => self::DUEL,
		};
	}
}
