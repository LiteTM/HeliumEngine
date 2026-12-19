<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

enum ArenaResetStrategy : string{
	case NONE = "none";
	case TRACKED_BLOCKS = "tracked_blocks";

	public static function fromString(string $value) : self{
		return match (strtolower(trim($value))) {
			"tracked_blocks", "tracked", "blocks" => self::TRACKED_BLOCKS,
			default => self::NONE,
		};
	}
}
