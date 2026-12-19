<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

use function in_array;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function strtolower;

final class Arena{
	/**
	 * @param array{x: float, y: float, z: float, yaw: float, pitch: float}|null $spawn1
	 * @param array{x: float, y: float, z: float, yaw: float, pitch: float}|null $spawn2
	 * @param array{x: float, y: float, z: float, yaw: float, pitch: float}|null $spectatorSpawn
	 * @param array{minX: float, minY: float, minZ: float, maxX: float, maxY: float, maxZ: float}|null $bounds
	 * @param array{minX: float, minY: float, minZ: float, maxX: float, maxY: float, maxZ: float}|null $goal1
	 * @param array{minX: float, minY: float, minZ: float, maxX: float, maxY: float, maxZ: float}|null $goal2
	 * @param list<string> $compatibleKits
	 */
	public function __construct(
		public readonly string $id,
		public string $displayName,
		public string $worldName,
		public ArenaType $type = ArenaType::DUEL,
		public ArenaResetStrategy $resetStrategy = ArenaResetStrategy::TRACKED_BLOCKS,
		public ?array $spawn1 = null,
		public ?array $spawn2 = null,
		public ?array $spectatorSpawn = null,
		public ?array $bounds = null,
		public ?array $goal1 = null,
		public ?array $goal2 = null,
		public float $minY = 0.0,
		public array $compatibleKits = [],
		public bool $enabled = true,
		public bool $allowBlockPlace = false,
		public bool $allowBlockBreak = false,
		public int $ffaSpawnProtectionSeconds = 3,
		public ?string $ffaKitId = null,
		public bool $allowConcurrentMatches = false,
	){
	}

	public function isReady() : bool{
		if(!$this->enabled || $this->worldName === "" || $this->spawn1 === null){
			return false;
		}
		if($this->type === ArenaType::FFA){
			return $this->ffaKitId !== null && $this->ffaKitId !== "";
		}
		return $this->spawn2 !== null;
	}

	public function supportsKit(string $kitId) : bool{
		$key = strtolower($kitId);
		if($this->type === ArenaType::FFA){
			return $this->ffaKitId !== null && strtolower($this->ffaKitId) === $key;
		}
		if(empty($this->compatibleKits)){
			return true;
		}
		return in_array($key, $this->compatibleKits, true);
	}

	public function isInsideBounds(float $x, float $y, float $z, float $margin = 0.0) : bool{
		if($this->bounds === null){
			return true;
		}
		return $x >= ($this->bounds["minX"] - $margin) && $x <= ($this->bounds["maxX"] + $margin)
			&& $y >= ($this->bounds["minY"] - $margin) && $y <= ($this->bounds["maxY"] + $margin)
			&& $z >= ($this->bounds["minZ"] - $margin) && $z <= ($this->bounds["maxZ"] + $margin);
	}

	public function isInsideGoal(int $goalIndex, float $x, float $y, float $z) : bool{
		$goal = $goalIndex === 1 ? $this->goal1 : $this->goal2;
		if($goal === null){
			return false;
		}
		return $x >= $goal["minX"] && $x <= $goal["maxX"]
			&& $y >= $goal["minY"] && $y <= $goal["maxY"]
			&& $z >= $goal["minZ"] && $z <= $goal["maxZ"];
	}

	/**
	 * @return array{minX: float, minY: float, minZ: float, maxX: float, maxY: float, maxZ: float}
	 */
	public static function makeBox(float $x1, float $y1, float $z1, float $x2, float $y2, float $z2) : array{
		return [
			"minX" => min($x1, $x2),
			"minY" => min($y1, $y2),
			"minZ" => min($z1, $z2),
			"maxX" => max($x1, $x2),
			"maxY" => max($y1, $y2),
			"maxZ" => max($z1, $z2),
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(string $id, array $data) : self{
		$loc = static function(mixed $raw) : ?array{
			if(!is_array($raw) || !isset($raw["x"], $raw["y"], $raw["z"])){
				return null;
			}
			return [
				"x" => (float) $raw["x"],
				"y" => (float) $raw["y"],
				"z" => (float) $raw["z"],
				"yaw" => isset($raw["yaw"]) && is_numeric($raw["yaw"]) ? (float) $raw["yaw"] : 0.0,
				"pitch" => isset($raw["pitch"]) && is_numeric($raw["pitch"]) ? (float) $raw["pitch"] : 0.0,
			];
		};
		$box = static function(mixed $raw) : ?array{
			if(!is_array($raw) || !isset($raw["minX"], $raw["minY"], $raw["minZ"], $raw["maxX"], $raw["maxY"], $raw["maxZ"])){
				return null;
			}
			return self::makeBox(
				(float) $raw["minX"],
				(float) $raw["minY"],
				(float) $raw["minZ"],
				(float) $raw["maxX"],
				(float) $raw["maxY"],
				(float) $raw["maxZ"],
			);
		};

		$kits = [];
		if(is_array($data["kits"] ?? null)){
			foreach($data["kits"] as $k){
				if(is_string($k) || is_int($k)){
					$ks = (string) $k;
					if($ks !== ""){
						$kits[] = strtolower($ks);
					}
				}
			}
		}

		$rawDisplay = $data["display-name"] ?? null;
		$displayName = (is_string($rawDisplay) || is_int($rawDisplay)) && (string) $rawDisplay !== "" ? (string) $rawDisplay : $id;
		$rawFfaKit = $data["ffa-kit"] ?? null;
		$ffaKitId = (is_string($rawFfaKit) || is_int($rawFfaKit)) && (string) $rawFfaKit !== "" ? strtolower((string) $rawFfaKit) : null;

		return new self(
			id: strtolower($id),
			displayName: $displayName,
			worldName: is_string($data["world"] ?? null) ? $data["world"] : "",
			type: ArenaType::fromString(is_string($data["type"] ?? null) ? $data["type"] : "duel"),
			resetStrategy: ArenaResetStrategy::fromString(is_string($data["reset-strategy"] ?? null) ? $data["reset-strategy"] : "tracked_blocks"),
			spawn1: $loc($data["spawn1"] ?? null),
			spawn2: $loc($data["spawn2"] ?? null),
			spectatorSpawn: $loc($data["spectator"] ?? null),
			bounds: $box($data["bounds"] ?? null),
			goal1: $box($data["goal1"] ?? null),
			goal2: $box($data["goal2"] ?? null),
			minY: is_numeric($data["min-y"] ?? null) ? (float) $data["min-y"] : 0.0,
			compatibleKits: $kits,
			enabled: is_bool($data["enabled"] ?? null) ? $data["enabled"] : true,
			allowBlockPlace: is_bool($data["allow-block-place"] ?? null) ? $data["allow-block-place"] : false,
			allowBlockBreak: is_bool($data["allow-block-break"] ?? null) ? $data["allow-block-break"] : false,
			ffaSpawnProtectionSeconds: is_numeric($data["ffa-spawn-protection"] ?? null) ? max(0, (int) $data["ffa-spawn-protection"]) : 3,
			ffaKitId: $ffaKitId,
			allowConcurrentMatches: is_bool($data["allow-concurrent-matches"] ?? null) ? $data["allow-concurrent-matches"] : false,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray() : array{
		return [
			"display-name" => $this->displayName,
			"world" => $this->worldName,
			"type" => $this->type->value,
			"reset-strategy" => $this->resetStrategy->value,
			"spawn1" => $this->spawn1,
			"spawn2" => $this->spawn2,
			"spectator" => $this->spectatorSpawn,
			"bounds" => $this->bounds,
			"goal1" => $this->goal1,
			"goal2" => $this->goal2,
			"min-y" => $this->minY,
			"kits" => $this->compatibleKits,
			"enabled" => $this->enabled,
			"allow-block-place" => $this->allowBlockPlace,
			"allow-block-break" => $this->allowBlockBreak,
			"ffa-spawn-protection" => $this->ffaSpawnProtectionSeconds,
			"ffa-kit" => $this->ffaKitId,
			"allow-concurrent-matches" => $this->allowConcurrentMatches,
		];
	}
}
