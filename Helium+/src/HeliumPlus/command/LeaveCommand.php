<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorService;
use pocketmine\command\CommandSender;

final class LeaveCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly SpectatorService $spectatorService,
	){
		parent::__construct("leave", "Leave your current queue, FFA arena, duel, or spectator view", "/leave", "heliumplus.command.leave", $messages, ["quit", "unqueue"]);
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
		if($session === null || $session->isInLobby()){
			$this->messages->send($player, "general.nothing-to-leave");
			return true;
		}
		if($session->isQueued()){
			$entry = $this->matchmakingManager->dequeue($uuid, true);
			$this->messages->send($player, "queue.left", ["kit" => $entry?->kitId ?? "queue"]);
			return true;
		}
		if($session->isInFfa()){
			$this->ffaManager->leave($player, false);
			return true;
		}
		if($session->isSpectating()){
			$this->spectatorService->stopSpectating($player, $this->duelManager);
			return true;
		}
		if($session->isInDuel()){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match !== null){
				$this->duelManager->handleElimination($match, $uuid);
				$this->messages->send($player, "general.left-current");
			}
			return true;
		}
		return true;
	}
}
