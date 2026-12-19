<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\duel\DuelManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\player\LobbyItemService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorHotbar;
use HeliumPlus\spectator\SpectatorService;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\item\Item;
use pocketmine\player\Player;
use function microtime;
use function strtolower;

/**
 * Handles both mobile and desktop interactions with Lobby and Spectator hotbar items
 * using reliable internal NBT tags rather than custom names.
 */
final class LobbyInteractListener implements Listener{
	/** @var array<string, int> uuid => last interaction ms (prevents duplicate open on Interact + ItemUse) */
	private array $cooldowns = [];

	public function __construct(
		private readonly SessionManager $sessionManager,
		private readonly LobbyItemService $lobbyItemService,
		private readonly SpectatorHotbar $spectatorHotbar,
		private readonly SpectatorService $spectatorService,
		private readonly DuelManager $duelManager,
		private readonly FormFactory $formFactory,
		private readonly \HeliumPlus\data\PlayerDataRepository $dataRepository,
	){
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		unset($this->cooldowns[strtolower($event->getPlayer()->getUniqueId()->toString())]);
	}

	public function onItemUse(PlayerItemUseEvent $event) : void{
		$player = $event->getPlayer();
		$item = $event->getItem();
		if($this->handleSpecialItem($player, $item)){
			$event->cancel();
		}
	}

	public function onInteract(PlayerInteractEvent $event) : void{
		$player = $event->getPlayer();
		$item = $event->getItem();
		if($this->handleSpecialItem($player, $item)){
			$event->cancel();
		}
	}

	private function handleSpecialItem(Player $player, Item $item) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return false;
		}

		// Spectator hotbar items.
		$specId = $this->spectatorHotbar->identify($item);
		if($specId !== null){
			if(!$this->acquireDebounce($uuid)){
				return true;
			}
			if($specId === SpectatorHotbar::ID_TELEPORT){
				$this->formFactory->openSpectatorTeleportMenu($player);
			}elseif($specId === SpectatorHotbar::ID_LEAVE){
				$this->spectatorService->stopSpectating($player, $this->duelManager);
			}
			return true;
		}

		// Lobby hotbar items.
		$lobbyId = $this->lobbyItemService->identify($item);
		if($lobbyId === null){
			return false;
		}
		if(!$session->isInLobby() && !$session->isQueued()){
			return true;
		}
		if(!$this->acquireDebounce($uuid)){
			return true;
		}

		switch($lobbyId){
			case LobbyItemService::ID_UNRANKED:
				$this->formFactory->openQueueMenu($player, false);
				break;
			case LobbyItemService::ID_RANKED:
				$this->formFactory->openQueueMenu($player, true);
				break;
			case LobbyItemService::ID_FFA:
				$this->formFactory->openFfaMenu($player);
				break;
			case LobbyItemService::ID_STATS:
				$data = $this->dataRepository->getLoaded($uuid);
				if($data !== null){
					$this->formFactory->openStatsMenu($player, $data);
				}
				break;
			case LobbyItemService::ID_SETTINGS:
				$this->formFactory->openSettingsMenu($player);
				break;
		}
		return true;
	}

	private function acquireDebounce(string $uuid) : bool{
		$nowMs = (int) (microtime(true) * 1000);
		$last = $this->cooldowns[$uuid] ?? 0;
		if(($nowMs - $last) < 250){
			return false;
		}
		$this->cooldowns[$uuid] = $nowMs;
		return true;
	}
}
