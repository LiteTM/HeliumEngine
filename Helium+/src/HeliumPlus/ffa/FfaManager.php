<?php
declare(strict_types=1);

namespace HeliumPlus\ffa;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\ArenaType;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\kit\KitManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\ranking\LeaderboardService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\util\SoundUtil;
use pocketmine\console\ConsoleCommandSender;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\projectile\Projectile;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function str_replace;
use function strtolower;
use function time;

/**
 * Independent Free For All engine separate from DuelManager.
 */
final class FfaManager{
	/** @var array<string, FfaArenaState> arenaId => state */
	private array $states = [];

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly ArenaManager $arenaManager,
		private readonly KitManager $kitManager,
		private readonly CombatTracker $combatTracker,
		private readonly PlayerDataRepository $dataRepository,
		private readonly LeaderboardService $leaderboardService,
		private readonly LobbyService $lobbyService,
		private readonly SoundUtil $soundUtil,
	){
	}

	public function getState(string $arenaId) : FfaArenaState{
		$key = strtolower($arenaId);
		if(!isset($this->states[$key])){
			$this->states[$key] = new FfaArenaState($key);
		}
		return $this->states[$key];
	}

	public function getPlayerCount(string $arenaId) : int{
		$key = strtolower($arenaId);
		return isset($this->states[$key]) ? $this->states[$key]->getPlayerCount() : 0;
	}

	public function getTotalPlayersInFfa() : int{
		$total = 0;
		foreach($this->states as $state){
			$total += $state->getPlayerCount();
		}
		return $total;
	}

	/**
	 * @return list<Arena>
	 */
	public function getAvailableArenas() : array{
		return $this->arenaManager->getFfaArenas();
	}

	public function join(Player $player, Arena $arena) : bool{
		if($arena->type !== ArenaType::FFA || !$arena->enabled){
			$this->messages->send($player, "general.unknown-arena", ["arena" => $arena->id]);
			return false;
		}
		$kitId = $arena->ffaKitId;
		$kit = $kitId !== null ? $this->kitManager->get($kitId) : null;
		if($kit === null){
			$this->messages->send($player, "general.unknown-kit", ["kit" => $kitId ?? "none"]);
			return false;
		}
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || !$this->sessionManager->canTransition($session, SessionState::FFA)){
			$this->messages->send($player, "general.invalid-state", ["state" => $session?->getState()->getDisplayName() ?? "Unknown"]);
			return false;
		}

		$wm = $this->server->getWorldManager();
		if(!$wm->isWorldLoaded($arena->worldName) && $wm->isWorldGenerated($arena->worldName)){
			$wm->loadWorld($arena->worldName);
		}
		$world = $wm->getWorldByName($arena->worldName);
		if($world === null){
			$this->messages->send($player, "general.world-missing", ["world" => $arena->worldName]);
			return false;
		}

		$state = $this->getState($arena->id);
		$protection = $arena->ffaSpawnProtectionSeconds > 0
			? $arena->ffaSpawnProtectionSeconds
			: $this->configManager->getInt("ffa.spawn-protection-seconds", 3);

		$state->addPlayer($uuid, $protection);
		$session->setFfaArenaId($arena->id);
		$this->sessionManager->transition($session, SessionState::FFA);
		$this->combatTracker->clearCombatTag($uuid);
		$this->combatTracker->resetMatchStats($uuid);

		$this->respawnPlayer($player, $arena, false);

		// Ensure FFA players can see each other and stay isolated from spectators.
		foreach($this->server->getOnlinePlayers() as $other){
			if($other->getUniqueId()->equals($player->getUniqueId())){
				continue;
			}
			$otherSession = $this->sessionManager->get($other->getUniqueId()->toString());
			if($otherSession !== null && $otherSession->isInFfa() && $otherSession->getFfaArenaId() === $arena->id){
				$player->showPlayer($other);
				$other->showPlayer($player);
			}elseif($otherSession !== null && $otherSession->isSpectating()){
				$player->hidePlayer($other);
			}
		}

		$this->messages->send($player, "ffa.joined", [
			"arena" => $arena->displayName,
			"kit" => $kit->displayName,
		]);
		return true;
	}

	public function leave(Player $player, bool $force = false) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || !$session->isInFfa()){
			return false;
		}
		if(!$force && $this->combatTracker->isCombatTagged($uuid)){
			$remaining = $this->combatTracker->getRemainingCombatTag($uuid);
			$this->messages->send($player, "ffa.combat-leave-denied", ["seconds" => $remaining]);
			return false;
		}
		$arenaId = $session->getFfaArenaId();
		$arenaName = "FFA";
		if($arenaId !== null){
			$this->getState($arenaId)->removePlayer($uuid);
			$arenaName = $this->arenaManager->get($arenaId)?->displayName ?? $arenaId;
		}
		$this->combatTracker->clearCombatTag($uuid);
		$this->combatTracker->resetMatchStats($uuid);
		$this->lobbyService->sendToLobby($player, true);
		$this->messages->send($player, "ffa.left", ["arena" => $arenaName]);
		return true;
	}

	public function handleDisconnect(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || !$session->isInFfa()){
			return;
		}
		$arenaId = $session->getFfaArenaId();
		if($arenaId !== null){
			$arena = $this->arenaManager->get($arenaId);
			if($this->configManager->getBool("ffa.combat-log-death-penalty", true) && $this->combatTracker->isCombatTagged($uuid)){
				$killerUuid = $this->combatTracker->getLastAttacker($uuid, (float) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
				$this->processDeath($player, $arena, $killerUuid, true);
				if($arena !== null){
					$this->broadcastArena($arena, $this->messages->get("ffa.combat-log", ["player" => $player->getName()], true));
				}
			}
			$this->getState($arenaId)->removePlayer($uuid);
		}
		$this->combatTracker->clearCombatTag($uuid);
		$this->combatTracker->resetMatchStats($uuid);
	}

	public function respawnPlayer(Player $player, Arena $arena, bool $grantProtection = true) : void{
		$world = $this->server->getWorldManager()->getWorldByName($arena->worldName);
		$kit = $arena->ffaKitId !== null ? $this->kitManager->get($arena->ffaKitId) : null;
		if($world === null || $kit === null){
			return;
		}
		$spawn = $arena->spawn1;
		if($spawn !== null){
			$player->teleport(new Location($spawn["x"], $spawn["y"], $spawn["z"], $world, $spawn["yaw"], $spawn["pitch"]));
		}
		$this->kitManager->applyToPlayer($player, $kit);
		if($grantProtection){
			$seconds = $arena->ffaSpawnProtectionSeconds > 0
				? $arena->ffaSpawnProtectionSeconds
				: $this->configManager->getInt("ffa.spawn-protection-seconds", 3);
			$this->getState($arena->id)->grantSpawnProtection($player->getUniqueId()->toString(), $seconds);
		}
	}

	public function applyCombatTag(Player $attacker, Player $victim) : void{
		$seconds = $this->configManager->getInt("ffa.combat-tag-seconds", 15);
		if($seconds <= 0){
			return;
		}
		foreach([$attacker, $victim] as $p){
			$uuid = strtolower($p->getUniqueId()->toString());
			$wasTagged = $this->combatTracker->isCombatTagged($uuid);
			$this->combatTracker->setCombatTag($uuid, $seconds);
			if(!$wasTagged){
				$this->messages->send($p, "ffa.combat-tagged", ["seconds" => $seconds]);
			}
		}
	}

	public function handleDeath(Player $victim, Arena $arena, ?string $killerUuid = null) : void{
		$this->processDeath($victim, $arena, $killerUuid, false);
		$this->combatTracker->clearCombatTag($victim->getUniqueId()->toString());
		$this->respawnPlayer($victim, $arena, true);
	}

	private function processDeath(Player $victim, ?Arena $arena, ?string $killerUuid, bool $combatLog) : void{
		$victimUuid = strtolower($victim->getUniqueId()->toString());
		$victimData = $this->dataRepository->getLoaded($victimUuid);
		$victimData?->recordFfaDeath();

		$killer = null;
		if($killerUuid !== null && strtolower($killerUuid) !== $victimUuid){
			try{
				$killer = $this->server->getPlayerByUUID(Uuid::fromString($killerUuid));
			}catch(\InvalidArgumentException){
				$killer = null;
			}
		}

		if($killer !== null && $killer->isOnline() && $killer->isAlive() && $arena !== null){
			$kUuid = strtolower($killer->getUniqueId()->toString());
			$kData = $this->dataRepository->getLoaded($kUuid);
			$streak = 0;
			if($kData !== null){
				$kData->recordFfaKill();
				$streak = $kData->ffaKillstreak;
				$rewardElo = $this->configManager->getInt("ffa.kill-reward-elo", 0);
				if($rewardElo > 0){
					$kData->globalElo += $rewardElo;
				}
			}

			// Optional heal & kit refill on kill.
			$heal = $this->configManager->getFloat("ffa.kill-heal-amount", 20.0);
			$targetHealth = $heal > 0.0
				? min((float) $killer->getMaxHealth(), $killer->getHealth() + $heal)
				: $killer->getHealth();
			if($this->configManager->getBool("ffa.refill-kit-on-kill", true) && $arena->ffaKitId !== null){
				$kit = $this->kitManager->get($arena->ffaKitId);
				if($kit !== null){
					$this->kitManager->applyToPlayer($killer, $kit);
				}
			}
			$killer->setHealth($targetHealth);

			// Configurable kill reward commands.
			$rewardCmds = $this->configManager->getArray("ffa.kill-reward-commands", []);
			foreach($rewardCmds as $cmd){
				if(is_string($cmd) && $cmd !== ""){
					$formatted = str_replace(["{player}", "{victim}"], [$killer->getName(), $victim->getName()], $cmd);
					$this->server->dispatchCommand(new ConsoleCommandSender($this->server, $this->server->getLanguage()), $formatted);
				}
			}

			$this->soundUtil->playSuccess($killer);
			if(!$combatLog){
				$this->broadcastArenaKill($arena, $killer->getName(), $victim->getName(), (int) round($killer->getHealth()), $streak);
			}
		}

		$this->leaderboardService->invalidate();
	}

	private function broadcastArenaKill(Arena $arena, string $killerName, string $victimName, int $killerHp, int $streak) : void{
		$state = $this->getState($arena->id);
		$killMsg = $this->messages->get("ffa.kill", [
			"killer" => $killerName,
			"victim" => $victimName,
			"hp" => $killerHp,
		], true);
		$streakMsg = ($streak > 0 && $streak % 5 === 0)
			? $this->messages->get("ffa.streak", ["player" => $killerName, "streak" => $streak], true)
			: null;

		foreach($state->getPlayers() as $uuid){
			try{
				$p = $this->server->getPlayerByUUID(Uuid::fromString($uuid));
			}catch(\InvalidArgumentException){
				continue;
			}
			if($p === null || !$p->isOnline()){
				continue;
			}
			$data = $this->dataRepository->getLoaded($uuid);
			if($data !== null && !$data->getSettings()->isKillMessagesEnabled()){
				continue;
			}
			$p->sendMessage($killMsg);
			if($streakMsg !== null){
				$p->sendMessage($streakMsg);
			}
		}
	}

	public function broadcastArena(Arena $arena, string $message) : void{
		foreach($this->getState($arena->id)->getPlayers() as $uuid){
			try{
				$p = $this->server->getPlayerByUUID(Uuid::fromString($uuid));
			}catch(\InvalidArgumentException){
				continue;
			}
			$p?->sendMessage($message);
		}
	}

	public function tick() : void{
		$now = time();
		$cleanupInterval = $this->configManager->getInt("ffa.cleanup-interval-seconds", 30);
		$despawnAgeTicks = $this->configManager->getInt("ffa.item-despawn-seconds", 8) * 20;

		foreach($this->states as $state){
			$arena = $this->arenaManager->get($state->arenaId);
			if($arena === null || $arena->type !== ArenaType::FFA){
				continue;
			}
			$world = $this->server->getWorldManager()->getWorldByName($arena->worldName);
			if($world === null){
				continue;
			}
			// Safe periodic cleanup of dropped items & projectiles inside this FFA arena only.
			if(($now - $state->lastCleanupAt) >= $cleanupInterval){
				$state->lastCleanupAt = $now;
				foreach($world->getEntities() as $entity){
					if(!($entity instanceof ItemEntity) && !($entity instanceof Projectile)){
						continue;
					}
					if($entity->ticksLived < $despawnAgeTicks && $entity instanceof ItemEntity){
						continue;
					}
					$pos = $entity->getPosition();
					if($arena->isInsideBounds($pos->x, $pos->y, $pos->z, 2.0)){
						$entity->flagForDespawn();
					}
				}
				// Periodically restore modified blocks when the arena is empty.
				if($state->getPlayerCount() === 0 && $state->blockTracker->getTrackedCount() > 0){
					$state->blockTracker->restoreAllImmediately($world);
				}
			}
		}
	}

	public function shutdownAll() : void{
		foreach($this->states as $state){
			$arena = $this->arenaManager->get($state->arenaId);
			if($arena !== null){
				$world = $this->server->getWorldManager()->getWorldByName($arena->worldName);
				if($world !== null){
					$state->blockTracker->restoreAllImmediately($world);
				}
			}
			foreach($state->getPlayers() as $uuid){
				try{
					$p = $this->server->getPlayerByUUID(Uuid::fromString($uuid));
				}catch(\InvalidArgumentException){
					continue;
				}
				if($p !== null && $p->isOnline()){
					$this->lobbyService->sendToLobby($p, true);
				}
			}
		}
		$this->states = [];
	}
}
