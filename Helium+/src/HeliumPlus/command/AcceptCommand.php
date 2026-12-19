<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use pocketmine\command\CommandSender;

final class AcceptCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly DuelManager $duelManager,
	){
		parent::__construct("accept", "Accept an incoming duel request", "/accept [player]", "heliumplus.command.accept", $messages);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$this->duelManager->acceptRequest($player, $args[0] ?? null);
		return true;
	}
}
