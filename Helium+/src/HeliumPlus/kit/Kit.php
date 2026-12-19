<?php
declare(strict_types=1);

namespace HeliumPlus\kit;

use HeliumPlus\combat\KnockbackProfile;
use function array_map;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function strtolower;

final class Kit{
	/**
	 * @param array<string, mixed> $armor Raw YAML armor definitions keyed by helmet|chestplate|leggings|boots
	 * @param array<int|string, mixed> $items Raw YAML item definitions keyed by slot
	 * @param list<array{effect: string, amplifier: int, duration: int, visible: bool}> $effects
	 * @param list<string> $allowedBlocks
	 * @param list<string> $compatibleArenas
	 */
	public function __construct(
		public readonly string $id,
		public string $displayName,
		public string $description = "",
		public string $icon = "diamond_sword",
		public WinCondition $winCondition = WinCondition::ELIMINATION,
		public int $durationSeconds = 300,
		public bool $rankedEnabled = true,
		public bool $ffaEnabled = false,
		public bool $hungerEnabled = true,
		public bool $naturalRegen = true,
		public bool $blockPlace = false,
		public bool $blockBreak = false,
		public array $allowedBlocks = [],
		public bool $dropItems = false,
		public int $pearlCooldownSeconds = 0,
		public float $soupHeal = 0.0,
		public int $boxingHits = 100,
		public int $bridgeScoreLimit = 5,
		public KnockbackProfile $knockback = new KnockbackProfile(),
		public array $armor = [],
		public array $items = [],
		public array $effects = [],
		public array $compatibleArenas = [],
	){
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(string $id, array $data) : self{
		$effects = [];
		if(is_array($data["effects"] ?? null)){
			foreach($data["effects"] as $eff){
				if(is_array($eff) && isset($eff["effect"]) && is_string($eff["effect"])){
					$effects[] = [
						"effect" => strtolower($eff["effect"]),
						"amplifier" => isset($eff["amplifier"]) && is_numeric($eff["amplifier"]) ? (int) $eff["amplifier"] : 0,
						"duration" => isset($eff["duration"]) && is_numeric($eff["duration"]) ? (int) $eff["duration"] : 36000,
						"visible" => is_bool($eff["visible"] ?? null) ? $eff["visible"] : false,
					];
				}
			}
		}

		$allowedBlocks = [];
		if(is_array($data["allowed-blocks"] ?? null)){
			$allowedBlocks = array_values(array_map(static fn($b) => strtolower((string) $b), $data["allowed-blocks"]));
		}
		$compatArenas = [];
		if(is_array($data["compatible-arenas"] ?? null)){
			$compatArenas = array_values(array_map(static fn($a) => strtolower((string) $a), $data["compatible-arenas"]));
		}

		return new self(
			id: strtolower($id),
			displayName: is_string($data["display-name"] ?? null) ? $data["display-name"] : ucfirst($id),
			description: is_string($data["description"] ?? null) ? $data["description"] : "",
			icon: is_string($data["icon"] ?? null) ? strtolower($data["icon"]) : "diamond_sword",
			winCondition: WinCondition::fromString(is_string($data["win-condition"] ?? null) ? $data["win-condition"] : "elimination"),
			durationSeconds: is_numeric($data["duration"] ?? null) ? max(30, (int) $data["duration"]) : 300,
			rankedEnabled: is_bool($data["ranked-enabled"] ?? null) ? $data["ranked-enabled"] : true,
			ffaEnabled: is_bool($data["ffa-enabled"] ?? null) ? $data["ffa-enabled"] : false,
			hungerEnabled: is_bool($data["hunger"] ?? null) ? $data["hunger"] : true,
			naturalRegen: is_bool($data["natural-regen"] ?? null) ? $data["natural-regen"] : true,
			blockPlace: is_bool($data["block-place"] ?? null) ? $data["block-place"] : false,
			blockBreak: is_bool($data["block-break"] ?? null) ? $data["block-break"] : false,
			allowedBlocks: $allowedBlocks,
			dropItems: is_bool($data["drop-items"] ?? null) ? $data["drop-items"] : false,
			pearlCooldownSeconds: is_numeric($data["pearl-cooldown"] ?? null) ? max(0, (int) $data["pearl-cooldown"]) : 0,
			soupHeal: is_numeric($data["soup-heal"] ?? null) ? max(0.0, (float) $data["soup-heal"]) : 0.0,
			boxingHits: is_numeric($data["boxing-hits"] ?? null) ? max(1, (int) $data["boxing-hits"]) : 100,
			bridgeScoreLimit: is_numeric($data["bridge-score-limit"] ?? null) ? max(1, (int) $data["bridge-score-limit"]) : 5,
			knockback: KnockbackProfile::fromArray(is_array($data["knockback"] ?? null) ? $data["knockback"] : []),
			armor: is_array($data["armor"] ?? null) ? $data["armor"] : [],
			items: is_array($data["items"] ?? null) ? $data["items"] : [],
			effects: $effects,
			compatibleArenas: $compatArenas,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray() : array{
		return [
			"display-name" => $this->displayName,
			"description" => $this->description,
			"icon" => $this->icon,
			"win-condition" => $this->winCondition->value,
			"duration" => $this->durationSeconds,
			"ranked-enabled" => $this->rankedEnabled,
			"ffa-enabled" => $this->ffaEnabled,
			"hunger" => $this->hungerEnabled,
			"natural-regen" => $this->naturalRegen,
			"block-place" => $this->blockPlace,
			"block-break" => $this->blockBreak,
			"allowed-blocks" => $this->allowedBlocks,
			"drop-items" => $this->dropItems,
			"pearl-cooldown" => $this->pearlCooldownSeconds,
			"soup-heal" => $this->soupHeal,
			"boxing-hits" => $this->boxingHits,
			"bridge-score-limit" => $this->bridgeScoreLimit,
			"knockback" => $this->knockback->toArray(),
			"armor" => $this->armor,
			"items" => $this->items,
			"effects" => $this->effects,
			"compatible-arenas" => $this->compatibleArenas,
		];
	}
}
