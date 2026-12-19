<?php
declare(strict_types=1);

namespace HeliumPlus\data;

use Closure;
use RuntimeException;
use function copy;
use function file_exists;
use function glob;
use function is_array;
use function is_dir;
use function mkdir;
use function pathinfo;
use function preg_replace;
use function rename;
use function rtrim;
use function strtolower;
use function time;
use function unlink;
use function yaml_emit_file;
use function yaml_parse_file;

final class PlayerDataRepository{
	/** @var array<string, PlayerData> keyed by sanitized UUID string */
	private array $cache = [];
	/** @var array<string, string> lowercase player name => uuid string */
	private array $nameIndex = [];
	/** @var (Closure(string): void)|null */
	private ?Closure $logger = null;

	/**
	 * @param array<string, mixed> $defaultSettings
	 */
	public function __construct(
		private readonly string $playersDir,
		private readonly int $startingElo = 1000,
		private readonly int $currentSeason = 1,
		private readonly array $defaultSettings = [],
		?Closure $logger = null,
	){
		$this->logger = $logger;
		if(!is_dir($this->playersDir) && !@mkdir($this->playersDir, 0775, true) && !is_dir($this->playersDir)){
			throw new RuntimeException("Failed to create players data directory: {$this->playersDir}");
		}
		$this->rebuildNameIndex();
	}

	private function rebuildNameIndex() : void{
		$this->nameIndex = [];
		$files = glob(rtrim($this->playersDir, "/\\") . DIRECTORY_SEPARATOR . "*.yml");
		if($files === false){
			return;
		}
		foreach($files as $file){
			$parsed = @yaml_parse_file($file);
			if(is_array($parsed) && isset($parsed["name"]) && is_string($parsed["name"])){
				$uuid = is_string($parsed["uuid"] ?? null) ? $parsed["uuid"] : pathinfo($file, PATHINFO_FILENAME);
				$this->nameIndex[strtolower($parsed["name"])] = $this->sanitizeId($uuid);
			}
		}
	}

	public function sanitizeId(string $id) : string{
		$clean = preg_replace('/[^a-zA-Z0-9\-_]/', '', $id);
		return $clean !== null && $clean !== '' ? strtolower($clean) : 'unknown';
	}

	private function getFilePath(string $uuid) : string{
		return rtrim($this->playersDir, "/\\") . DIRECTORY_SEPARATOR . $this->sanitizeId($uuid) . ".yml";
	}

	public function load(string $uuid, string $currentName) : PlayerData{
		$key = $this->sanitizeId($uuid);
		if(isset($this->cache[$key])){
			$existing = $this->cache[$key];
			if($existing->name !== $currentName){
				unset($this->nameIndex[strtolower($existing->name)]);
				$existing->name = $currentName;
				$existing->markDirty();
			}
			$this->nameIndex[strtolower($currentName)] = $key;
			$existing->startSessionTimer();
			return $existing;
		}

		$file = $this->getFilePath($key);
		$data = null;
		if(file_exists($file)){
			$parsed = @yaml_parse_file($file);
			if(is_array($parsed)){
				$data = PlayerData::fromArray($key, $parsed, $this->startingElo, $this->defaultSettings);
				if($data->name !== $currentName){
					unset($this->nameIndex[strtolower($data->name)]);
					$data->name = $currentName;
					$data->markDirty();
				}
			}else{
				// Corrupted YAML: preserve forensic backup and recover cleanly.
				$backup = $file . ".corrupt-" . time();
				@copy($file, $backup);
				$this->log("Corrupted player file detected for {$currentName} ({$key}). Backed up to {$backup} and regenerated fresh record.");
			}
		}

		if($data === null){
			$data = new PlayerData(
				uuid: $key,
				name: $currentName,
				globalElo: $this->startingElo,
				seasonNumber: $this->currentSeason,
				settings: new \HeliumPlus\player\PlayerSettings([], $this->defaultSettings),
			);
			$data->markDirty();
		}

		$data->startSessionTimer();
		$this->cache[$key] = $data;
		$this->nameIndex[strtolower($currentName)] = $key;
		return $data;
	}

	public function getLoaded(string $uuid) : ?PlayerData{
		return $this->cache[$this->sanitizeId($uuid)] ?? null;
	}

	public function loadOfflineByName(string $name) : ?PlayerData{
		$lower = strtolower($name);
		if(!isset($this->nameIndex[$lower])){
			return null;
		}
		$uuid = $this->nameIndex[$lower];
		if(isset($this->cache[$uuid])){
			return $this->cache[$uuid];
		}
		$file = $this->getFilePath($uuid);
		if(!file_exists($file)){
			return null;
		}
		$parsed = @yaml_parse_file($file);
		if(!is_array($parsed)){
			return null;
		}
		return PlayerData::fromArray($uuid, $parsed, $this->startingElo, $this->defaultSettings);
	}

	public function loadOfflineByUuid(string $uuid) : ?PlayerData{
		$key = $this->sanitizeId($uuid);
		if(isset($this->cache[$key])){
			return $this->cache[$key];
		}
		$file = $this->getFilePath($key);
		if(!file_exists($file)){
			return null;
		}
		$parsed = @yaml_parse_file($file);
		if(!is_array($parsed)){
			return null;
		}
		return PlayerData::fromArray($key, $parsed, $this->startingElo, $this->defaultSettings);
	}

	public function save(PlayerData $data, bool $force = false) : bool{
		if(!$force && !$data->isDirty()){
			return true;
		}
		$data->flushSessionPlaytime();
		$path = $this->getFilePath($data->uuid);
		$tmp = $path . ".tmp";
		if(@yaml_emit_file($tmp, $data->toArray(), YAML_UTF8_ENCODING) !== true){
			$this->log("Failed to write temporary player file: {$tmp}");
			return false;
		}
		if(!@rename($tmp, $path)){
			// Windows rename fails occasionally if destination handle is transiently locked; fallback copy+unlink.
			if(!@copy($tmp, $path)){
				@unlink($tmp);
				$this->log("Failed to atomically replace player file: {$path}");
				return false;
			}
			@unlink($tmp);
		}
		$data->clearDirty();
		$this->nameIndex[strtolower($data->name)] = $this->sanitizeId($data->uuid);
		return true;
	}

	public function saveAndUnload(string $uuid) : void{
		$key = $this->sanitizeId($uuid);
		if(!isset($this->cache[$key])){
			return;
		}
		$data = $this->cache[$key];
		$data->flushSessionPlaytime();
		$this->save($data, true);
		unset($this->cache[$key]);
	}

	public function saveAllDirty() : int{
		$saved = 0;
		foreach($this->cache as $data){
			if($data->isDirty() && $this->save($data, false)){
				$saved++;
			}
		}
		return $saved;
	}

	public function saveAllForce() : int{
		$saved = 0;
		foreach($this->cache as $data){
			$data->flushSessionPlaytime();
			if($this->save($data, true)){
				$saved++;
			}
		}
		return $saved;
	}

	/**
	 * Returns all players from cache plus disk (for leaderboards and seasonal resets).
	 * @return list<PlayerData>
	 */
	public function loadAllSnapshots() : array{
		$result = [];
		$seen = [];
		foreach($this->cache as $key => $data){
			$result[] = $data;
			$seen[$key] = true;
		}
		$files = glob(rtrim($this->playersDir, "/\\") . DIRECTORY_SEPARATOR . "*.yml");
		if($files === false){
			return $result;
		}
		foreach($files as $file){
			$uuid = $this->sanitizeId(pathinfo($file, PATHINFO_FILENAME));
			if(isset($seen[$uuid])){
				continue;
			}
			$parsed = @yaml_parse_file($file);
			if(is_array($parsed)){
				$result[] = PlayerData::fromArray($uuid, $parsed, $this->startingElo, $this->defaultSettings);
			}
		}
		return $result;
	}

	public function getLoadedCount() : int{
		return count($this->cache);
	}

	private function log(string $message) : void{
		if($this->logger !== null){
			($this->logger)($message);
		}
	}
}
