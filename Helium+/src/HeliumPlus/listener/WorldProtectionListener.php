<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\BlockChangeTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\KitManager;
use HeliumPlus\player\LobbyItemService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\spectator\SpectatorHotbar;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerBucketEmptyEvent;
use pocketmine\event\player\PlayerBucketFillEvent;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\player\PlayerExhaustEvent;
use pocketmine\player\Player;
use function in_array;
use function str_replace;
use function strtolower;

final class WorldProtectionListener implements Listener{
	public function __construct(
		private readonly ConfigManager $configManager,
		private readonly SessionManager $sessionManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly ArenaManager $arenaManager,
		private readonly KitManager $kitManager,
		private readonly LobbyItemService $lobbyItemService,
		private readonly SpectatorHotbar $spectatorHotbar,
	){
	}

	public function onBlockPlace(BlockPlaceEvent $event) : void{
		$player = $event->getPlayer();
		if($this->isAdminBuilder($player)){
			return;
		}
		[$kit, $arena, $tracker] = $this->resolveContext($player);
		if($kit === null || $arena === null || $tracker === null || !$kit->blockPlace){
			$event->cancel();
			return;
		}
		if($arena->type === \HeliumPlus\arena\ArenaType::FFA && !$arena->allowBlockPlace){
			$event->cancel();
			return;
		}

		$world = $player->getWorld();
		$toRecord = [];
		foreach($event->getTransaction()->getBlocks() as [$x, $y, $z, $newBlock]){
			if(!$arena->isInsideBounds((float) $x, (float) $y, (float) $z)){
				$event->cancel();
				return;
			}
			if(!empty($kit->allowedBlocks)){
				$name = strtolower(str_replace(" ", "_", $newBlock->getName()));
				if(!$this->matchesAllowedBlock($name, $kit->allowedBlocks)){
					$event->cancel();
					return;
				}
			}
			$toRecord[] = [$x, $y, $z];
		}
		foreach($toRecord as [$x, $y, $z]){
			$original = $world->getBlockAt($x, $y, $z);
			$tracker->recordOriginal($x, $y, $z, $original->getStateId(), true);
		}
	}

	public function onBlockBreak(BlockBreakEvent $event) : void{
		$player = $event->getPlayer();
		if($this->isAdminBuilder($player)){
			return;
		}
		[$kit, $arena, $tracker] = $this->resolveContext($player);
		if($kit === null || $arena === null || $tracker === null || !$kit->blockBreak){
			$event->cancel();
			return;
		}
		if($arena->type === \HeliumPlus\arena\ArenaType::FFA && !$arena->allowBlockBreak){
			$event->cancel();
			return;
		}
		$block = $event->getBlock();
		$pos = $block->getPosition();
		$bx = $pos->getFloorX();
		$by = $pos->getFloorY();
		$bz = $pos->getFloorZ();

		if(!$arena->isInsideBounds((float) $bx, (float) $by, (float) $bz)){
			$event->cancel();
			return;
		}
		if(!empty($kit->allowedBlocks) && !$tracker->isPlayerPlaced($bx, $by, $bz)){
			$name = strtolower(str_replace(" ", "_", $block->getName()));
			if(!$this->matchesAllowedBlock($name, $kit->allowedBlocks)){
				$event->cancel();
				return;
			}
		}
		$tracker->recordOriginal($bx, $by, $bz, $block->getStateId(), false);
		$tracker->unmarkPlaced($bx, $by, $bz);
		$event->setDrops([]);
		$event->setXpDropAmount(0);
	}

	public function onBucketEmpty(PlayerBucketEmptyEvent $event) : void{
		$player = $event->getPlayer();
		if($this->isAdminBuilder($player)){
			return;
		}
		[$kit, $arena, $tracker] = $this->resolveContext($player);
		if($kit === null || $arena === null || $tracker === null || !$kit->blockPlace){
			$event->cancel();
			return;
		}
		if($arena->type === \HeliumPlus\arena\ArenaType::FFA && !$arena->allowBlockPlace){
			$event->cancel();
			return;
		}
		$pos = $event->getBlockClicked()->getSide($event->getBlockFace())->getPosition();
		if(!$arena->isInsideBounds($pos->x, $pos->y, $pos->z)){
			$event->cancel();
			return;
		}
		$orig = $player->getWorld()->getBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		$tracker->recordOriginal($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $orig->getStateId(), true);
	}

	public function onBucketFill(PlayerBucketFillEvent $event) : void{
		$player = $event->getPlayer();
		if($this->isAdminBuilder($player)){
			return;
		}
		[$kit, $arena, $tracker] = $this->resolveContext($player);
		if($kit === null || $arena === null || $tracker === null || !$kit->blockBreak){
			$event->cancel();
			return;
		}
		if($arena->type === \HeliumPlus\arena\ArenaType::FFA && !$arena->allowBlockBreak){
			$event->cancel();
			return;
		}
		$block = $event->getBlockClicked();
		$pos = $block->getPosition();
		$tracker->recordOriginal($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $block->getStateId(), false);
	}

	public function onItemDrop(PlayerDropItemEvent $event) : void{
		$player = $event->getPlayer();
		$item = $event->getItem();
		if($this->lobbyItemService->isLobbyItem($item) || $this->spectatorHotbar->identify($item) !== null){
			$event->cancel();
			return;
		}
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null){
			return;
		}
		if($session->isInLobby() || $session->isQueued()){
			if($this->isAdminBuilder($player)){
				return;
			}
			if($this->configManager->getBool("lobby.disable-item-drop", true)){
				$event->cancel();
			}
			return;
		}
		if($session->isSpectating()){
			$event->cancel();
			return;
		}
		[$kit] = $this->resolveContext($player);
		if($kit !== null && !$kit->dropItems){
			$event->cancel();
		}
	}

	public function onPickup(EntityItemPickupEvent $event) : void{
		$entity = $event->getEntity();
		if(!($entity instanceof Player)){
			return;
		}
		$session = $this->sessionManager->get($entity->getUniqueId()->toString());
		if($session === null || $session->isInLobby() || $session->isQueued() || $session->isSpectating()){
			$event->cancel();
		}
	}

	public function onInventoryTransaction(InventoryTransactionEvent $event) : void{
		$player = $event->getTransaction()->getSource();
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null){
			return;
		}
		if($session->isSpectating()){
			$event->cancel();
			return;
		}
		if(($session->isInLobby() || $session->isQueued()) && !$this->isAdminBuilder($player)){
			if($this->configManager->getBool("lobby.disable-inventory-modification", true)){
				$event->cancel();
			}
		}
	}

	public function onExhaust(PlayerExhaustEvent $event) : void{
		$player = $event->getPlayer();
		if(!($player instanceof Player)){
			return;
		}
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null){
			return;
		}
		$state = $session->getState();
		if($state === SessionState::LOBBY || $state === SessionState::QUEUED){
			if($this->configManager->getBool("lobby.disable-hunger", true)){
				$event->cancel();
			}
			return;
		}
		if($state === SessionState::SPECTATING){
			$event->cancel();
			return;
		}
		[$kit] = $this->resolveContext($player);
		if($kit !== null && !$kit->hungerEnabled){
			$event->cancel();
		}
	}

	private function isAdminBuilder(Player $player) : bool{
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		return $session !== null && $session->isInLobby() && $player->isCreative() && ($player->hasPermission("heliumplus.admin.arena") || $player->hasPermission("heliumplus.admin"));
	}

	/**
	 * @return array{0: ?Kit, 1: ?Arena, 2: ?BlockChangeTracker}
	 */
	private function resolveContext(Player $player) : array{
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return [null, null, null];
		}
		if($session->isInDuel()){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match === null || !$match->getState()->isCombatActive()){
				return [null, null, null];
			}
			return [$match->kit, $match->arena, $match->blockTracker];
		}
		if($session->isInFfa()){
			$arenaId = $session->getFfaArenaId();
			$arena = $arenaId !== null ? $this->arenaManager->get($arenaId) : null;
			if($arena === null || $arena->ffaKitId === null){
				return [null, null, null];
			}
			$kit = $this->kitManager->get($arena->ffaKitId);
			return [$kit, $arena, $this->ffaManager->getState($arena->id)->blockTracker];
		}
		return [null, null, null];
	}

	/**
	 * @param list<string> $allowed
	 */
	private function matchesAllowedBlock(string $blockName, array $allowed) : bool{
		if(in_array($blockName, $allowed, true)){
			return true;
		}
		foreach($allowed as $rule){
			if(str_contains($blockName, "terracotta") && str_contains($rule, "clay")){
				return true;
			}
			if(str_contains($blockName, "clay") && str_contains($rule, "clay")){
				return true;
			}
		}
		return false;
	}
}
