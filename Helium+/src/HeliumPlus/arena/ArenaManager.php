<?php
declare(strict_types=1);

namespace HeliumPlus\arena;

use Closure;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\WinCondition;
use function count;
use function is_array;
use function strtolower;

final class ArenaManager{
	/** @var array<string, Arena> */
	private array $arenas = [];
	/** @var array<string, string> arenaId => reservation owner (matchId) */
	private array $reservations = [];
	/** @var (Closure(string): bool)|null optional world loader/validator callback */
	private ?Closure $worldValidator = null;

	public function __construct(
		private readonly ConfigManager $configManager,
		?Closure $worldValidator = null,
	){
		$this->worldValidator = $worldValidator;
		$this->reload();
	}

	public function setWorldValidator(Closure $validator) : void{
		$this->worldValidator = $validator;
	}

	public function reload() : void{
		$this->arenas = [];
		$raw = $this->configManager->getArenas();
		$map = is_array($raw["arenas"] ?? null) ? $raw["arenas"] : [];
		foreach($map as $id => $arenaData){
			if(is_array($arenaData)){
				$arena = Arena::fromArray((string) $id, $arenaData);
				$this->arenas[$arena->id] = $arena;
			}
		}
	}

	public function saveAll() : void{
		$serialized = [];
		foreach($this->arenas as $id => $arena){
			$serialized[$id] = $arena->toArray();
		}
		$this->configManager->saveYaml("arenas.yml", ["arenas" => $serialized]);
	}

	public function saveArena(Arena $arena) : void{
		$this->arenas[strtolower($arena->id)] = $arena;
		$this->saveAll();
	}

	public function deleteArena(string $id) : bool{
		$key = strtolower($id);
		if(!isset($this->arenas[$key]) || $this->isReserved($key)){
			return false;
		}
		unset($this->arenas[$key]);
		$this->saveAll();
		return true;
	}

	public function get(string $id) : ?Arena{
		return $this->arenas[strtolower($id)] ?? null;
	}

	/**
	 * @return array<string, Arena>
	 */
	public function getAll() : array{
		return $this->arenas;
	}

	/**
	 * @return list<Arena>
	 */
	public function getFfaArenas() : array{
		$result = [];
		foreach($this->arenas as $arena){
			if($arena->type === ArenaType::FFA && $arena->enabled){
				$result[] = $arena;
			}
		}
		return $result;
	}

	public function isReserved(string $arenaId) : bool{
		return isset($this->reservations[strtolower($arenaId)]);
	}

	public function getReservationOwner(string $arenaId) : ?string{
		return $this->reservations[strtolower($arenaId)] ?? null;
	}

	public function reserve(string $arenaId, string $matchId) : bool{
		$key = strtolower($arenaId);
		$arena = $this->arenas[$key] ?? null;
		if($arena === null || !$arena->isReady() || $arena->type === ArenaType::FFA){
			return false;
		}
		if(!$arena->allowConcurrentMatches && isset($this->reservations[$key])){
			return false;
		}
		if($this->worldValidator !== null && !($this->worldValidator)($arena->worldName)){
			return false;
		}
		if(!$arena->allowConcurrentMatches){
			$this->reservations[$key] = $matchId;
		}
		return true;
	}

	public function release(string $arenaId, string $matchId) : void{
		$key = strtolower($arenaId);
		if(($this->reservations[$key] ?? null) === $matchId){
			unset($this->reservations[$key]);
		}
	}

	public function releaseAll() : void{
		$this->reservations = [];
	}

	public function allocateForKit(Kit $kit, string $matchId) : ?Arena{
		$requiredType = match ($kit->winCondition) {
			WinCondition::SUMO_OUT => ArenaType::SUMO,
			WinCondition::BRIDGE_SCORE => ArenaType::BRIDGE,
			default => ArenaType::DUEL,
		};

		foreach($this->arenas as $arena){
			if($arena->type !== $requiredType){
				continue;
			}
			if(!$arena->isReady()){
				continue;
			}
			if(!$arena->supportsKit($kit->id)){
				continue;
			}
			if(!empty($kit->compatibleArenas) && !in_array($arena->id, $kit->compatibleArenas, true)){
				continue;
			}
			if(!$arena->allowConcurrentMatches && $this->isReserved($arena->id)){
				continue;
			}
			if($this->reserve($arena->id, $matchId)){
				return $arena;
			}
		}
		return null;
	}

	public function countAvailableForKit(Kit $kit) : int{
		$requiredType = match ($kit->winCondition) {
			WinCondition::SUMO_OUT => ArenaType::SUMO,
			WinCondition::BRIDGE_SCORE => ArenaType::BRIDGE,
			default => ArenaType::DUEL,
		};
		$count = 0;
		foreach($this->arenas as $arena){
			if($arena->type !== $requiredType || !$arena->isReady() || !$arena->supportsKit($kit->id)){
				continue;
			}
			if(!empty($kit->compatibleArenas) && !in_array($arena->id, $kit->compatibleArenas, true)){
				continue;
			}
			if(!$arena->allowConcurrentMatches && $this->isReserved($arena->id)){
				continue;
			}
			$count++;
		}
		return $count;
	}

	public function getReservedCount() : int{
		return count($this->reservations);
	}
}
