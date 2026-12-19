<?php
declare(strict_types=1);

namespace HeliumPlus\ranking;

final readonly class RankDivision{
	public function __construct(
		public string $id,
		public string $name,
		public int $minElo,
		public string $color = "§7",
	){
	}

	public function getFormattedName() : string{
		return $this->color . $this->name;
	}
}
