<?php
declare(strict_types=1);

namespace HeliumPlus\ranking;

use HeliumPlus\data\PlayerData;
use function count;
use function max;
use function min;
use function pow;
use function round;

final class EloCalculator{
	public function __construct(
		private readonly int $startingElo = 1000,
		private readonly int $minElo = 100,
		private readonly int $maxElo = 3500,
		private readonly int $defaultKFactor = 32,
		private readonly int $placementKFactor = 48,
		private readonly int $highEloThreshold = 1800,
		private readonly int $highEloKFactor = 20,
		private readonly int $placementMatches = 5,
		private readonly int $minChange = 1,
		private readonly int $maxChange = 64,
		private readonly string $globalMode = "average_played",
	){
	}

	public function getStartingElo() : int{
		return $this->startingElo;
	}

	public function getPlacementMatches() : int{
		return $this->placementMatches;
	}

	public function getKFactor(int $currentElo, int $placementPlayed) : int{
		if($placementPlayed < $this->placementMatches){
			return $this->placementKFactor;
		}
		if($currentElo >= $this->highEloThreshold){
			return $this->highEloKFactor;
		}
		return $this->defaultKFactor;
	}

	/**
	 * Calculates new ratings and deltas for a 1v1 match result.
	 * @return array{winner_elo: int, loser_elo: int, winner_delta: int, loser_delta: int}
	 */
	public function calculate(int $winnerElo, int $loserElo, int $winnerPlacements = 5, int $loserPlacements = 5) : array{
		$expectedWinner = 1.0 / (1.0 + pow(10.0, ($loserElo - $winnerElo) / 400.0));
		$expectedLoser = 1.0 - $expectedWinner;

		$kWinner = $this->getKFactor($winnerElo, $winnerPlacements);
		$kLoser = $this->getKFactor($loserElo, $loserPlacements);

		$rawWinDelta = (int) round($kWinner * (1.0 - $expectedWinner));
		$rawLoseDelta = (int) round($kLoser * (0.0 - $expectedLoser));

		$winnerDelta = max($this->minChange, min($this->maxChange, $rawWinDelta));
		$loserDelta = -max($this->minChange, min($this->maxChange, -$rawLoseDelta));

		$newWinnerElo = max($this->minElo, min($this->maxElo, $winnerElo + $winnerDelta));
		$newLoserElo = max($this->minElo, min($this->maxElo, $loserElo + $loserDelta));

		return [
			"winner_elo" => $newWinnerElo,
			"loser_elo" => $newLoserElo,
			"winner_delta" => $newWinnerElo - $winnerElo,
			"loser_delta" => $newLoserElo - $loserElo,
		];
	}

	/**
	 * @param list<string> $allKitIds
	 */
	public function computeGlobalElo(PlayerData $data, array $allKitIds = []) : int{
		$allStats = $data->getAllKitStats();
		$values = [];
		$peaks = [];
		if($this->globalMode === "average_all" && !empty($allKitIds)){
			foreach($allKitIds as $kitId){
				$stat = $data->getKitStats($kitId, $this->startingElo);
				$values[] = $stat->elo;
				$peaks[] = $stat->peakElo;
			}
		}else{
			foreach($allStats as $stat){
				if($stat->getRankedMatches() > 0){
					$values[] = $stat->elo;
					$peaks[] = $stat->peakElo;
				}
			}
		}

		if(empty($values)){
			return $this->startingElo;
		}
		$avg = array_sum($values) / count($values);
		if($this->globalMode === "peak_weighted"){
			$maxPeak = max($peaks);
			$avg = ($avg * 0.75) + ($maxPeak * 0.25);
		}
		return max($this->minElo, min($this->maxElo, (int) round($avg)));
	}
}
