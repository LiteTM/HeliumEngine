<?php
declare(strict_types=1);

namespace HeliumPlus\kit;

use HeliumPlus\config\ConfigManager;
use pocketmine\block\utils\DyeColor;
use pocketmine\inventory\ArmorInventory;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use function array_keys;
use function array_map;
use function array_values;
use function is_array;
use function is_numeric;
use function strtolower;

final class KitManager{
	/** @var array<string, Kit> */
	private array $kits = [];

	public function __construct(
		private readonly ConfigManager $configManager,
	){
		$this->reload();
	}

	public function reload() : void{
		$this->kits = [];
		$raw = $this->configManager->getKits();
		$kitsMap = is_array($raw["kits"] ?? null) ? $raw["kits"] : [];
		foreach($kitsMap as $id => $kitData){
			if(is_array($kitData)){
				$kit = Kit::fromArray((string) $id, $kitData);
				$this->kits[$kit->id] = $kit;
			}
		}
	}

	public function saveAll() : void{
		$serialized = [];
		foreach($this->kits as $id => $kit){
			$serialized[$id] = $kit->toArray();
		}
		$this->configManager->saveYaml("kits.yml", ["kits" => $serialized]);
	}

	public function saveKit(Kit $kit) : void{
		$this->kits[strtolower($kit->id)] = $kit;
		$this->saveAll();
	}

	public function deleteKit(string $id) : bool{
		$key = strtolower($id);
		if(!isset($this->kits[$key])){
			return false;
		}
		unset($this->kits[$key]);
		$this->saveAll();
		return true;
	}

	public function get(string $id) : ?Kit{
		return $this->kits[strtolower($id)] ?? null;
	}

	/**
	 * @return array<string, Kit>
	 */
	public function getAll() : array{
		return $this->kits;
	}

	/**
	 * @return list<string>
	 */
	public function getAllIds() : array{
		return array_values(array_map("strval", array_keys($this->kits)));
	}

	/**
	 * @return list<Kit>
	 */
	public function getRankedKits() : array{
		$result = [];
		foreach($this->kits as $kit){
			if($kit->rankedEnabled){
				$result[] = $kit;
			}
		}
		return $result;
	}

	/**
	 * @return list<Kit>
	 */
	public function getFfaKits() : array{
		$result = [];
		foreach($this->kits as $kit){
			if($kit->ffaEnabled){
				$result[] = $kit;
			}
		}
		return $result;
	}

	public function applyToPlayer(Player $player, Kit $kit, ?DyeColor $teamColor = null) : void{
		$player->setGamemode(GameMode::SURVIVAL);
		$player->setAllowFlight(false);
		$player->setFlying(false);
		$player->setInvisible(false);
		$player->setNameTagVisible(true);
		$player->setNameTagAlwaysVisible(true);
		$player->setHasBlockCollision(true);
		$player->setNoClientPredictions(false);
		$player->extinguish(0);
		$player->setHealth((float) $player->getMaxHealth());
		$player->setAbsorption(0.0);
		$player->resetFallDistance();

		$hunger = $player->getHungerManager();
		$hunger->setFood($hunger->getMaxFood());
		$hunger->setSaturation(20.0);
		$hunger->setExhaustion(0.0);

		$player->getXpManager()->setXpAndProgress(0, 0.0);
		$player->getEffects()->clear();

		$inv = $player->getInventory();
		$inv->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getCursorInventory()->clearAll();
		$player->getCraftingGrid()->clearAll();

		$armorInv = $player->getArmorInventory();
		$armorInv->clearAll();

		$armorMap = [
			"helmet" => ArmorInventory::SLOT_HEAD,
			"chestplate" => ArmorInventory::SLOT_CHEST,
			"leggings" => ArmorInventory::SLOT_LEGS,
			"boots" => ArmorInventory::SLOT_FEET,
		];
		foreach($armorMap as $key => $slot){
			if(isset($kit->armor[$key])){
				$item = KitItemParser::parseItem($kit->armor[$key], $teamColor);
				if($item !== null){
					$armorInv->setItem($slot, $item);
				}
			}
		}

		foreach($kit->items as $slot => $spec){
			$item = KitItemParser::parseItem($spec, $teamColor);
			if($item === null){
				continue;
			}
			if(is_numeric($slot)){
				$slotIndex = (int) $slot;
				if($slotIndex >= 0 && $slotIndex < $inv->getSize()){
					$inv->setItem($slotIndex, $item);
				}
			}else{
				$inv->addItem($item);
			}
		}

		foreach($kit->effects as $effectSpec){
			$instance = KitItemParser::parseEffect($effectSpec);
			if($instance !== null){
				$player->getEffects()->add($instance);
			}
		}

		$inv->setHeldItemIndex(0);
	}

	/**
	 * Captures a player's current inventory, armor, and effects into a kit YAML structure.
	 */
	public function captureFromPlayer(Player $player, Kit $target) : void{
		$armorSlots = [
			"helmet" => ArmorInventory::SLOT_HEAD,
			"chestplate" => ArmorInventory::SLOT_CHEST,
			"leggings" => ArmorInventory::SLOT_LEGS,
			"boots" => ArmorInventory::SLOT_FEET,
		];
		$newArmor = [];
		foreach($armorSlots as $name => $slot){
			$item = $player->getArmorInventory()->getItem($slot);
			if(!$item->isNull()){
				$newArmor[$name] = self::serializeItem($item);
			}
		}
		$newItems = [];
		foreach($player->getInventory()->getContents() as $slot => $item){
			if(!$item->isNull()){
				$newItems[$slot] = self::serializeItem($item);
			}
		}
		$target->armor = $newArmor;
		$target->items = $newItems;
		$this->saveKit($target);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function serializeItem(\pocketmine\item\Item $item) : array{
		$aliases = \pocketmine\item\StringToItemParser::getInstance()->lookupAliases($item);
		$id = $aliases[0] ?? strtolower(str_replace(" ", "_", $item->getVanillaName()));
		$data = [
			"item" => $id,
			"count" => $item->getCount(),
		];
		if($item->hasCustomName()){
			$data["name"] = $item->getCustomName();
		}
		if(!empty($item->getLore())){
			$data["lore"] = $item->getLore();
		}
		if($item instanceof \pocketmine\item\Durable && $item->isUnbreakable()){
			$data["unbreakable"] = true;
		}
		if($item instanceof \pocketmine\item\SplashPotion || $item instanceof \pocketmine\item\Potion){
			$data["potion"] = strtolower($item->getType()->name);
		}
		$enchs = [];
		foreach($item->getEnchantments() as $ei){
			$enchName = $ei->getType()->getName();
			$key = is_string($enchName) ? strtolower($enchName) : strtolower(str_replace(["enchantment.", " "], ["", "_"], $enchName->getText()));
			$enchs[$key] = $ei->getLevel();
		}
		if(!empty($enchs)){
			$data["enchantments"] = $enchs;
		}
		return $data;
	}
}
