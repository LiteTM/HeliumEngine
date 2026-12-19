<?php
declare(strict_types=1);

namespace HeliumPlus\ranking;

use HeliumPlus\data\PlayerData;
use HeliumPlus\data\PlayerDataRepository;
use function array_slice;
use function str_starts_with;
use function substr;
use function time;
use function usort;

final class LeaderboardService{
	/** @var array<string, array{expires: int, entries: list<array{name: string, uuid: string, value: int|float}>}> */
	private array $cache = [];

	public function __construct(
		private readonly PlayerDataRepository $repository,
		private readonly int $startingElo = 1000,
		private readonly int $cacheSeconds = 30,
	){
	}

	public function invalidate() : void{
		$this->cache = [];
	}

	/**
	 * Supported categories: elo, wins, kills, kdr, streak, ffa_kills, ffa_streak, seasonal_wins, kit_elo:<kitId>
	 * @return list<array{name: string, uuid: string, value: int|float}>
	 */
	public function getTop(string $category, int $limit = 10) : array{
		$now = time();
		$cacheKey = strtolower($category);
		if(isset($this->cache[$cacheKey]) && $this->cache[$cacheKey]["expires"] > $now){
			return array_slice($this->cache[$cacheKey]["entries"], 0, $limit);
		}

		$snapshots = $this->repository->loadAllSnapshots();
		$entries = [];
		foreach($snapshots as $data){
			$value = $this->extractMetric($data, $cacheKey);
			$entries[] = [
				"name" => $data->name,
				"uuid" => $data->uuid,
				"value" => $value,
			];
		}

		usort($entries, static function(array $a, array $b) : int{
			if($a["value"] == $b["value"]){
				return strcmp($a["name"], $b["name"]);
			}
			return $b["value"] <=> $a["value"];
		});

		$this->cache[$cacheKey] = [
			"expires" => $now + $this->cacheSeconds,
			"entries" => $entries,
		];
		return array_slice($entries, 0, $limit);
	}

	private function extractMetric(PlayerData $data, string $category) : int|float{
		if(str_starts_with($category, "kit_elo:")){
			$kitId = substr($category, 8);
			return $data->getKitStats($kitId, $this->startingElo)->elo;
		}
		return match ($category) {
			"elo", "global_elo" => $data->globalElo,
			"wins" => $data->getTotalWins(),
			"ranked_wins" => $data->rankedWins,
			"kills" => $data->kills,
			"kdr" => $data->getKdr(),
			"streak" => $data->highestWinStreak,
			"ffa_kills" => $data->ffaKills,
			"ffa_streak" => $data->ffaHighestKillstreak,
			"ffa_kdr" => $data->getFfaKdr(),
			"seasonal_wins" => $data->seasonalWins,
			default => $data->globalElo,
		};
	}
}
