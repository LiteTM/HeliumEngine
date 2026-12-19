<?php
declare(strict_types=1);

namespace HeliumPlus\config;

use RuntimeException;
use function array_replace_recursive;
use function dirname;
use function is_array;
use function is_bool;
use function is_dir;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function mkdir;
use function yaml_emit_file;
use function yaml_parse_file;

final class ConfigManager{
	/** @var array<string, mixed> */
	private array $config = [];
	/** @var array<string, mixed> */
	private array $messages = [];
	/** @var array<string, mixed> */
	private array $kits = [];
	/** @var array<string, mixed> */
	private array $arenas = [];
	/** @var array<string, mixed> */
	private array $scoreboard = [];
	/** @var array<string, mixed> */
	private array $ranks = [];
	/** @var array<string, mixed> */
	private array $settings = [];

	/**
	 * @param array<string, string> $resourceFiles Map of logical name => absolute path
	 */
	public function __construct(
		private readonly string $dataFolder,
		private readonly array $resourceFiles = []
	){
		if(!is_dir($this->dataFolder) && !@mkdir($this->dataFolder, 0775, true) && !is_dir($this->dataFolder)){
			throw new RuntimeException("Failed to create data folder: {$this->dataFolder}");
		}
		$this->reloadAll();
	}

	public function reloadAll() : void{
		$this->config = $this->loadYamlFile("config.yml");
		$this->messages = $this->loadYamlFile("messages.yml");
		$this->kits = $this->loadYamlFile("kits.yml");
		$this->arenas = $this->loadYamlFile("arenas.yml");
		$this->scoreboard = $this->loadYamlFile("scoreboard.yml");
		$this->ranks = $this->loadYamlFile("ranks.yml");
		$this->settings = $this->loadYamlFile("settings.yml");
	}

	/**
	 * @return array<string, mixed>
	 */
	private function loadYamlFile(string $filename) : array{
		$target = rtrim($this->dataFolder, "/\\") . DIRECTORY_SEPARATOR . $filename;
		$defaults = [];
		if(isset($this->resourceFiles[$filename]) && is_file($this->resourceFiles[$filename])){
			$parsedDefaults = @yaml_parse_file($this->resourceFiles[$filename]);
			if(is_array($parsedDefaults)){
				$defaults = $parsedDefaults;
			}
		}
		if(!is_file($target)){
			$dir = dirname($target);
			if(!is_dir($dir)){
				@mkdir($dir, 0775, true);
			}
			if(!empty($defaults)){
				@yaml_emit_file($target, $defaults, YAML_UTF8_ENCODING);
			}
			return $defaults;
		}
		$parsed = @yaml_parse_file($target);
		if(!is_array($parsed)){
			return $defaults;
		}
		// Keep user overrides intact while filling newly added default keys (never clobber arenas/kits user maps).
		if($filename === "arenas.yml" || $filename === "kits.yml"){
			return $parsed;
		}
		return array_replace_recursive($defaults, $parsed);
	}

	public function saveYaml(string $filename, array $data) : bool{
		$target = rtrim($this->dataFolder, "/\\") . DIRECTORY_SEPARATOR . $filename;
		$tmp = $target . ".tmp";
		if(@yaml_emit_file($tmp, $data, YAML_UTF8_ENCODING) !== true){
			return false;
		}
		if(!@rename($tmp, $target)){
			if(!@copy($tmp, $target)){
				@unlink($tmp);
				return false;
			}
			@unlink($tmp);
		}
		match ($filename) {
			"config.yml" => $this->config = $data,
			"messages.yml" => $this->messages = $data,
			"kits.yml" => $this->kits = $data,
			"arenas.yml" => $this->arenas = $data,
			"scoreboard.yml" => $this->scoreboard = $data,
			"ranks.yml" => $this->ranks = $data,
			"settings.yml" => $this->settings = $data,
			default => null,
		};
		return true;
	}

	/** @return array<string, mixed> */
	public function getConfig() : array{ return $this->config; }
	/** @return array<string, mixed> */
	public function getMessages() : array{ return $this->messages; }
	/** @return array<string, mixed> */
	public function getKits() : array{ return $this->kits; }
	/** @return array<string, mixed> */
	public function getArenas() : array{ return $this->arenas; }
	/** @return array<string, mixed> */
	public function getScoreboard() : array{ return $this->scoreboard; }
	/** @return array<string, mixed> */
	public function getRanks() : array{ return $this->ranks; }
	/** @return array<string, mixed> */
	public function getSettings() : array{ return $this->settings; }

	public function setConfigValue(string $dottedPath, mixed $value) : void{
		$parts = explode(".", $dottedPath);
		$ref =& $this->config;
		foreach($parts as $part){
			if(!isset($ref[$part]) || !is_array($ref[$part])){
				$ref[$part] = [];
			}
			$ref =& $ref[$part];
		}
		$ref = $value;
		$this->saveYaml("config.yml", $this->config);
	}

	public function getString(string $path, string $default = "") : string{
		$v = $this->resolve($this->config, $path);
		return is_string($v) ? $v : $default;
	}

	public function getInt(string $path, int $default = 0) : int{
		$v = $this->resolve($this->config, $path);
		if(is_int($v)){
			return $v;
		}
		return is_numeric($v) ? (int) $v : $default;
	}

	public function getFloat(string $path, float $default = 0.0) : float{
		$v = $this->resolve($this->config, $path);
		if(is_float($v) || is_int($v)){
			return (float) $v;
		}
		return is_numeric($v) ? (float) $v : $default;
	}

	public function getBool(string $path, bool $default = false) : bool{
		$v = $this->resolve($this->config, $path);
		return is_bool($v) ? $v : $default;
	}

	/** @return array<mixed> */
	public function getArray(string $path, array $default = []) : array{
		$v = $this->resolve($this->config, $path);
		return is_array($v) ? $v : $default;
	}

	/**
	 * @param array<string, mixed> $source
	 */
	public function resolve(array $source, string $dottedPath) : mixed{
		$current = $source;
		foreach(explode(".", $dottedPath) as $segment){
			if(!is_array($current) || !array_key_exists($segment, $current)){
				return null;
			}
			$current = $current[$segment];
		}
		return $current;
	}
}
