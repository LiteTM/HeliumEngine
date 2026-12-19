<?php
declare(strict_types=1);

namespace HeliumPlus\form;

use Closure;
use pocketmine\player\Player;
use function is_bool;

final class ModalForm extends BaseForm{
	public function __construct(
		string $title,
		string $content,
		string $button1 = "Confirm",
		string $button2 = "Cancel",
		?Closure $onSubmit = null,
		?Closure $onClose = null,
	){
		parent::__construct([
			"type" => "modal",
			"title" => $title,
			"content" => $content,
			"button1" => $button1,
			"button2" => $button2,
		], $onSubmit, $onClose);
	}

	protected function processResponse(Player $player, mixed $data) : void{
		if(!is_bool($data)){
			return;
		}
		if($this->onSubmit !== null){
			($this->onSubmit)($player, $data);
		}
	}
}
