<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

use function strtolower;

/**
 * Interactive in-game arena setup wizard tracking one draft Arena per admin UUID.
 */
final class ArenaSetupWizard{
	/** @var array<string, Arena> adminUuid => draft Arena */
	private array $drafts = [];

	public function start(string $adminUuid, string $arenaId, string $worldName, ArenaType $type = ArenaType::DUEL) : Arena{
		$arena = new Arena(
			id: strtolower($arenaId),
			displayName: $arenaId,
			worldName: $worldName,
			type: $type,
			resetStrategy: $type === ArenaType::SUMO ? ArenaResetStrategy::NONE : ArenaResetStrategy::TRACKED_BLOCKS,
		);
		$this->drafts[strtolower($adminUuid)] = $arena;
		return $arena;
	}

	public function editExisting(string $adminUuid, Arena $existing) : Arena{
		$copy = Arena::fromArray($existing->id, $existing->toArray());
		$this->drafts[strtolower($adminUuid)] = $copy;
		return $copy;
	}

	public function get(string $adminUuid) : ?Arena{
		return $this->drafts[strtolower($adminUuid)] ?? null;
	}

	public function clear(string $adminUuid) : void{
		unset($this->drafts[strtolower($adminUuid)]);
	}
}
