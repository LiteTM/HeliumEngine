<?php
declare(strict_types=1);

namespace HeliumPlus\player;

use Closure;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\util\SoundUtil;
use pocketmine\entity\Location;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\World;
use function microtime;

final class LobbyService{
	/** @var (Closure(string): bool)|null */
	private ?Closure $vanishChecker = null;
	/** @var (Closure(string): bool)|null */
	private ?Closure $staffChecker = null;
	/** @var (Closure(Player): void)|null */
	private ?Closure $staffReapplier = null;

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly SessionManager $sessionManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly LobbyItemService $itemService,
		private readonly SoundUtil $soundUtil,
	){
	}

	/**
	 * @param Closure(string): bool $vanishChecker
	 * @param Closure(string): bool $staffChecker
	 * @param Closure(Player): void $staffReapplier
	 */
	public function setStaffHooks(Closure $vanishChecker, Closure $staffChecker, Closure $staffReapplier) : void{
		$this->vanishChecker = $vanishChecker;
		$this->staffChecker = $staffChecker;
		$this->staffReapplier = $staffReapplier;
	}

	public function isInStaffMode(string $uuid) : bool{
		return $this->staffChecker !== null && ($this->staffChecker)($uuid);
	}

	public function isVanished(string $uuid) : bool{
		return $this->vanishChecker !== null && ($this->vanishChecker)($uuid);
	}

	private function canSeeVanished(Player $viewer) : bool{
		return $this->isInStaffMode($viewer->getUniqueId()->toString())
			|| $viewer->hasPermission("heliumplus.command.staff")
			|| $viewer->hasPermission("heliumplus.admin");
	}

	public function getLobbyWorldName() : string{
		return $this->configManager->getString("lobby.world", "world");
	}

	public function getLobbyWorld() : ?World{
		$name = $this->getLobbyWorldName();
		$wm = $this->server->getWorldManager();
		if(!$wm->isWorldLoaded($name) && $wm->isWorldGenerated($name)){
			$wm->loadWorld($name);
		}
		return $wm->getWorldByName($name) ?? $wm->getDefaultWorld();
	}

	public function getLobbySpawn() : ?Location{
		$world = $this->getLobbyWorld();
		if($world === null){
			return null;
		}
		$cfg = $this->configManager->getArray("lobby.spawn", []);
		$safe = $world->getSafeSpawn();
		$x = isset($cfg["x"]) ? (float) $cfg["x"] : $safe->x;
		$y = isset($cfg["y"]) ? (float) $cfg["y"] : $safe->y;
		$z = isset($cfg["z"]) ? (float) $cfg["z"] : $safe->z;
		$yaw = isset($cfg["yaw"]) ? (float) $cfg["yaw"] : 0.0;
		$pitch = isset($cfg["pitch"]) ? (float) $cfg["pitch"] : 0.0;
		return new Location($x, $y, $z, $world, $yaw, $pitch);
	}

	public function setLobbySpawn(Location $location) : void{
		$this->configManager->setConfigValue("lobby.world", $location->getWorld()->getFolderName());
		$this->configManager->setConfigValue("lobby.spawn", [
			"x" => round($location->x, 3),
			"y" => round($location->y, 3),
			"z" => round($location->z, 3),
			"yaw" => round($location->yaw, 2),
			"pitch" => round($location->pitch, 2),
		]);
	}

	public function getVoidY() : float{
		return $this->configManager->getFloat("lobby.void-y", 0.0);
	}

	public function sendToLobby(Player $player, bool $teleport = true) : void{
		if(!$player->isOnline() || !$player->isConnected()){
			return;
		}
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session !== null){
			$this->sessionManager->forceLobby($session);
		}

		if($teleport){
			$spawn = $this->getLobbySpawn();
			if($spawn !== null){
				$player->teleport($spawn, $spawn->yaw, $spawn->pitch);
			}
		}

		// Preserve Staff Mode hotbar, flight, and vanish state on void rescue, /spawn, or spectate exit.
		if($this->isInStaffMode($player->getUniqueId()->toString()) && $this->staffReapplier !== null){
			($this->staffReapplier)($player);
			return;
		}

		$player->setGamemode(GameMode::ADVENTURE);
		$player->setInvisible(false);
		$player->setNameTagVisible(true);
		$player->setNameTagAlwaysVisible(true);
		$player->setHasBlockCollision(true);
		$player->setNoClientPredictions(false);
		$player->setFlying(false);
		$player->setAllowFlight($this->configManager->getBool("lobby.double-jump.enabled", true));
		$player->setHealth((float) $player->getMaxHealth());
		$player->setAbsorption(0.0);
		$player->extinguish(0);
		$player->resetFallDistance();
		$player->getEffects()->clear();

		$hunger = $player->getHungerManager();
		$hunger->setFood($hunger->getMaxFood());
		$hunger->setSaturation(20.0);
		$hunger->setExhaustion(0.0);

		$player->getXpManager()->setXpAndProgress(0, 0.0);
		$this->itemService->giveLobbyHotbar($player);
		$this->applyVisibilityFor($player);
		$this->refreshOthersVisibilityOf($player);
	}

	public function applyVisibilityFor(Player $viewer) : void{
		$viewerUuid = $viewer->getUniqueId()->toString();
		$viewerSession = $this->sessionManager->get($viewerUuid);
		if($viewerSession === null || $viewerSession->getState() !== SessionState::LOBBY && $viewerSession->getState() !== SessionState::QUEUED){
			return;
		}
		$data = $this->dataRepository->getLoaded($viewerUuid);
		$showOthers = $data === null || $data->getSettings()->isPlayerVisibilityEnabled();

		$viewerCanSeeVanished = $this->canSeeVanished($viewer);
		foreach($this->server->getOnlinePlayers() as $other){
			if($other->getUniqueId()->equals($viewer->getUniqueId())){
				continue;
			}
			$otherUuid = $other->getUniqueId()->toString();
			if($this->isVanished($otherUuid) && !$viewerCanSeeVanished){
				$viewer->hidePlayer($other);
				continue;
			}
			$otherSession = $this->sessionManager->get($otherUuid);
			if($otherSession === null){
				continue;
			}
			if($otherSession->getState() === SessionState::SPECTATING){
				$viewer->hidePlayer($other);
				continue;
			}
			if($otherSession->getState() === SessionState::LOBBY || $otherSession->getState() === SessionState::QUEUED){
				if($showOthers || ($this->isVanished($otherUuid) && $viewerCanSeeVanished)){
					$viewer->showPlayer($other);
				}else{
					$viewer->hidePlayer($other);
				}
			}else{
				// Hide fighters in duels/FFA from lobby players if sharing a world.
				if($other->getWorld() === $viewer->getWorld()){
					$viewer->hidePlayer($other);
				}
			}
		}
	}

	public function refreshOthersVisibilityOf(Player $target) : void{
		$targetSession = $this->sessionManager->get($target->getUniqueId()->toString());
		if($targetSession === null){
			return;
		}
		$targetUuid = $target->getUniqueId()->toString();
		$targetVanished = $this->isVanished($targetUuid);
		foreach($this->server->getOnlinePlayers() as $viewer){
			if($viewer->getUniqueId()->equals($target->getUniqueId())){
				continue;
			}
			$viewerSession = $this->sessionManager->get($viewer->getUniqueId()->toString());
			if($viewerSession === null){
				continue;
			}
			if($viewerSession->getState() !== SessionState::LOBBY && $viewerSession->getState() !== SessionState::QUEUED){
				continue;
			}
			if($targetVanished && !$this->canSeeVanished($viewer)){
				$viewer->hidePlayer($target);
				continue;
			}
			if($targetSession->getState() === SessionState::SPECTATING){
				$viewer->hidePlayer($target);
				continue;
			}
			if($targetSession->getState() === SessionState::LOBBY || $targetSession->getState() === SessionState::QUEUED){
				$vData = $this->dataRepository->getLoaded($viewer->getUniqueId()->toString());
				if($vData === null || $vData->getSettings()->isPlayerVisibilityEnabled() || ($targetVanished && $this->canSeeVanished($viewer))){
					$viewer->showPlayer($target);
				}else{
					$viewer->hidePlayer($target);
				}
			}
		}
	}

	public function isDoubleJumpEnabled() : bool{
		return $this->configManager->getBool("lobby.double-jump.enabled", true);
	}

	public function tryDoubleJump(Player $player) : bool{
		if(!$this->isDoubleJumpEnabled()){
			return false;
		}
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null || ($session->getState() !== SessionState::LOBBY && $session->getState() !== SessionState::QUEUED)){
			return false;
		}
		$nowMs = (int) (microtime(true) * 1000);
		$cooldown = $this->configManager->getInt("lobby.double-jump.cooldown-ms", 1500);
		if(($nowMs - $session->getLastDoubleJumpMs()) < $cooldown){
			return false;
		}
		$session->setLastDoubleJumpMs($nowMs);
		$dir = $player->getDirectionVector();
		$h = $this->configManager->getFloat("lobby.double-jump.horizontal-velocity", 1.15);
		$v = $this->configManager->getFloat("lobby.double-jump.vertical-velocity", 0.65);
		$player->setFlying(false);
		$player->setMotion(new Vector3($dir->x * $h, $v, $dir->z * $h));
		$sound = $this->configManager->getString("lobby.double-jump.sound", "mob.enderdragon.flap");
		$this->soundUtil->playToPlayer($player, $sound, 0.7, 1.1);
		return true;
	}

	public function isInLobbyWorld(Player $player) : bool{
		return $player->getWorld()->getFolderName() === $this->getLobbyWorldName();
	}
}
