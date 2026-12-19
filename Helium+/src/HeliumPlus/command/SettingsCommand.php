<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\form\FormFactory;
use pocketmine\command\CommandSender;

final class SettingsCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("settings", "Open personal Helium+ preferences", "/settings", "heliumplus.command.settings", $messages, ["prefs"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$this->formFactory->openSettingsMenu($player);
		return true;
	}
}
