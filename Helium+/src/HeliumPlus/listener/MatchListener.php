<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\arena\ArenaManager;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\duel\MatchState;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\kit\WinCondition;
use HeliumPlus\player\LobbyService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\player\Player;
use function strtolower;

final class MatchListener implements Listener{
	public function __construct(
		private readonly ConfigManager $configManager,
		private readonly SessionManager $sessionManager,
		private readonly LobbyService $lobbyService,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly ArenaManager $arenaManager,
		private readonly CombatTracker $combatTracker,
	){
	}

	public function onMove(PlayerMoveEvent $event) : void{
		$player = $event->getPlayer();
		$to = $event->getTo();
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return;
		}
		$state = $session->getState();

		// Lobby / Queue void rescue.
		if($state === SessionState::LOBBY || $state === SessionState::QUEUED){
			if($to->y < $this->lobbyService->getVoidY()){
				$this->lobbyService->sendToLobby($player, true);
			}
			return;
		}

		// Duel boundary, Sumo elimination, and Bridge goal detection.
		if($state === SessionState::DUEL){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match === null || $match->getState() !== MatchState::PLAYING){
				return;
			}
			$arena = $match->arena;

			if($match->kit->winCondition === WinCondition::SUMO_OUT){
				if($to->y < $arena->minY || ($arena->bounds !== null && !$arena->isInsideBounds($to->x, $to->y, $to->z, 1.0))){
					$this->duelManager->handleElimination($match, $uuid);
				}
				return;
			}

			if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
				$team = $match->getTeam($uuid);
				// Team 0 scores in goal 2; Team 1 scores in goal 1.
				$targetGoal = $team === 0 ? 2 : 1;
				if($arena->isInsideGoal($targetGoal, $to->x, $to->y, $to->z)){
					$this->duelManager->handleBridgeGoal($player, $match);
					return;
				}
				if($to->y < $arena->minY){
					$this->duelManager->respawnInBridge($player, $match);
				}
				return;
			}

			if($to->y < $arena->minY){
				$this->duelManager->handleElimination($match, $uuid);
			}
			return;
		}

		// FFA void elimination & boundary enforcement.
		if($state === SessionState::FFA){
			$arenaId = $session->getFfaArenaId();
			$arena = $arenaId !== null ? $this->arenaManager->get($arenaId) : null;
			if($arena === null){
				return;
			}
			$voidY = $arena->minY;
			if($to->y < $voidY){
				$killer = $this->combatTracker->getLastAttacker($uuid, (float) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
				$this->ffaManager->handleDeath($player, $arena, $killer);
				return;
			}
			if($arena->bounds !== null && !$arena->isInsideBounds($to->x, $to->y, $to->z, 2.0)){
				$this->ffaManager->respawnPlayer($player, $arena, false);
			}
		}
	}

	public function onDeath(PlayerDeathEvent $event) : void{
		$player = $event->getPlayer();
		$event->setDrops([]);
		$event->setXpDropAmount(0);
		$event->setDeathMessage("");

		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return;
		}
		if($session->isInDuel()){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match !== null){
				$this->duelManager->handleElimination($match, $uuid);
			}
		}elseif($session->isInFfa()){
			$arenaId = $session->getFfaArenaId();
			$arena = $arenaId !== null ? $this->arenaManager->get($arenaId) : null;
			if($arena !== null){
				$killer = $this->combatTracker->getLastAttacker($uuid, (float) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
				$this->ffaManager->handleDeath($player, $arena, $killer);
			}
		}
	}

	public function onTeleport(EntityTeleportEvent $event) : void{
		$entity = $event->getEntity();
		if(!($entity instanceof Player)){
			return;
		}
		$session = $this->sessionManager->get($entity->getUniqueId()->toString());
		if($session === null || !$session->isInDuel()){
			return;
		}
		$match = $this->duelManager->getMatchOf($entity->getUniqueId()->toString());
		if($match === null || !$match->getState()->isCombatActive()){
			return;
		}
		$to = $event->getTo();
		// Prevent ender-pearling outside an arena's world or defined boundaries.
		if($to->getWorld()->getFolderName() !== $match->arena->worldName){
			$event->cancel();
			return;
		}
		if($match->arena->bounds !== null && !$match->arena->isInsideBounds($to->x, $to->y, $to->z, 1.5)){
			// Allow plugin-driven respawns directly to configured arena spawns.
			$isSpawn = false;
			foreach([$match->arena->spawn1, $match->arena->spawn2] as $spawn){
				if($spawn !== null && abs($to->x - $spawn["x"]) < 0.5 && abs($to->y - $spawn["y"]) < 0.5 && abs($to->z - $spawn["z"]) < 0.5){
					$isSpawn = true;
					break;
				}
			}
			if(!$isSpawn){
				$event->cancel();
			}
		}
	}
}
