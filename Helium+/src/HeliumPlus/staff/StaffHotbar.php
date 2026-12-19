<?php
declare(strict_types=1);

namespace HeliumPlus\staff;

use pocketmine\block\VanillaBlocks;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

final class StaffHotbar{
	public const NBT_KEY = "helium_staff_item";

	public const ID_FREEZE = "staff_freeze_stick";
	public const ID_MENU = "staff_menu_chest";
	public const ID_VANISH = "staff_vanish";
	public const ID_TELEPORT = "staff_teleport";

	public const SLOT_FREEZE = 0;
	public const SLOT_MENU = 4;
	public const SLOT_VANISH = 7;
	public const SLOT_TELEPORT = 8;

	public function giveHotbar(Player $player, bool $vanished) : void{
		$inv = $player->getInventory();
		$inv->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getCursorInventory()->clearAll();
		$player->getCraftingGrid()->clearAll();

		$inv->setItem(self::SLOT_FREEZE, $this->buildItem(
			VanillaItems::STICK(),
			self::ID_FREEZE,
			"§fFreeze Stick",
			["§7Hit or interact with a player", "§7to freeze or unfreeze them."]
		));

		$inv->setItem(self::SLOT_MENU, $this->buildItem(
			VanillaBlocks::CHEST()->asItem(),
			self::ID_MENU,
			"§fStaff Menu",
			["§7Open the Helium+ staff", "§7management interface."]
		));

		$inv->setItem(self::SLOT_VANISH, $this->buildItem(
			VanillaItems::PAPER(),
			self::ID_VANISH,
			$vanished ? "§fVanish: ON" : "§fVanish: OFF",
			["§7Toggle visibility to", "§7non-staff players."]
		));

		$inv->setItem(self::SLOT_TELEPORT, $this->buildItem(
			VanillaItems::COMPASS(),
			self::ID_TELEPORT,
			"§fPlayer Teleport",
			["§7Teleport directly to", "§7any online player."]
		));

		$inv->setHeldItemIndex(self::SLOT_MENU);
	}

	/**
	 * @param list<string> $lore
	 */
	private function buildItem(Item $item, string $internalId, string $name, array $lore) : Item{
		$item->setCustomName($name);
		$item->setLore($lore);
		$tag = $item->getNamedTag();
		$tag->setString(self::NBT_KEY, $internalId);
		$item->setNamedTag($tag);
		return $item;
	}

	public function identify(Item $item) : ?string{
		if($item->isNull()){
			return null;
		}
		$id = $item->getNamedTag()->getString(self::NBT_KEY, "");
		return $id !== "" ? $id : null;
	}

	public function isStaffItem(Item $item) : bool{
		return $this->identify($item) !== null;
	}
}
