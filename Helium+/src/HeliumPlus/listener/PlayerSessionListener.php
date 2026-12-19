<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\arena\ArenaSetupWizard;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\party\PartyManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\ranking\SeasonManager;
use HeliumPlus\scoreboard\ScoreboardService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorService;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\player\PlayerRespawnEvent;
use pocketmine\event\player\PlayerToggleFlightEvent;
use pocketmine\player\chat\LegacyRawChatFormatter;
use function str_replace;
use function strtolower;

final class PlayerSessionListener implements Listener{
	public function __construct(
		private readonly ConfigManager $configManager,
		private readonly SessionManager $sessionManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly SeasonManager $seasonManager,
		private readonly RankingManager $rankingManager,
		private readonly LobbyService $lobbyService,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly PartyManager $partyManager,
		private readonly SpectatorService $spectatorService,
		private readonly ScoreboardService $scoreboardService,
		private readonly CombatTracker $combatTracker,
		private readonly ArenaSetupWizard $setupWizard,
	){
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		$player = $event->getPlayer();
		$uuid = strtolower($player->getUniqueId()->toString());

		$data = $this->dataRepository->load($uuid, $player->getName());
		$this->seasonManager->syncPlayerSeason($data);
		$this->sessionManager->create($uuid, $player->getName());

		// Resume active match if player reconnected inside the grace window.
		if($this->duelManager->tryReconnect($player)){
			$this->scoreboardService->updatePlayer($player);
			return;
		}

		$this->lobbyService->sendToLobby($player, true);
		$this->scoreboardService->updatePlayer($player);
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		$uuid = strtolower($player->getUniqueId()->toString());

		$this->matchmakingManager->dequeue($uuid, false);
		$this->duelManager->handleDisconnect($player);
		$this->ffaManager->handleDisconnect($player);
		$this->spectatorService->stopSpectating($player, $this->duelManager, true);
		$this->partyManager->leave($uuid, false);
		$this->setupWizard->clear($uuid);
		$this->combatTracker->removePlayer($uuid);
		$this->scoreboardService->forget($uuid);
		$this->sessionManager->remove($uuid);
		$this->dataRepository->saveAndUnload($uuid);
	}

	public function onRespawn(PlayerRespawnEvent $event) : void{
		$player = $event->getPlayer();
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || $session->isInLobby() || $session->isQueued()){
			$spawn = $this->lobbyService->getLobbySpawn();
			if($spawn !== null){
				$event->setRespawnPosition($spawn);
			}
			$this->lobbyService->sendToLobby($player, false);
		}
	}

	public function onToggleFlight(PlayerToggleFlightEvent $event) : void{
		$player = $event->getPlayer();
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null){
			return;
		}
		if($session->isSpectating()){
			return;
		}
		if($session->isInLobby() || $session->isQueued()){
			if($this->lobbyService->isInStaffMode($player->getUniqueId()->toString())){
				return;
			}
			if($player->hasPermission("heliumplus.admin") && $player->isCreative()){
				return;
			}
			$event->cancel();
			$this->lobbyService->tryDoubleJump($player);
		}
	}

	public function onChat(PlayerChatEvent $event) : void{
		if(!$this->configManager->getBool("chat.format-enabled", false)){
			return;
		}
		$player = $event->getPlayer();
		$data = $this->dataRepository->getLoaded($player->getUniqueId()->toString());
		$elo = $data?->globalElo ?? $this->rankingManager->getStartingElo();
		$division = $this->rankingManager->getDivisionForElo($elo)->name;
		$format = $this->configManager->getString("chat.format", "§8[§f{division}§8] §7{player}§8: §f{message}");
		$rendered = str_replace(["{division}", "{player}", "{message}"], [$division, "{%0}", "{%1}"], $format);
		$event->setFormatter(new LegacyRawChatFormatter($rendered));
	}
}
