<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use pocketmine\command\CommandSender;

final class RematchCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly DuelManager $duelManager,
	){
		parent::__construct("rematch", "Request a rematch with your last opponent", "/rematch", "heliumplus.command.rematch", $messages);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$this->duelManager->requestRematch($player);
		return true;
	}
}
