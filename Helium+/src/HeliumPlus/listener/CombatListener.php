<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\arena\ArenaManager;
use HeliumPlus\combat\CombatEngine;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\combat\FishingHook;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\duel\MatchState;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\KitManager;
use HeliumPlus\kit\WinCondition;
use HeliumPlus\player\LobbyService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\util\SoundUtil;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\SplashPotion as SplashPotionEntity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\item\EnderPearl;
use pocketmine\item\FishingRod;
use pocketmine\item\MushroomStew;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\player\Player;
use function ceil;
use function microtime;
use function strtolower;

final class CombatListener implements Listener{
	/** @var array<string, FishingHook> playerUuid => active hook */
	private array $activeHooks = [];
	/** @var array<string, float> victimUuid => last valid boxing hit timestamp */
	private array $lastBoxingHitAt = [];

	public function __construct(
		private readonly ConfigManager $configManager,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly CombatEngine $combatEngine,
		private readonly CombatTracker $combatTracker,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly ArenaManager $arenaManager,
		private readonly KitManager $kitManager,
		private readonly LobbyService $lobbyService,
		private readonly SoundUtil $soundUtil,
	){
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$uuid = strtolower($event->getPlayer()->getUniqueId()->toString());
		if(isset($this->activeHooks[$uuid]) && !$this->activeHooks[$uuid]->isClosed()){
			$this->activeHooks[$uuid]->flagForDespawn();
		}
		unset($this->activeHooks[$uuid], $this->lastBoxingHitAt[$uuid]);
	}

	public function onDataPacketReceive(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null || !$player->isOnline()){
			return;
		}
		$packet = $event->getPacket();
		$uuid = strtolower($player->getUniqueId()->toString());

		if($packet instanceof LevelSoundEventPacket){
			// Axolotl-PM v26.60: LevelSoundEvent::ATTACK_NODAMAGE is string "attack.nodamage".
			if($packet->sound === LevelSoundEvent::ATTACK_NODAMAGE){
				$this->combatTracker->recordClick($uuid);
				$this->combatTracker->recordAttackAttempt($uuid);
			}
			return;
		}

		if($packet instanceof InventoryTransactionPacket && $packet->trData instanceof UseItemOnEntityTransactionData){
			if($packet->trData->getActionType() === UseItemOnEntityTransactionData::ACTION_ATTACK){
				$this->combatTracker->recordClick($uuid);
				$this->combatTracker->recordAttackAttempt($uuid);
			}
			return;
		}

		if($packet instanceof PlayerAuthInputPacket){
			if($packet->getInputFlags()->get(PlayerAuthInputFlags::MISSED_SWING)){
				$this->combatTracker->recordClick($uuid);
			}
		}
	}

	public function onDamage(EntityDamageEvent $event) : void{
		$entity = $event->getEntity();
		if(!($entity instanceof Player)){
			return;
		}
		$victimUuid = strtolower($entity->getUniqueId()->toString());
		$victimSession = $this->sessionManager->get($victimUuid);
		if($victimSession === null){
			return;
		}
		$state = $victimSession->getState();

		// Lobby / Queue / Spectator protection.
		if($state === SessionState::LOBBY || $state === SessionState::QUEUED || $state === SessionState::SPECTATING){
			if($event->getCause() === EntityDamageEvent::CAUSE_VOID && ($state === SessionState::LOBBY || $state === SessionState::QUEUED)){
				$event->cancel();
				$this->lobbyService->sendToLobby($entity, true);
				return;
			}
			if($state === SessionState::LOBBY || $state === SessionState::QUEUED){
				if($event->getCause() === EntityDamageEvent::CAUSE_FALL && !$this->configManager->getBool("lobby.disable-fall-damage", true)){
					return;
				}
				if($event instanceof EntityDamageByEntityEvent && !$this->configManager->getBool("lobby.disable-pvp", true)){
					return;
				}
			}
			$event->cancel();
			return;
		}

		// Duel damage isolation & kit rules.
		if($state === SessionState::DUEL){
			$match = $this->duelManager->getMatchOf($victimUuid);
			if($match === null || !$match->getState()->isCombatActive()){
				$event->cancel();
				return;
			}
			if($event->getCause() === EntityDamageEvent::CAUSE_VOID){
				$event->cancel();
				$this->duelManager->handleElimination($match, $victimUuid);
				return;
			}

			if($event instanceof EntityDamageByEntityEvent){
				$damager = $event->getDamager();
				if(!($damager instanceof Player)){
					$event->cancel();
					return;
				}
				$attUuid = strtolower($damager->getUniqueId()->toString());
				if(!$match->hasParticipant($attUuid) || !$match->isAlive($attUuid) || $match->areTeammates($attUuid, $victimUuid)){
					$event->cancel();
					return;
				}

				$this->combatEngine->applyKitCombatModifiers($event, $match->kit, $damager, $entity);

				if($event->isCancelled()){
					return;
				}

				// Record Boxing hits accurately respecting kit attack cooldown.
				if($match->kit->winCondition === WinCondition::BOXING_HITS && $event->getCause() === EntityDamageEvent::CAUSE_ENTITY_ATTACK){
					$now = microtime(true);
					$minInterval = ($match->kit->knockback->attackCooldown * 0.05) * 0.85;
					if(($now - ($this->lastBoxingHitAt[$victimUuid] ?? 0.0)) >= $minInterval){
						$this->lastBoxingHitAt[$victimUuid] = $now;
						$this->duelManager->handleBoxingHit($damager, $match);
						$this->soundUtil->playHitConfirm($damager);
					}
				}

				$this->combatEngine->recordPostHit($damager, $entity, $event);
			}

			// Intercept lethal damage to avoid clunky death screens and item drops.
			if($match->kit->winCondition !== WinCondition::BOXING_HITS && $match->kit->winCondition !== WinCondition::SUMO_OUT){
				if($event->getFinalDamage() >= $entity->getHealth()){
					$event->cancel();
					$this->duelManager->handleElimination($match, $victimUuid);
				}
			}
			return;
		}

		// FFA damage isolation, spawn protection, combat tagging, and instant respawn.
		if($state === SessionState::FFA){
			$arenaId = $victimSession->getFfaArenaId();
			$arena = $arenaId !== null ? $this->arenaManager->get($arenaId) : null;
			$kit = ($arena !== null && $arena->ffaKitId !== null) ? $this->kitManager->get($arena->ffaKitId) : null;
			if($arena === null || $kit === null){
				$event->cancel();
				return;
			}
			$ffaState = $this->ffaManager->getState($arena->id);

			if($event->getCause() === EntityDamageEvent::CAUSE_VOID){
				$event->cancel();
				$killer = $this->combatTracker->getLastAttacker($victimUuid, (float) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
				$this->ffaManager->handleDeath($entity, $arena, $killer);
				return;
			}

			if($event instanceof EntityDamageByEntityEvent){
				$damager = $event->getDamager();
				if(!($damager instanceof Player)){
					$event->cancel();
					return;
				}
				$attUuid = strtolower($damager->getUniqueId()->toString());
				$attSession = $this->sessionManager->get($attUuid);
				if($attSession === null || !$attSession->isInFfa() || $attSession->getFfaArenaId() !== $arena->id){
					$event->cancel();
					return;
				}
				if($ffaState->hasSpawnProtection($victimUuid)){
					$event->cancel();
					$this->messages->send($damager, "ffa.spawn-protection");
					return;
				}
				// Attacking clears the attacker's own spawn protection to prevent abuse.
				if($ffaState->hasSpawnProtection($attUuid)){
					$ffaState->clearSpawnProtection($attUuid);
				}

				$this->combatEngine->applyKitCombatModifiers($event, $kit, $damager, $entity);
				if($event->isCancelled()){
					return;
				}
				$this->combatEngine->recordPostHit($damager, $entity, $event);
				$this->ffaManager->applyCombatTag($damager, $entity);
			}

			if($kit->winCondition !== WinCondition::SUMO_OUT && $event->getFinalDamage() >= $entity->getHealth()){
				$event->cancel();
				$killerUuid = $this->combatTracker->getLastAttacker($victimUuid, (float) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
				$this->ffaManager->handleDeath($entity, $arena, $killerUuid);
			}
		}
	}

	public function onRegainHealth(EntityRegainHealthEvent $event) : void{
		$player = $event->getEntity();
		if(!($player instanceof Player)){
			return;
		}
		if($event->getRegainReason() !== EntityRegainHealthEvent::CAUSE_SATURATION && $event->getRegainReason() !== EntityRegainHealthEvent::CAUSE_REGEN){
			return;
		}
		$kit = $this->getActiveKit($player);
		if($kit !== null && !$kit->naturalRegen){
			$event->cancel();
		}
	}

	public function onProjectileLaunch(ProjectileLaunchEvent $event) : void{
		$entity = $event->getEntity();
		$owner = $entity->getOwningEntity();
		if(!($owner instanceof Player)){
			return;
		}
		$uuid = strtolower($owner->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || $session->isInLobby() || $session->isQueued() || $session->isSpectating()){
			$event->cancel();
			return;
		}
		$kit = $this->getActiveKit($owner);
		if($kit === null){
			return;
		}
		if($session->isInDuel()){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match === null || $match->getState() !== MatchState::PLAYING){
				$event->cancel();
				return;
			}
		}
		if($entity instanceof SplashPotionEntity && $kit->knockback->potionSpeedMultiplier !== 1.0){
			$motion = $entity->getMotion();
			$mult = $kit->knockback->potionSpeedMultiplier;
			$entity->setMotion($motion->multiply($mult));
		}
	}

	public function onItemUse(PlayerItemUseEvent $event) : void{
		$player = $event->getPlayer();
		$item = $event->getItem();
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return;
		}

		// Ender pearl cooldown check.
		if($item instanceof EnderPearl){
			$kit = $this->getActiveKit($player);
			if($kit !== null && $kit->pearlCooldownSeconds > 0){
				$nowMs = (int) (microtime(true) * 1000);
				$elapsedMs = $nowMs - $session->getLastPearlThrowMs();
				$requiredMs = $kit->pearlCooldownSeconds * 1000;
				if($elapsedMs < $requiredMs){
					$event->cancel();
					$rem = (int) ceil(($requiredMs - $elapsedMs) / 1000.0);
					$player->sendActionBarMessage("§7Pearl cooldown: §f{$rem}s");
					return;
				}
				$session->setLastPearlThrowMs($nowMs);
			}
			return;
		}

		// Soup instant heal (Soup kit).
		if($item instanceof MushroomStew){
			$kit = $this->getActiveKit($player);
			if($kit !== null && $kit->soupHeal > 0.0 && $player->getHealth() < $player->getMaxHealth()){
				$event->cancel();
				$player->setHealth(min((float) $player->getMaxHealth(), $player->getHealth() + $kit->soupHeal));
				$inv = $player->getInventory();
				$inv->setItemInHand(VanillaItems::BOWL());
				$this->soundUtil->playToPlayer($player, "random.burp", 0.6, 1.0);
			}
			return;
		}

		// Fishing rod knockback hook inside Duel / FFA.
		if($item instanceof FishingRod){
			if(!$session->isInDuel() && !$session->isInFfa()){
				$event->cancel();
				return;
			}
			if($session->isInDuel()){
				$match = $this->duelManager->getMatchOf($uuid);
				if($match === null || $match->getState() !== MatchState::PLAYING){
					$event->cancel();
					return;
				}
			}
			$event->cancel();
			if(isset($this->activeHooks[$uuid]) && !$this->activeHooks[$uuid]->isClosed()){
				$this->activeHooks[$uuid]->flagForDespawn();
				unset($this->activeHooks[$uuid]);
				return;
			}
			$eye = $player->getEyePos();
			$loc = Location::fromObject($eye, $player->getWorld(), $player->getLocation()->yaw, $player->getLocation()->pitch);
			$hook = new FishingHook($loc, $player);
			$hook->setMotion($player->getDirectionVector()->multiply(1.4));
			$hook->spawnToAll();
			$this->activeHooks[$uuid] = $hook;
			$this->soundUtil->playToPlayer($player, "random.bow", 0.5, 0.8);
		}
	}

	private function getActiveKit(Player $player) : ?Kit{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return null;
		}
		if($session->isInDuel()){
			return $this->duelManager->getMatchOf($uuid)?->kit;
		}
		if($session->isInFfa()){
			$arenaId = $session->getFfaArenaId();
			$arena = $arenaId !== null ? $this->arenaManager->get($arenaId) : null;
			return ($arena !== null && $arena->ffaKitId !== null) ? $this->kitManager->get($arena->ffaKitId) : null;
		}
		return null;
	}
}
