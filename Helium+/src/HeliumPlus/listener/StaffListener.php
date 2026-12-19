<?php
declare(strict_types=1);

namespace HeliumPlus\listener;

use HeliumPlus\form\FormFactory;
use HeliumPlus\staff\StaffHotbar;
use HeliumPlus\staff\StaffService;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\player\PlayerEntityInteractEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\CommandEvent;
use pocketmine\item\Item;
use pocketmine\player\Player;
use function explode;
use function in_array;
use function ltrim;
use function microtime;
use function strtolower;

final class StaffListener implements Listener{
	/** @var array<string, int> uuid => debounce ms for staff items */
	private array $cooldowns = [];
	/** @var array<string, int> "staffUuid:targetUuid" => freeze debounce ms */
	private array $freezeCooldowns = [];

	public function __construct(
		private readonly StaffService $staffService,
		private readonly StaffHotbar $staffHotbar,
		private readonly FormFactory $formFactory,
	){
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		$this->staffService->applyVanishedToNewViewer($event->getPlayer());
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		$uuid = strtolower($player->getUniqueId()->toString());
		unset($this->cooldowns[$uuid]);
		foreach(array_keys($this->freezeCooldowns) as $pairKey){
			if(str_starts_with($pairKey, $uuid . ":") || str_ends_with($pairKey, ":" . $uuid)){
				unset($this->freezeCooldowns[$pairKey]);
			}
		}
		$this->staffService->handleDisconnect($player);
	}

	public function onItemUse(PlayerItemUseEvent $event) : void{
		if($this->handleStaffHotbar($event->getPlayer(), $event->getItem())){
			$event->cancel();
		}
	}

	public function onInteract(PlayerInteractEvent $event) : void{
		if($this->handleStaffHotbar($event->getPlayer(), $event->getItem())){
			$event->cancel();
		}
	}

	private function handleStaffHotbar(Player $player, Item $item) : bool{
		$id = $this->staffHotbar->identify($item);
		if($id === null){
			return false;
		}
		$uuid = strtolower($player->getUniqueId()->toString());
		if(!$this->staffService->isInStaffMode($uuid)){
			return true;
		}
		if($id === StaffHotbar::ID_FREEZE){
			return true;
		}
		if(!$this->acquireDebounce($this->cooldowns, $uuid, 250)){
			return true;
		}
		match ($id) {
			StaffHotbar::ID_MENU => $this->formFactory->openStaffMenu($player),
			StaffHotbar::ID_VANISH => $this->staffService->toggleVanish($player),
			StaffHotbar::ID_TELEPORT => $this->formFactory->openStaffTeleportMenu($player),
			default => null,
		};
		return true;
	}

	public function onEntityInteract(PlayerEntityInteractEvent $event) : void{
		$staff = $event->getPlayer();
		$target = $event->getEntity();
		if(!($target instanceof Player)){
			return;
		}
		if(!$this->staffService->isInStaffMode($staff->getUniqueId()->toString())){
			return;
		}
		if($this->staffHotbar->identify($staff->getInventory()->getItemInHand()) === StaffHotbar::ID_FREEZE){
			$event->cancel();
			$pairKey = strtolower($staff->getUniqueId()->toString()) . ":" . strtolower($target->getUniqueId()->toString());
			if($this->acquireDebounce($this->freezeCooldowns, $pairKey, 350)){
				$this->staffService->toggleFreeze($staff, $target);
			}
		}
	}

	/**
	 * @priority LOW
	 */
	public function onDamage(EntityDamageEvent $event) : void{
		$victim = $event->getEntity();
		if(!($victim instanceof Player)){
			return;
		}
		$victimUuid = strtolower($victim->getUniqueId()->toString());

		if($this->staffService->isInStaffMode($victimUuid) || $this->staffService->isFrozen($victimUuid)){
			$event->cancel();
		}

		if($event instanceof EntityDamageByEntityEvent){
			$damager = $event->getDamager();
			if(!($damager instanceof Player)){
				return;
			}
			$damagerUuid = strtolower($damager->getUniqueId()->toString());
			if($this->staffService->isFrozen($damagerUuid)){
				$event->cancel();
				$damager->sendActionBarMessage("§fYou are frozen and cannot attack.");
				return;
			}
			if($this->staffService->isInStaffMode($damagerUuid)){
				$event->cancel();
				if($this->staffHotbar->identify($damager->getInventory()->getItemInHand()) === StaffHotbar::ID_FREEZE){
					$pairKey = $damagerUuid . ":" . $victimUuid;
					if($this->acquireDebounce($this->freezeCooldowns, $pairKey, 350)){
						$this->staffService->toggleFreeze($damager, $victim);
					}
				}
			}
		}
	}

	public function onMove(PlayerMoveEvent $event) : void{
		$player = $event->getPlayer();
		if(!$this->staffService->isFrozen($player->getUniqueId()->toString())){
			return;
		}
		$from = $event->getFrom();
		$to = $event->getTo();
		if($from->x !== $to->x || $from->y !== $to->y || $from->z !== $to->z){
			$event->cancel();
		}
	}

	public function onBlockBreak(BlockBreakEvent $event) : void{
		$uuid = $event->getPlayer()->getUniqueId()->toString();
		if($this->staffService->isInStaffMode($uuid) || $this->staffService->isFrozen($uuid)){
			$event->cancel();
		}
	}

	public function onBlockPlace(BlockPlaceEvent $event) : void{
		$uuid = $event->getPlayer()->getUniqueId()->toString();
		if($this->staffService->isInStaffMode($uuid) || $this->staffService->isFrozen($uuid)){
			$event->cancel();
		}
	}

	public function onDrop(PlayerDropItemEvent $event) : void{
		$item = $event->getItem();
		$uuid = $event->getPlayer()->getUniqueId()->toString();
		if($this->staffHotbar->isStaffItem($item) || $this->staffService->isInStaffMode($uuid) || $this->staffService->isFrozen($uuid)){
			$event->cancel();
		}
	}

	public function onPickup(EntityItemPickupEvent $event) : void{
		$entity = $event->getEntity();
		if($entity instanceof Player && ($this->staffService->isInStaffMode($entity->getUniqueId()->toString()) || $this->staffService->isFrozen($entity->getUniqueId()->toString()))){
			$event->cancel();
		}
	}

	public function onInventoryTx(InventoryTransactionEvent $event) : void{
		$uuid = $event->getTransaction()->getSource()->getUniqueId()->toString();
		if($this->staffService->isInStaffMode($uuid) || $this->staffService->isFrozen($uuid)){
			$event->cancel();
		}
	}

	public function onCommand(CommandEvent $event) : void{
		$sender = $event->getSender();
		if(!($sender instanceof Player)){
			return;
		}
		if(!$this->staffService->isFrozen($sender->getUniqueId()->toString())){
			return;
		}
		$cmd = strtolower(explode(" ", ltrim($event->getCommand(), "/"))[0]);
		$allowed = ["msg", "tell", "w", "whisper", "reply", "r", "ping", "staff", "freeze"];
		if(!in_array($cmd, $allowed, true)){
			$event->cancel();
			$sender->sendMessage("§8[§l§fHelium§7+§r§8] §7You cannot run commands while §ffrozen§7 (only §f/msg §7and §f/reply§7).");
		}
	}

	/**
	 * @param array<string, int> $map
	 */
	private function acquireDebounce(array &$map, string $key, int $windowMs) : bool{
		$nowMs = (int) (microtime(true) * 1000);
		$last = $map[$key] ?? 0;
		if(($nowMs - $last) < $windowMs){
			return false;
		}
		$map[$key] = $nowMs;
		return true;
	}
}
