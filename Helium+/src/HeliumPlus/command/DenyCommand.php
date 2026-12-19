<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use pocketmine\command\CommandSender;

final class DenyCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly DuelManager $duelManager,
	){
		parent::__construct("deny", "Deny an incoming duel request", "/deny [player]", "heliumplus.command.deny", $messages);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$this->duelManager->denyRequest($player, $args[0] ?? null);
		return true;
	}
}
