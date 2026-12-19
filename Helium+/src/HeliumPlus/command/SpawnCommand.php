<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorService;
use pocketmine\command\CommandSender;

final class SpawnCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly LobbyService $lobbyService,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly SpectatorService $spectatorService,
	){
		parent::__construct("spawn", "Return to the Helium+ lobby spawn", "/spawn", "heliumplus.command.spawn", $messages, ["hub", "lobby"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$uuid = $player->getUniqueId()->toString();
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			$this->lobbyService->sendToLobby($player, true);
			return true;
		}
		if($session->isInDuel()){
			$this->messages->send($player, "general.invalid-state", ["state" => "Duel"]);
			return true;
		}
		if($session->isInFfa()){
			$this->ffaManager->leave($player, false);
			return true;
		}
		if($session->isQueued()){
			$this->matchmakingManager->dequeue($uuid, true);
		}
		if($session->isSpectating()){
			$this->spectatorService->stopSpectating($player, $this->duelManager, true);
		}
		$this->lobbyService->sendToLobby($player, true);
		$this->messages->send($player, "general.teleported-spawn");
		return true;
	}
}
