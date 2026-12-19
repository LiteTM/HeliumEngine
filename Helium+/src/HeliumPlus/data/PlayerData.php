<?php
declare(strict_types=1);

namespace HeliumPlus\data;

use HeliumPlus\player\PlayerSettings;
use function array_slice;
use function array_unshift;
use function array_values;
use function is_array;
use function is_numeric;
use function is_string;
use function max;
use function round;
use function strtolower;
use function time;

final class PlayerData{
	public const CURRENT_DATA_VERSION = 2;

	private bool $dirty = false;
	private int $sessionStartTime = 0;

	/**
	 * @param array<string, KitStats> $kitStats
	 * @param list<MatchHistoryEntry> $matchHistory
	 * @param list<string> $blockedPlayers Lowercase player names or UUIDs
	 */
	public function __construct(
		public readonly string $uuid,
		public string $name,
		public int $dataVersion = self::CURRENT_DATA_VERSION,
		public int $kills = 0,
		public int $deaths = 0,
		public int $rankedWins = 0,
		public int $rankedLosses = 0,
		public int $unrankedWins = 0,
		public int $unrankedLosses = 0,
		public int $draws = 0,
		public int $currentWinStreak = 0,
		public int $highestWinStreak = 0,
		public int $playtimeSeconds = 0,
		public int $globalElo = 1000,
		public int $seasonNumber = 1,
		public int $seasonalWins = 0,
		public int $seasonalLosses = 0,
		public int $seasonalKills = 0,
		public int $seasonalDeaths = 0,
		public int $ffaKills = 0,
		public int $ffaDeaths = 0,
		public int $ffaKillstreak = 0,
		public int $ffaHighestKillstreak = 0,
		public int $lastSeen = 0,
		private array $kitStats = [],
		private array $matchHistory = [],
		private ?PlayerSettings $settings = null,
		private array $blockedPlayers = [],
	){
		$this->settings ??= new PlayerSettings();
		if($this->lastSeen === 0){
			$this->lastSeen = time();
		}
	}

	public function markDirty() : void{
		$this->dirty = true;
	}

	public function clearDirty() : void{
		$this->dirty = false;
	}

	public function isDirty() : bool{
		return $this->dirty;
	}

	public function startSessionTimer(?int $now = null) : void{
		$this->sessionStartTime = $now ?? time();
	}

	public function flushSessionPlaytime(?int $now = null) : void{
		if($this->sessionStartTime <= 0){
			return;
		}
		$current = $now ?? time();
		if($current > $this->sessionStartTime){
			$this->playtimeSeconds += ($current - $this->sessionStartTime);
			$this->sessionStartTime = $current;
			$this->lastSeen = $current;
			$this->dirty = true;
		}
	}

	public function getEffectivePlaytime(?int $now = null) : int{
		$current = $now ?? time();
		$bonus = ($this->sessionStartTime > 0 && $current > $this->sessionStartTime) ? ($current - $this->sessionStartTime) : 0;
		return $this->playtimeSeconds + $bonus;
	}

	public function getTotalWins() : int{
		return $this->rankedWins + $this->unrankedWins;
	}

	public function getTotalLosses() : int{
		return $this->rankedLosses + $this->unrankedLosses;
	}

	public function getTotalMatchesPlayed() : int{
		return $this->getTotalWins() + $this->getTotalLosses() + $this->draws;
	}

	public function getKdr() : float{
		$totalKills = $this->kills + $this->ffaKills;
		$totalDeaths = $this->deaths + $this->ffaDeaths;
		if($totalDeaths === 0){
			return (float) $totalKills;
		}
		return round($totalKills / $totalDeaths, 2);
	}

	public function getFfaKdr() : float{
		if($this->ffaDeaths === 0){
			return (float) $this->ffaKills;
		}
		return round($this->ffaKills / $this->ffaDeaths, 2);
	}

	public function getWinPercentage() : float{
		$total = $this->getTotalWins() + $this->getTotalLosses();
		if($total === 0){
			return 0.0;
		}
		return round(($this->getTotalWins() / $total) * 100.0, 1);
	}

	public function getSettings() : PlayerSettings{
		return $this->settings ??= new PlayerSettings();
	}

	public function getKitStats(string $kitId, int $startingElo = 1000) : KitStats{
		$key = strtolower($kitId);
		if(!isset($this->kitStats[$key])){
			$this->kitStats[$key] = new KitStats(elo: $startingElo, peakElo: $startingElo, seasonalElo: $startingElo);
		}
		return $this->kitStats[$key];
	}

	/**
	 * @return array<string, KitStats>
	 */
	public function getAllKitStats() : array{
		return $this->kitStats;
	}

	/**
	 * @return list<MatchHistoryEntry>
	 */
	public function getMatchHistory() : array{
		return $this->matchHistory;
	}

	public function addMatchHistory(MatchHistoryEntry $entry, int $maxEntries = 25) : void{
		array_unshift($this->matchHistory, $entry);
		if(count($this->matchHistory) > $maxEntries){
			$this->matchHistory = array_slice($this->matchHistory, 0, max(1, $maxEntries));
		}
		$this->dirty = true;
	}

	/**
	 * @return list<string>
	 */
	public function getBlockedPlayers() : array{
		return $this->blockedPlayers;
	}

	public function isBlocked(string $identifier) : bool{
		return in_array(strtolower($identifier), $this->blockedPlayers, true);
	}

	public function toggleBlock(string $identifier) : bool{
		$key = strtolower($identifier);
		$index = array_search($key, $this->blockedPlayers, true);
		if($index !== false){
			unset($this->blockedPlayers[$index]);
			$this->blockedPlayers = array_values($this->blockedPlayers);
			$this->dirty = true;
			return false;
		}
		$this->blockedPlayers[] = $key;
		$this->dirty = true;
		return true;
	}

	public function recordDuelResult(string $kitId, bool $ranked, string $result, int $startingElo = 1000) : void{
		$kit = $this->getKitStats($kitId, $startingElo);
		if($result === "win"){
			if($ranked){
				$this->rankedWins++;
				$kit->rankedWins++;
				$this->seasonalWins++;
				$kit->seasonalWins++;
			}else{
				$this->unrankedWins++;
				$kit->unrankedWins++;
			}
			$this->kills++;
			$kit->kills++;
			if($ranked){
				$this->seasonalKills++;
			}
			$this->currentWinStreak++;
			$kit->currentStreak++;
			if($this->currentWinStreak > $this->highestWinStreak){
				$this->highestWinStreak = $this->currentWinStreak;
			}
			if($kit->currentStreak > $kit->bestStreak){
				$kit->bestStreak = $kit->currentStreak;
			}
		}elseif($result === "loss"){
			if($ranked){
				$this->rankedLosses++;
				$kit->rankedLosses++;
				$this->seasonalLosses++;
				$kit->seasonalLosses++;
			}else{
				$this->unrankedLosses++;
				$kit->unrankedLosses++;
			}
			$this->deaths++;
			$kit->deaths++;
			if($ranked){
				$this->seasonalDeaths++;
			}
			$this->currentWinStreak = 0;
			$kit->currentStreak = 0;
		}else{
			$this->draws++;
		}
		$this->dirty = true;
	}

	public function recordFfaKill() : void{
		$this->ffaKills++;
		$this->ffaKillstreak++;
		if($this->ffaKillstreak > $this->ffaHighestKillstreak){
			$this->ffaHighestKillstreak = $this->ffaKillstreak;
		}
		$this->dirty = true;
	}

	public function recordFfaDeath() : void{
		$this->ffaDeaths++;
		$this->ffaKillstreak = 0;
		$this->dirty = true;
	}

	public function resetStats(int $startingElo = 1000) : void{
		$this->kills = 0;
		$this->deaths = 0;
		$this->rankedWins = 0;
		$this->rankedLosses = 0;
		$this->unrankedWins = 0;
		$this->unrankedLosses = 0;
		$this->draws = 0;
		$this->currentWinStreak = 0;
		$this->highestWinStreak = 0;
		$this->globalElo = $startingElo;
		$this->seasonalWins = 0;
		$this->seasonalLosses = 0;
		$this->seasonalKills = 0;
		$this->seasonalDeaths = 0;
		$this->ffaKills = 0;
		$this->ffaDeaths = 0;
		$this->ffaKillstreak = 0;
		$this->ffaHighestKillstreak = 0;
		$this->kitStats = [];
		$this->matchHistory = [];
		$this->dirty = true;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @param array<string, mixed> $defaultSettings
	 */
	public static function fromArray(string $fallbackUuid, array $raw, int $startingElo = 1000, array $defaultSettings = []) : self{
		$version = is_numeric($raw["data_version"] ?? null) ? (int) $raw["data_version"] : 1;
		$int = static fn(array $src, string $key, int $default = 0) : int => isset($src[$key]) && is_numeric($src[$key]) ? (int) $src[$key] : $default;

		// Data migration v1 -> v2 (legacy flat wins/losses mapped into ranked/unranked cleanly without losing data).
		if($version < 2){
			$raw["ranked_wins"] = $raw["ranked_wins"] ?? ($raw["wins"] ?? 0);
			$raw["ranked_losses"] = $raw["ranked_losses"] ?? ($raw["losses"] ?? 0);
			$raw["unranked_wins"] = $raw["unranked_wins"] ?? 0;
			$raw["unranked_losses"] = $raw["unranked_losses"] ?? 0;
			$raw["ffa_kills"] = $raw["ffa_kills"] ?? 0;
			$raw["ffa_deaths"] = $raw["ffa_deaths"] ?? 0;
			$raw["ffa_killstreak"] = $raw["ffa_killstreak"] ?? 0;
			$raw["ffa_highest_killstreak"] = $raw["ffa_highest_killstreak"] ?? 0;
			$raw["data_version"] = self::CURRENT_DATA_VERSION;
		}

		$stats = is_array($raw["stats"] ?? null) ? $raw["stats"] : $raw;
		$ffa = is_array($raw["ffa"] ?? null) ? $raw["ffa"] : $raw;
		$seasonal = is_array($raw["seasonal"] ?? null) ? $raw["seasonal"] : [];

		$kitStats = [];
		if(is_array($raw["kits"] ?? null)){
			foreach($raw["kits"] as $kitId => $kitData){
				if((is_string($kitId) || is_int($kitId)) && is_array($kitData)){
					$kitStats[strtolower((string) $kitId)] = KitStats::fromArray($kitData, $startingElo);
				}
			}
		}

		$history = [];
		if(is_array($raw["history"] ?? null)){
			foreach($raw["history"] as $entryData){
				if(is_array($entryData)){
					$entry = MatchHistoryEntry::fromArray($entryData);
					if($entry !== null){
						$history[] = $entry;
					}
				}
			}
		}

		$blocked = [];
		if(is_array($raw["blocked"] ?? null)){
			foreach($raw["blocked"] as $b){
				if(is_string($b) && $b !== ""){
					$blocked[] = strtolower($b);
				}
			}
		}

		$settingsRaw = is_array($raw["settings"] ?? null) ? $raw["settings"] : [];
		$settings = new PlayerSettings($settingsRaw, $defaultSettings);

		$uuid = is_string($raw["uuid"] ?? null) && $raw["uuid"] !== "" ? $raw["uuid"] : $fallbackUuid;
		$name = is_string($raw["name"] ?? null) && $raw["name"] !== "" ? $raw["name"] : "Unknown";

		$data = new self(
			uuid: $uuid,
			name: $name,
			dataVersion: self::CURRENT_DATA_VERSION,
			kills: max(0, $int($stats, "kills")),
			deaths: max(0, $int($stats, "deaths")),
			rankedWins: max(0, $int($stats, "ranked_wins")),
			rankedLosses: max(0, $int($stats, "ranked_losses")),
			unrankedWins: max(0, $int($stats, "unranked_wins")),
			unrankedLosses: max(0, $int($stats, "unranked_losses")),
			draws: max(0, $int($stats, "draws")),
			currentWinStreak: max(0, $int($stats, "current_win_streak")),
			highestWinStreak: max(0, $int($stats, "highest_win_streak")),
			playtimeSeconds: max(0, $int($stats, "playtime_seconds")),
			globalElo: max(0, $int($raw, "global_elo", $startingElo)),
			seasonNumber: max(1, $int($seasonal, "season", 1)),
			seasonalWins: max(0, $int($seasonal, "wins")),
			seasonalLosses: max(0, $int($seasonal, "losses")),
			seasonalKills: max(0, $int($seasonal, "kills")),
			seasonalDeaths: max(0, $int($seasonal, "deaths")),
			ffaKills: max(0, $int($ffa, "kills", $int($raw, "ffa_kills"))),
			ffaDeaths: max(0, $int($ffa, "deaths", $int($raw, "ffa_deaths"))),
			ffaKillstreak: max(0, $int($ffa, "killstreak", $int($raw, "ffa_killstreak"))),
			ffaHighestKillstreak: max(0, $int($ffa, "highest_killstreak", $int($raw, "ffa_highest_killstreak"))),
			lastSeen: max(0, $int($raw, "last_seen", time())),
			kitStats: $kitStats,
			matchHistory: $history,
			settings: $settings,
			blockedPlayers: array_values(array_unique($blocked)),
		);
		if($version < self::CURRENT_DATA_VERSION){
			$data->markDirty();
		}
		return $data;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray() : array{
		$kits = [];
		foreach($this->kitStats as $id => $kitStat){
			$kits[$id] = $kitStat->toArray();
		}
		$history = [];
		foreach($this->matchHistory as $entry){
			$history[] = $entry->toArray();
		}
		return [
			"data_version" => self::CURRENT_DATA_VERSION,
			"uuid" => $this->uuid,
			"name" => $this->name,
			"global_elo" => $this->globalElo,
			"last_seen" => $this->lastSeen,
			"stats" => [
				"kills" => $this->kills,
				"deaths" => $this->deaths,
				"ranked_wins" => $this->rankedWins,
				"ranked_losses" => $this->rankedLosses,
				"unranked_wins" => $this->unrankedWins,
				"unranked_losses" => $this->unrankedLosses,
				"draws" => $this->draws,
				"current_win_streak" => $this->currentWinStreak,
				"highest_win_streak" => $this->highestWinStreak,
				"playtime_seconds" => $this->playtimeSeconds,
			],
			"ffa" => [
				"kills" => $this->ffaKills,
				"deaths" => $this->ffaDeaths,
				"killstreak" => $this->ffaKillstreak,
				"highest_killstreak" => $this->ffaHighestKillstreak,
			],
			"seasonal" => [
				"season" => $this->seasonNumber,
				"wins" => $this->seasonalWins,
				"losses" => $this->seasonalLosses,
				"kills" => $this->seasonalKills,
				"deaths" => $this->seasonalDeaths,
			],
			"kits" => $kits,
			"history" => $history,
			"settings" => $this->getSettings()->toArray(),
			"blocked" => $this->blockedPlayers,
		];
	}
}
