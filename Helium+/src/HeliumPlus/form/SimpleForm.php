<?php
declare(strict_types=1);

namespace HeliumPlus\form;

use Closure;
use pocketmine\player\Player;
use function count;
use function is_int;

final class SimpleForm extends BaseForm{
	/** @var list<string|null> */
	private array $buttonKeys = [];

	public function __construct(string $title = "", string $content = "", ?Closure $onSubmit = null, ?Closure $onClose = null){
		parent::__construct([
			"type" => "form",
			"title" => $title,
			"content" => $content,
			"buttons" => [],
		], $onSubmit, $onClose);
	}

	public function addButton(string $text, ?string $key = null, int $imageType = -1, string $imagePath = "") : self{
		$button = ["text" => $text];
		if($imageType === 0 || $imageType === 1){
			$button["image"] = [
				"type" => $imageType === 0 ? "path" : "url",
				"data" => $imagePath,
			];
		}
		$this->data["buttons"][] = $button;
		$this->buttonKeys[] = $key;
		return $this;
	}

	protected function processResponse(Player $player, mixed $data) : void{
		if(!is_int($data) || $data < 0 || $data >= count($this->buttonKeys)){
			return;
		}
		if($this->onSubmit !== null){
			($this->onSubmit)($player, $data, $this->buttonKeys[$data]);
		}
	}
}
