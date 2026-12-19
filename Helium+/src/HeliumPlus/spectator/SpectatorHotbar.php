<?php
declare(strict_types=1);

namespace HeliumPlus\spectator;

use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

final class SpectatorHotbar{
	public const NBT_KEY = "helium_spec_item";
	public const ID_TELEPORT = "spec_teleport";
	public const ID_LEAVE = "spec_leave";

	public function giveHotbar(Player $player) : void{
		$inv = $player->getInventory();
		$inv->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getCursorInventory()->clearAll();
		$player->getCraftingGrid()->clearAll();

		$tp = VanillaItems::COMPASS();
		$tp->setCustomName("§l§fTeleport");
		$tp->setLore(["§7Jump to a fighter in this match."]);
		$tag = $tp->getNamedTag();
		$tag->setString(self::NBT_KEY, self::ID_TELEPORT);
		$tp->setNamedTag($tag);
		$inv->setItem(0, $tp);

		$leave = VanillaItems::PAPER();
		$leave->setCustomName("§l§fLeave Spectating");
		$leave->setLore(["§7Return to the Helium+ lobby."]);
		$ltag = $leave->getNamedTag();
		$ltag->setString(self::NBT_KEY, self::ID_LEAVE);
		$leave->setNamedTag($ltag);
		$inv->setItem(8, $leave);

		$inv->setHeldItemIndex(0);
	}

	public function identify(Item $item) : ?string{
		if($item->isNull()){
			return null;
		}
		$id = $item->getNamedTag()->getString(self::NBT_KEY, "");
		return $id !== "" ? $id : null;
	}
}
