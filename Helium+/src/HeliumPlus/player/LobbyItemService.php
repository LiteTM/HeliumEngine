<?php
declare(strict_types=1);

namespace HeliumPlus\player;

use pocketmine\block\VanillaBlocks;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

final class LobbyItemService{
	public const NBT_KEY = "helium_item";

	public const ID_UNRANKED = "lobby_unranked";
	public const ID_RANKED = "lobby_ranked";
	public const ID_FFA = "lobby_ffa";
	public const ID_STATS = "lobby_stats";
	public const ID_SETTINGS = "lobby_settings";

	public const SLOT_UNRANKED = 0;
	public const SLOT_RANKED = 1;
	public const SLOT_FFA = 4;
	public const SLOT_STATS = 7;
	public const SLOT_SETTINGS = 8;

	public function giveLobbyHotbar(Player $player) : void{
		$inv = $player->getInventory();
		$inv->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getCursorInventory()->clearAll();
		$player->getCraftingGrid()->clearAll();

		$inv->setItem(self::SLOT_UNRANKED, $this->buildItem(
			VanillaItems::IRON_SWORD(),
			self::ID_UNRANKED,
			"§l§fUnranked Duels",
			["§7Queue casual 1v1 duels", "§7with no ELO changes."]
		));

		$inv->setItem(self::SLOT_RANKED, $this->buildItem(
			VanillaItems::GOLDEN_SWORD(),
			self::ID_RANKED,
			"§l§fRanked Duels",
			["§7Compete in ELO matchmaking", "§7and climb divisions."]
		));

		$inv->setItem(self::SLOT_FFA, $this->buildItem(
			VanillaItems::DIAMOND_SWORD(),
			self::ID_FFA,
			"§l§fFree For All",
			["§7Jump straight into active", "§7open-arena combat."]
		));

		$inv->setItem(self::SLOT_STATS, $this->buildItem(
			VanillaItems::PAPER(),
			self::ID_STATS,
			"§l§fStatistics",
			["§7Inspect your profile, ELO,", "§7match history, and rankings."]
		));

		// Settings item MUST be Sugar Cane (block item in PMMP 5).
		$inv->setItem(self::SLOT_SETTINGS, $this->buildItem(
			VanillaBlocks::SUGARCANE()->asItem(),
			self::ID_SETTINGS,
			"§l§fSettings",
			["§7Customize scoreboard, visibility,", "§7requests, and combat feedback."]
		));

		$inv->setHeldItemIndex(self::SLOT_UNRANKED);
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
		$tag = $item->getNamedTag();
		$id = $tag->getString(self::NBT_KEY, "");
		return $id !== "" ? $id : null;
	}

	public function isLobbyItem(Item $item) : bool{
		return $this->identify($item) !== null;
	}
}
