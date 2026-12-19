<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\spectator\SpectatorService;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class SpectateCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly DuelManager $duelManager,
		private readonly SpectatorService $spectatorService,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("spectate", "Spectate an active duel match", "/spectate [player]", "heliumplus.command.spectate", $messages, ["spec"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		if(empty($args)){
			$this->formFactory->openSpectateMenu($player);
			return true;
		}
		$target = $this->server->getPlayerByPrefix($args[0]);
		if($target === null){
			$this->messages->send($player, "general.player-not-found", ["player" => $args[0]]);
			return true;
		}
		$match = $this->duelManager->getMatchOf($target->getUniqueId()->toString());
		if($match === null){
			$this->messages->send($player, "duel.spectate-not-in-match", ["player" => $target->getName()]);
			return true;
		}
		$this->spectatorService->startSpectating($player, $match, $this->duelManager);
		return true;
	}
}
