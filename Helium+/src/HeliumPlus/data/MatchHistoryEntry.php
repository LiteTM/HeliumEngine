<?php
declare(strict_types=1);

namespace HeliumPlus\data;

use function is_bool;
use function is_numeric;
use function is_string;

final readonly class MatchHistoryEntry{
	public function __construct(
		public string $matchId,
		public string $opponentName,
		public string $kitId,
		public bool $ranked,
		public string $result, // "win" | "loss" | "draw"
		public int $eloDelta,
		public int $durationSeconds,
		public int $hits,
		public float $accuracy,
		public int $bestCombo,
		public int $timestamp,
	){
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data) : ?self{
		if(!isset($data["opponent"], $data["kit"])){
			return null;
		}
		return new self(
			matchId: is_string($data["match_id"] ?? null) ? $data["match_id"] : "legacy",
			opponentName: is_string($data["opponent"]) ? $data["opponent"] : "Unknown",
			kitId: is_string($data["kit"]) ? $data["kit"] : "unknown",
			ranked: is_bool($data["ranked"] ?? null) ? $data["ranked"] : false,
			result: is_string($data["result"] ?? null) ? $data["result"] : "draw",
			eloDelta: is_numeric($data["elo_delta"] ?? null) ? (int) $data["elo_delta"] : 0,
			durationSeconds: is_numeric($data["duration"] ?? null) ? (int) $data["duration"] : 0,
			hits: is_numeric($data["hits"] ?? null) ? (int) $data["hits"] : 0,
			accuracy: is_numeric($data["accuracy"] ?? null) ? (float) $data["accuracy"] : 0.0,
			bestCombo: is_numeric($data["best_combo"] ?? null) ? (int) $data["best_combo"] : 0,
			timestamp: is_numeric($data["timestamp"] ?? null) ? (int) $data["timestamp"] : 0,
		);
	}

	/**
	 * @return array<string, string|int|float|bool>
	 */
	public function toArray() : array{
		return [
			"match_id" => $this->matchId,
			"opponent" => $this->opponentName,
			"kit" => $this->kitId,
			"ranked" => $this->ranked,
			"result" => $this->result,
			"elo_delta" => $this->eloDelta,
			"duration" => $this->durationSeconds,
			"hits" => $this->hits,
			"accuracy" => round($this->accuracy, 2),
			"best_combo" => $this->bestCombo,
			"timestamp" => $this->timestamp,
		];
	}
}
