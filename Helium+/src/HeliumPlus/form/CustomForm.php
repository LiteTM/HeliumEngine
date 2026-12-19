<?php
declare(strict_types=1);

namespace HeliumPlus\form;

use Closure;
use pocketmine\player\Player;
use function array_values;
use function count;
use function is_array;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;

final class CustomForm extends BaseForm{
	/** @var list<array{key: string, type: string}> */
	private array $elements = [];

	public function __construct(string $title = "", ?Closure $onSubmit = null, ?Closure $onClose = null){
		parent::__construct([
			"type" => "custom_form",
			"title" => $title,
			"content" => [],
		], $onSubmit, $onClose);
	}

	public function addLabel(string $text) : self{
		$this->data["content"][] = ["type" => "label", "text" => $text];
		$this->elements[] = ["key" => "", "type" => "label"];
		return $this;
	}

	public function addToggle(string $key, string $text, bool $default = false) : self{
		$this->data["content"][] = [
			"type" => "toggle",
			"text" => $text,
			"default" => $default,
		];
		$this->elements[] = ["key" => $key, "type" => "toggle"];
		return $this;
	}

	public function addInput(string $key, string $text, string $placeholder = "", string $default = "") : self{
		$this->data["content"][] = [
			"type" => "input",
			"text" => $text,
			"placeholder" => $placeholder,
			"default" => $default,
		];
		$this->elements[] = ["key" => $key, "type" => "input"];
		return $this;
	}

	/**
	 * @param list<string> $options
	 */
	public function addDropdown(string $key, string $text, array $options, int $default = 0) : self{
		$opts = array_values($options);
		$clampedDefault = empty($opts) ? 0 : max(0, min($default, count($opts) - 1));
		$this->data["content"][] = [
			"type" => "dropdown",
			"text" => $text,
			"options" => $opts,
			"default" => $clampedDefault,
		];
		$this->elements[] = ["key" => $key, "type" => "dropdown"];
		return $this;
	}

	public function addSlider(string $key, string $text, float $min, float $max, float $step = 1.0, ?float $default = null) : self{
		$this->data["content"][] = [
			"type" => "slider",
			"text" => $text,
			"min" => $min,
			"max" => $max,
			"step" => $step,
			"default" => $default ?? $min,
		];
		$this->elements[] = ["key" => $key, "type" => "slider"];
		return $this;
	}

	protected function processResponse(Player $player, mixed $data) : void{
		if(!is_array($data)){
			return;
		}
		$parsed = [];
		foreach($this->elements as $index => $meta){
			if($meta["key"] === "" || $meta["type"] === "label"){
				continue;
			}
			$val = $data[$index] ?? null;
			$valid = match ($meta["type"]) {
				"toggle" => is_bool($val),
				"input" => is_string($val),
				"dropdown" => is_int($val),
				"slider" => is_numeric($val),
				default => false,
			};
			if(!$valid){
				return;
			}
			$parsed[$meta["key"]] = $meta["type"] === "slider" ? (float) $val : $val;
		}
		if($this->onSubmit !== null){
			($this->onSubmit)($player, $parsed);
		}
	}
}
