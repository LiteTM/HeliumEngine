<?php
declare(strict_types=1);

namespace HeliumPlus\ranking;

use HeliumPlus\config\ConfigManager;
use HeliumPlus\data\PlayerData;
use function array_shift;
use function count;
use function is_array;
use function max;
use function usort;

final class RankingManager{
	private EloCalculator $calculator;
	/** @var list<RankDivision> sorted ascending by minElo */
	private array $divisions = [];
	/** @var array<string, true> guards against duplicate ELO awards for the same matchId */
	private array $awardedMatches = [];
	/** @var list<string> FIFO eviction list to bound memory */
	private array $awardedOrder = [];
	private const MAX_TRACKED_MATCH_IDS = 1000;

	public function __construct(
		private readonly ConfigManager $configManager,
	){
		$this->reload();
	}

	public function reload() : void{
		$ranks = $this->configManager->getRanks();
		$kFactor = is_array($ranks["k-factor"] ?? null) ? $ranks["k-factor"] : [];
		$this->calculator = new EloCalculator(
			startingElo: (int) ($ranks["starting-elo"] ?? 1000),
			minElo: (int) ($ranks["min-elo"] ?? 100),
			maxElo: (int) ($ranks["max-elo"] ?? 3500),
			defaultKFactor: (int) ($kFactor["default"] ?? 32),
			placementKFactor: (int) ($kFactor["placement"] ?? 48),
			highEloThreshold: (int) ($kFactor["high-elo-threshold"] ?? 1800),
			highEloKFactor: (int) ($kFactor["high-elo"] ?? 20),
			placementMatches: (int) ($ranks["placement-matches"] ?? 5),
			minChange: (int) ($ranks["min-elo-change"] ?? 1),
			maxChange: (int) ($ranks["max-elo-change"] ?? 64),
			globalMode: (string) ($ranks["global-elo-mode"] ?? "average_played"),
		);

		$this->divisions = [];
		if(is_array($ranks["divisions"] ?? null)){
			foreach($ranks["divisions"] as $div){
				if(is_array($div) && isset($div["id"], $div["name"], $div["min-elo"])){
					$this->divisions[] = new RankDivision(
						id: (string) $div["id"],
						name: (string) $div["name"],
						minElo: (int) $div["min-elo"],
						color: (string) ($div["color"] ?? "§7"),
					);
				}
			}
		}
		if(empty($this->divisions)){
			$this->divisions = [
				new RankDivision("iron", "Iron", 0, "§8"),
				new RankDivision("bronze", "Bronze", 900, "§7"),
				new RankDivision("silver", "Silver", 1050, "§7"),
				new RankDivision("gold", "Gold", 1200, "§f"),
				new RankDivision("platinum", "Platinum", 1350, "§f"),
				new RankDivision("diamond", "Diamond", 1550, "§l§f"),
				new RankDivision("master", "Master", 1800, "§l§f"),
				new RankDivision("helium", "Helium", 2100, "§l§f"),
			];
		}
		usort($this->divisions, static fn(RankDivision $a, RankDivision $b) : int => $a->minElo <=> $b->minElo);
	}

	public function getCalculator() : EloCalculator{
		return $this->calculator;
	}

	public function getStartingElo() : int{
		return $this->calculator->getStartingElo();
	}

	/**
	 * @return list<RankDivision>
	 */
	public function getDivisions() : array{
		return $this->divisions;
	}

	public function getDivisionForElo(int $elo) : RankDivision{
		$selected = $this->divisions[0];
		foreach($this->divisions as $division){
			if($elo >= $division->minElo){
				$selected = $division;
			}else{
				break;
			}
		}
		return $selected;
	}

	public function hasAwardedMatch(string $matchId) : bool{
		return isset($this->awardedMatches[$matchId]);
	}

	/**
	 * Atomically awards ELO and updates kit + global ratings once per match ID.
	 * @param list<string> $allKitIds
	 * @return array{winner_elo: int, loser_elo: int, winner_delta: int, loser_delta: int, winner_division: RankDivision, loser_division: RankDivision}|null
	 */
	public function applyRankedResult(string $matchId, PlayerData $winner, PlayerData $loser, string $kitId, array $allKitIds = []) : ?array{
		if(isset($this->awardedMatches[$matchId])){
			return null;
		}
		$this->markAwarded($matchId);

		$starting = $this->calculator->getStartingElo();
		$winStats = $winner->getKitStats($kitId, $starting);
		$loseStats = $loser->getKitStats($kitId, $starting);

		$result = $this->calculator->calculate(
			$winStats->elo,
			$loseStats->elo,
			$winStats->placementMatchesPlayed,
			$loseStats->placementMatchesPlayed
		);

		$winStats->elo = $result["winner_elo"];
		$winStats->seasonalElo = $result["winner_elo"];
		$winStats->peakElo = max($winStats->peakElo, $result["winner_elo"]);
		$winStats->placementMatchesPlayed++;

		$loseStats->elo = $result["loser_elo"];
		$loseStats->seasonalElo = $result["loser_elo"];
		$loseStats->placementMatchesPlayed++;

		$winner->globalElo = $this->calculator->computeGlobalElo($winner, $allKitIds);
		$loser->globalElo = $this->calculator->computeGlobalElo($loser, $allKitIds);

		$winner->markDirty();
		$loser->markDirty();

		return [
			"winner_elo" => $result["winner_elo"],
			"loser_elo" => $result["loser_elo"],
			"winner_delta" => $result["winner_delta"],
			"loser_delta" => $result["loser_delta"],
			"winner_division" => $this->getDivisionForElo($result["winner_elo"]),
			"loser_division" => $this->getDivisionForElo($result["loser_elo"]),
		];
	}

	public function setPlayerElo(PlayerData $data, string $kitId, int $newElo, array $allKitIds = []) : void{
		$ranks = $this->configManager->getRanks();
		$min = (int) ($ranks["min-elo"] ?? 100);
		$max = (int) ($ranks["max-elo"] ?? 3500);
		$clamped = max($min, min($max, $newElo));

		$kit = $data->getKitStats($kitId, $this->calculator->getStartingElo());
		$kit->elo = $clamped;
		$kit->seasonalElo = $clamped;
		if($clamped > $kit->peakElo){
			$kit->peakElo = $clamped;
		}
		$data->globalElo = $this->calculator->computeGlobalElo($data, $allKitIds);
		$data->markDirty();
	}

	private function markAwarded(string $matchId) : void{
		$this->awardedMatches[$matchId] = true;
		$this->awardedOrder[] = $matchId;
		while(count($this->awardedOrder) > self::MAX_TRACKED_MATCH_IDS){
			$oldest = array_shift($this->awardedOrder);
			if($oldest !== null){
				unset($this->awardedMatches[$oldest]);
			}
		}
	}
}
