<?php
declare(strict_types=1);

namespace HeliumPlus\form;

use Closure;
use pocketmine\form\Form;
use pocketmine\player\Player;

abstract class BaseForm implements Form{
	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		protected array $data,
		protected readonly ?Closure $onSubmit = null,
		protected readonly ?Closure $onClose = null,
	){
	}

	public function handleResponse(Player $player, $data) : void{
		if($data === null){
			if($this->onClose !== null){
				($this->onClose)($player);
			}
			return;
		}
		$this->processResponse($player, $data);
	}

	abstract protected function processResponse(Player $player, mixed $data) : void;

	/**
	 * @return array<string, mixed>
	 */
	public function jsonSerialize() : array{
		return $this->data;
	}
}
