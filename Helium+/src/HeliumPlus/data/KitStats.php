<?php
declare(strict_types=1);

namespace HeliumPlus\data;

use function is_int;
use function is_numeric;
use function max;

final class KitStats{
	public function __construct(
		public int $elo = 1000,
		public int $peakElo = 1000,
		public int $rankedWins = 0,
		public int $rankedLosses = 0,
		public int $unrankedWins = 0,
		public int $unrankedLosses = 0,
		public int $kills = 0,
		public int $deaths = 0,
		public int $currentStreak = 0,
		public int $bestStreak = 0,
		public int $placementMatchesPlayed = 0,
		public int $seasonalElo = 1000,
		public int $seasonalWins = 0,
		public int $seasonalLosses = 0,
	){
	}

	public function getTotalWins() : int{
		return $this->rankedWins + $this->unrankedWins;
	}

	public function getTotalLosses() : int{
		return $this->rankedLosses + $this->unrankedLosses;
	}

	public function getTotalMatches() : int{
		return $this->getTotalWins() + $this->getTotalLosses();
	}

	public function getRankedMatches() : int{
		return $this->rankedWins + $this->rankedLosses;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data, int $startingElo = 1000) : self{
		$int = static fn(string $key, int $default) : int => isset($data[$key]) && (is_int($data[$key]) || is_numeric($data[$key])) ? (int) $data[$key] : $default;
		$elo = max(0, $int("elo", $startingElo));
		return new self(
			elo: $elo,
			peakElo: max($elo, $int("peak_elo", $elo)),
			rankedWins: max(0, $int("ranked_wins", 0)),
			rankedLosses: max(0, $int("ranked_losses", 0)),
			unrankedWins: max(0, $int("unranked_wins", 0)),
			unrankedLosses: max(0, $int("unranked_losses", 0)),
			kills: max(0, $int("kills", 0)),
			deaths: max(0, $int("deaths", 0)),
			currentStreak: max(0, $int("current_streak", 0)),
			bestStreak: max(0, $int("best_streak", 0)),
			placementMatchesPlayed: max(0, $int("placement_matches", 0)),
			seasonalElo: max(0, $int("seasonal_elo", $startingElo)),
			seasonalWins: max(0, $int("seasonal_wins", 0)),
			seasonalLosses: max(0, $int("seasonal_losses", 0)),
		);
	}

	/**
	 * @return array<string, int>
	 */
	public function toArray() : array{
		return [
			"elo" => $this->elo,
			"peak_elo" => $this->peakElo,
			"ranked_wins" => $this->rankedWins,
			"ranked_losses" => $this->rankedLosses,
			"unranked_wins" => $this->unrankedWins,
			"unranked_losses" => $this->unrankedLosses,
			"kills" => $this->kills,
			"deaths" => $this->deaths,
			"current_streak" => $this->currentStreak,
			"best_streak" => $this->bestStreak,
			"placement_matches" => $this->placementMatchesPlayed,
			"seasonal_elo" => $this->seasonalElo,
			"seasonal_wins" => $this->seasonalWins,
			"seasonal_losses" => $this->seasonalLosses,
		];
	}
}
