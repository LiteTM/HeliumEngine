<?php
declare(strict_types=1);

namespace HeliumPlus\staff;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorService;
use HeliumPlus\util\SoundUtil;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\Server;
use function array_keys;
use function count;
use function strtolower;

/**
 * Manages Staff Mode state, vanish visibility, and player freezing without storing stale Player references.
 */
final class StaffService{
	/** @var array<string, true> uuid => active staff mode */
	private array $activeStaff = [];
	/** @var array<string, true> uuid => vanished from non-staff */
	private array $vanished = [];
	/** @var array<string, string> frozenPlayerUuid => frozenByStaffName */
	private array $frozen = [];

	public function __construct(
		private readonly Server $server,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly LobbyService $lobbyService,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly SpectatorService $spectatorService,
		private readonly StaffHotbar $hotbar,
		private readonly SoundUtil $soundUtil,
	){
	}

	public function isInStaffMode(string $uuid) : bool{
		return isset($this->activeStaff[strtolower($uuid)]);
	}

	public function isVanished(string $uuid) : bool{
		return isset($this->vanished[strtolower($uuid)]);
	}

	public function isFrozen(string $uuid) : bool{
		return isset($this->frozen[strtolower($uuid)]);
	}

	public function getFrozenBy(string $uuid) : ?string{
		return $this->frozen[strtolower($uuid)] ?? null;
	}

	/**
	 * @return list<string>
	 */
	public function getFrozenUuids() : array{
		return array_keys($this->frozen);
	}

	/**
	 * @return list<string>
	 */
	public function getStaffUuids() : array{
		return array_keys($this->activeStaff);
	}

	public function getStaffCount() : int{
		return count($this->activeStaff);
	}

	public function getFrozenCount() : int{
		return count($this->frozen);
	}

	public function toggleStaffMode(Player $player) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		if($this->isInStaffMode($uuid)){
			$this->disableStaffMode($player);
			return false;
		}
		$this->enableStaffMode($player);
		return true;
	}

	public function enableStaffMode(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session !== null){
			if($session->isQueued()){
				$this->matchmakingManager->dequeue($uuid, true);
			}
			if($session->isInFfa()){
				$this->ffaManager->leave($player, true);
			}
			if($session->isSpectating()){
				$this->spectatorService->stopSpectating($player, $this->duelManager, true);
			}
			if($session->isInDuel()){
				$this->messages->sendRaw($player, "Leave your active duel before entering Staff Mode.");
				return;
			}
			$this->sessionManager->forceLobby($session);
		}

		$this->activeStaff[$uuid] = true;
		$this->vanished[$uuid] = true;

		$player->setGamemode(GameMode::ADVENTURE);
		$player->setAllowFlight(true);
		$player->setFlying(true);
		$player->setHealth((float) $player->getMaxHealth());
		$player->setAbsorption(0.0);
		$player->extinguish(0);
		$player->resetFallDistance();
		$player->getEffects()->clear();
		$this->hotbar->giveHotbar($player, true);
		$this->applyVanishVisibility($player);

		$this->soundUtil->playSuccess($player);
		$this->messages->sendRaw($player, "Staff mode §fenabled §7(Vanish: §fON§7).");
	}

	public function reapplyStaffState(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(!$this->isInStaffMode($uuid)){
			return;
		}
		$vanished = isset($this->vanished[$uuid]);
		$player->setGamemode(GameMode::ADVENTURE);
		$player->setAllowFlight(true);
		$player->setFlying(true);
		$player->setHasBlockCollision(true);
		$player->setNoClientPredictions(false);
		$player->setHealth((float) $player->getMaxHealth());
		$player->setAbsorption(0.0);
		$player->extinguish(0);
		$player->resetFallDistance();
		$player->getEffects()->clear();
		$this->hotbar->giveHotbar($player, $vanished);
		if($vanished){
			$this->applyVanishVisibility($player);
		}else{
			$this->restoreVisibilityOf($player);
		}
	}

	public function disableStaffMode(Player $player, bool $silent = false) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(!$this->isInStaffMode($uuid)){
			return;
		}
		unset($this->activeStaff[$uuid], $this->vanished[$uuid]);
		$this->lobbyService->sendToLobby($player, false);
		$this->restoreVisibilityOf($player);
		if(!$silent){
			$this->soundUtil->playClick($player);
			$this->messages->sendRaw($player, "Staff mode §fdisabled§7.");
		}
	}

	public function toggleVanish(Player $player) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(!$this->isInStaffMode($uuid)){
			return false;
		}
		if(isset($this->vanished[$uuid])){
			unset($this->vanished[$uuid]);
			$vanished = false;
			$this->restoreVisibilityOf($player);
		}else{
			$this->vanished[$uuid] = true;
			$vanished = true;
			$this->applyVanishVisibility($player);
		}
		$this->hotbar->giveHotbar($player, $vanished);
		$this->soundUtil->playClick($player);
		$this->messages->sendRaw($player, "Vanish set to §f" . ($vanished ? "ON" : "OFF") . "§7.");
		return $vanished;
	}

	public function applyVanishVisibility(Player $staff) : void{
		$staffUuid = strtolower($staff->getUniqueId()->toString());
		if(!isset($this->vanished[$staffUuid])){
			return;
		}
		$staff->setInvisible(true);
		$staff->setNameTagVisible(false);
		$staff->setNameTagAlwaysVisible(false);
		foreach($this->server->getOnlinePlayers() as $other){
			if($other->getUniqueId()->equals($staff->getUniqueId())){
				continue;
			}
			$otherUuid = strtolower($other->getUniqueId()->toString());
			if($this->isInStaffMode($otherUuid) || $other->hasPermission("heliumplus.command.staff") || $other->hasPermission("heliumplus.admin")){
				$other->showPlayer($staff);
			}else{
				$other->hidePlayer($staff);
			}
		}
	}

	public function applyVanishedToNewViewer(Player $viewer) : void{
		$viewerIsStaff = $viewer->hasPermission("heliumplus.command.staff") || $viewer->hasPermission("heliumplus.admin");
		foreach($this->server->getOnlinePlayers() as $online){
			if($online->getUniqueId()->equals($viewer->getUniqueId())){
				continue;
			}
			if($this->isVanished($online->getUniqueId()->toString()) && !$viewerIsStaff){
				$viewer->hidePlayer($online);
			}
		}
	}

	public function restoreVisibilityOf(Player $staff) : void{
		$staff->setInvisible(false);
		$staff->setNameTagVisible(true);
		$staff->setNameTagAlwaysVisible(true);
		foreach($this->server->getOnlinePlayers() as $other){
			if(!$other->getUniqueId()->equals($staff->getUniqueId())){
				$other->showPlayer($staff);
			}
		}
		$this->lobbyService->refreshOthersVisibilityOf($staff);
	}

	public function toggleFreeze(Player $staff, Player $target) : bool{
		if($staff->getUniqueId()->equals($target->getUniqueId())){
			$this->messages->sendRaw($staff, "You cannot freeze yourself.");
			return false;
		}
		$targetUuid = strtolower($target->getUniqueId()->toString());
		if(isset($this->frozen[$targetUuid])){
			$this->unfreeze($target, $staff->getName());
			$this->messages->sendRaw($staff, "Unfroze §f{$target->getName()}§7.");
			$this->soundUtil->playClick($staff);
			return false;
		}
		$this->freeze($target, $staff->getName());
		$this->messages->sendRaw($staff, "Froze §f{$target->getName()}§7.");
		$this->soundUtil->playCountdown($staff, true);
		return true;
	}

	public function freeze(Player $target, string $staffName) : void{
		$uuid = strtolower($target->getUniqueId()->toString());
		$this->frozen[$uuid] = $staffName;
		$target->setNoClientPredictions(true);
		$target->sendTitle("§fFROZEN", "§7Do not log out", 5, 80, 10);
		$this->messages->sendRaw($target, "You have been §ffrozen §7by §f{$staffName}§7. Do not log out.");
	}

	public function unfreeze(Player $target, string $staffName = "Staff") : void{
		$uuid = strtolower($target->getUniqueId()->toString());
		if(!isset($this->frozen[$uuid])){
			return;
		}
		unset($this->frozen[$uuid]);
		$target->setNoClientPredictions(false);
		$target->sendTitle("§fUNFROZEN", "§7You may move again", 2, 30, 5);
		$this->messages->sendRaw($target, "You have been §funfrozen §7by §f{$staffName}§7.");
	}

	public function handleDisconnect(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(isset($this->frozen[$uuid])){
			unset($this->frozen[$uuid]);
			$alert = "§8[§fStaff§8] §f{$player->getName()} §7disconnected while §ffrozen§7!";
			$this->broadcastToStaff($alert);
		}
		unset($this->activeStaff[$uuid], $this->vanished[$uuid]);
	}

	public function broadcastToStaff(string $message) : void{
		foreach($this->server->getOnlinePlayers() as $online){
			if($this->isInStaffMode($online->getUniqueId()->toString()) || $online->hasPermission("heliumplus.command.staff") || $online->hasPermission("heliumplus.admin")){
				$online->sendMessage($message);
			}
		}
	}

	public function shutdownAll() : void{
		foreach($this->server->getOnlinePlayers() as $player){
			$uuid = strtolower($player->getUniqueId()->toString());
			if(isset($this->frozen[$uuid])){
				$player->setNoClientPredictions(false);
			}
			if(isset($this->activeStaff[$uuid])){
				unset($this->activeStaff[$uuid], $this->vanished[$uuid]);
				$this->lobbyService->sendToLobby($player, false);
				$this->restoreVisibilityOf($player);
			}
		}
		$this->activeStaff = [];
		$this->vanished = [];
		$this->frozen = [];
	}
}
