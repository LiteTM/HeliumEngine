<?php
declare(strict_types=1);

namespace HeliumPlus\spectator;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\duel\DuelMatch;
use HeliumPlus\player\LobbyService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use pocketmine\entity\Location;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;

final class SpectatorService{
	public function __construct(
		private readonly Server $server,
		private readonly SessionManager $sessionManager,
		private readonly LobbyService $lobbyService,
		private readonly MessageService $messages,
		private readonly SpectatorHotbar $hotbar,
	){
	}

	public function startSpectating(Player $spectator, DuelMatch $match, DuelManager $duelManager) : bool{
		$specUuid = $spectator->getUniqueId()->toString();
		if($match->hasParticipant($specUuid)){
			$this->messages->send($spectator, "duel.spectate-disabled");
			return false;
		}
		$session = $this->sessionManager->get($specUuid);
		if($session === null || !$this->sessionManager->canTransition($session, SessionState::SPECTATING)){
			$this->messages->send($spectator, "general.invalid-state", ["state" => $session?->getState()->getDisplayName() ?? "Unknown"]);
			return false;
		}

		// Leave previous spectated match cleanly if switching.
		$prevMatchId = $session->getSpectatingMatchId();
		if($prevMatchId !== null){
			$duelManager->getMatch($prevMatchId)?->removeSpectator($specUuid);
		}

		$world = $this->server->getWorldManager()->getWorldByName($match->arena->worldName);
		if($world === null){
			$this->messages->send($spectator, "general.world-missing", ["world" => $match->arena->worldName]);
			return false;
		}

		$match->addSpectator($specUuid);
		$session->setSpectatingMatchId($match->id);
		$this->sessionManager->transition($session, SessionState::SPECTATING);

		$spectator->setGamemode(GameMode::ADVENTURE);
		$spectator->setInvisible(true);
		$spectator->setNameTagVisible(false);
		$spectator->setNameTagAlwaysVisible(false);
		$spectator->setHasBlockCollision(false);
		$spectator->setAllowFlight(true);
		$spectator->setFlying(true);
		$spectator->extinguish(0);
		$spectator->getEffects()->clear();
		$spectator->setHealth((float) $spectator->getMaxHealth());
		$this->hotbar->giveHotbar($spectator);

		$spawn = $match->arena->spectatorSpawn ?? $match->arena->spawn1;
		if($spawn !== null){
			$spectator->teleport(new Location($spawn["x"], $spawn["y"] + 2.0, $spawn["z"], $world, $spawn["yaw"], $spawn["pitch"]));
		}

		// Hide spectator from all participants and show participants to spectator.
		foreach($this->server->getOnlinePlayers() as $other){
			if($other->getUniqueId()->equals($spectator->getUniqueId())){
				continue;
			}
			if($match->hasParticipant($other->getUniqueId()->toString())){
				$spectator->showPlayer($other);
				$other->hidePlayer($spectator);
			}else{
				$other->hidePlayer($spectator);
			}
		}

		$this->messages->send($spectator, "duel.spectate-started", [
			"player" => $match->getFirstParticipantName(),
			"kit" => $match->kit->displayName,
		]);
		return true;
	}

	public function stopSpectating(Player $spectator, DuelManager $duelManager, bool $silent = false) : void{
		$specUuid = $spectator->getUniqueId()->toString();
		$session = $this->sessionManager->get($specUuid);
		if($session === null || $session->getState() !== SessionState::SPECTATING){
			return;
		}
		$matchId = $session->getSpectatingMatchId();
		if($matchId !== null){
			$duelManager->getMatch($matchId)?->removeSpectator($specUuid);
		}
		$this->lobbyService->sendToLobby($spectator, true);
		if(!$silent){
			$this->messages->send($spectator, "duel.spectate-stopped");
		}
	}

	public function teleportToParticipant(Player $spectator, string $targetUuid, DuelMatch $match) : void{
		if(!$match->hasParticipant($targetUuid)){
			return;
		}
		try{
			$target = $this->server->getPlayerByUUID(Uuid::fromString($targetUuid));
		}catch(\InvalidArgumentException){
			return;
		}
		if($target !== null && $target->isOnline()){
			$spectator->teleport($target->getLocation());
		}
	}
}
