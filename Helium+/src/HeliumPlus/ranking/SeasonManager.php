<?php
declare(strict_types=1);

namespace HeliumPlus\ranking;

use HeliumPlus\config\ConfigManager;
use HeliumPlus\data\PlayerData;
use HeliumPlus\data\PlayerDataRepository;
use function date;
use function is_array;
use function max;
use function min;
use function round;

final class SeasonManager{
	private int $currentSeason;
	private string $startedAt;
	private float $softResetRatio;
	/** @var array<string, array{label: string, commands: list<string>}> */
	private array $rewards = [];

	public function __construct(
		private readonly ConfigManager $configManager,
		private readonly PlayerDataRepository $repository,
		private readonly int $startingElo,
	){
		$this->reload();
	}

	public function reload() : void{
		$ranks = $this->configManager->getRanks();
		$season = is_array($ranks["season"] ?? null) ? $ranks["season"] : [];
		$this->currentSeason = max(1, (int) ($season["current"] ?? 1));
		$this->startedAt = (string) ($season["started-at"] ?? date("Y-m-d"));
		$this->softResetRatio = max(0.0, min(1.0, (float) ($season["soft-reset-ratio"] ?? 0.5)));
		$this->rewards = [];
		if(is_array($season["rewards"] ?? null)){
			foreach($season["rewards"] as $divisionId => $reward){
				if(is_array($reward)){
					$cmds = [];
					if(is_array($reward["commands"] ?? null)){
						foreach($reward["commands"] as $c){
							if(is_string($c) && $c !== ""){
								$cmds[] = $c;
							}
						}
					}
					$this->rewards[strtolower((string) $divisionId)] = [
						"label" => (string) ($reward["label"] ?? ucfirst((string) $divisionId) . " Reward"),
						"commands" => $cmds,
					];
				}
			}
		}
	}

	public function getCurrentSeason() : int{
		return $this->currentSeason;
	}

	public function getStartedAt() : string{
		return $this->startedAt;
	}

	public function getSoftResetRatio() : float{
		return $this->softResetRatio;
	}

	/**
	 * @return array<string, array{label: string, commands: list<string>}>
	 */
	public function getRewards() : array{
		return $this->rewards;
	}

	/**
	 * Advances the season number and soft-resets seasonal stats for all players.
	 * Returns summary snapshot of top division rewards eligible before resetting.
	 * @return array{new_season: int, players_reset: int, rewards: list<array{uuid: string, name: string, division: string, reward_label: string, commands: list<string>}>}
	 */
	public function resetSeason(RankingManager $rankingManager) : array{
		$snapshots = $this->repository->loadAllSnapshots();
		$eligibleRewards = [];
		$newSeason = $this->currentSeason + 1;

		foreach($snapshots as $data){
			$division = $rankingManager->getDivisionForElo($data->globalElo);
			if(isset($this->rewards[$division->id])){
				$eligibleRewards[] = [
					"uuid" => $data->uuid,
					"name" => $data->name,
					"division" => $division->name,
					"reward_label" => $this->rewards[$division->id]["label"],
					"commands" => $this->rewards[$division->id]["commands"],
				];
			}
			$this->applySeasonResetToPlayer($data, $newSeason);
			$this->repository->save($data, true);
		}

		$this->currentSeason = $newSeason;
		$this->startedAt = date("Y-m-d");

		$ranks = $this->configManager->getRanks();
		if(!is_array($ranks["season"] ?? null)){
			$ranks["season"] = [];
		}
		$ranks["season"]["current"] = $this->currentSeason;
		$ranks["season"]["started-at"] = $this->startedAt;
		$this->configManager->saveYaml("ranks.yml", $ranks);

		return [
			"new_season" => $this->currentSeason,
			"players_reset" => count($snapshots),
			"rewards" => $eligibleRewards,
		];
	}

	public function syncPlayerSeason(PlayerData $data) : void{
		if($data->seasonNumber !== $this->currentSeason){
			$this->applySeasonResetToPlayer($data, $this->currentSeason);
		}
	}

	private function applySeasonResetToPlayer(PlayerData $data, int $newSeason) : void{
		$data->seasonNumber = $newSeason;
		$data->seasonalWins = 0;
		$data->seasonalLosses = 0;
		$data->seasonalKills = 0;
		$data->seasonalDeaths = 0;
		foreach($data->getAllKitStats() as $kitStats){
			$kitStats->seasonalElo = (int) round($this->startingElo + (($kitStats->elo - $this->startingElo) * $this->softResetRatio));
			$kitStats->elo = $kitStats->seasonalElo;
			$kitStats->seasonalWins = 0;
			$kitStats->seasonalLosses = 0;
			$kitStats->placementMatchesPlayed = 0;
		}
		$data->globalElo = (int) round($this->startingElo + (($data->globalElo - $this->startingElo) * $this->softResetRatio));
		$data->markDirty();
	}
}
