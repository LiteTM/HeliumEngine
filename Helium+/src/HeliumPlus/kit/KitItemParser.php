<?php
declare(strict_types=1);

namespace HeliumPlus\kit;

use pocketmine\block\StainedHardenedClay;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wool;
use pocketmine\color\Color;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\StringToEffectParser;
use pocketmine\item\Armor;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\StringToEnchantmentParser;
use pocketmine\item\Item;
use pocketmine\item\Potion;
use pocketmine\item\PotionType;
use pocketmine\item\SplashPotion;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use function explode;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function strtoupper;
use function strtolower;
use function trim;

final class KitItemParser{
	private function __construct(){
	}

	/**
	 * @param mixed $spec YAML string ("diamond_sword:1") or associative array
	 */
	public static function parseItem(mixed $spec, ?DyeColor $teamColor = null) : ?Item{
		if(is_string($spec)){
			$parts = explode(":", trim($spec));
			$name = strtolower(trim($parts[0]));
			$count = isset($parts[1]) && is_numeric($parts[1]) ? max(1, (int) $parts[1]) : 1;
			$item = self::resolveBaseItem($name, $teamColor);
			if($item === null){
				return null;
			}
			$item->setCount($count);
			return $item;
		}

		if(!is_array($spec) || !isset($spec["item"]) || !is_string($spec["item"])){
			return null;
		}

		$name = strtolower(trim($spec["item"]));
		$item = self::resolveBaseItem($name, $teamColor);
		if($item === null){
			return null;
		}

		$count = isset($spec["count"]) && is_numeric($spec["count"]) ? max(1, (int) $spec["count"]) : 1;
		$item->setCount($count);

		if(isset($spec["potion"]) && is_string($spec["potion"])){
			$potionType = self::parsePotionType($spec["potion"]);
			if($potionType !== null && ($item instanceof SplashPotion || $item instanceof Potion)){
				$item->setType($potionType);
			}
		}

		if(isset($spec["name"]) && is_string($spec["name"])){
			$item->setCustomName($spec["name"]);
		}

		if(isset($spec["lore"]) && is_array($spec["lore"])){
			$lore = [];
			foreach($spec["lore"] as $line){
				if(is_string($line)){
					$lore[] = $line;
				}
			}
			$item->setLore($lore);
		}

		if(is_bool($spec["unbreakable"] ?? null) && $spec["unbreakable"] && $item instanceof Durable){
			$item->setUnbreakable(true);
		}

		if($teamColor !== null && $item instanceof Armor && method_exists($item, "setCustomColor")){
			$item->setCustomColor($teamColor->getRgbValue());
		}elseif(isset($spec["color"]) && is_array($spec["color"]) && count($spec["color"]) >= 3 && $item instanceof Armor && method_exists($item, "setCustomColor")){
			$item->setCustomColor(new Color((int) $spec["color"][0], (int) $spec["color"][1], (int) $spec["color"][2]));
		}

		if(isset($spec["enchantments"]) && is_array($spec["enchantments"])){
			$parser = StringToEnchantmentParser::getInstance();
			foreach($spec["enchantments"] as $enchName => $level){
				if(!is_string($enchName) || !is_numeric($level)){
					continue;
				}
				$enchantment = $parser->parse(strtolower(trim($enchName)));
				if($enchantment !== null){
					$item->addEnchantment(new EnchantmentInstance($enchantment, max(1, (int) $level)));
				}
			}
		}

		return $item;
	}

	private static function resolveBaseItem(string $name, ?DyeColor $teamColor = null) : ?Item{
		if($teamColor !== null){
			if($name === "stained_clay" || $name === "hardened_clay" || $name === "terracotta"){
				$clay = VanillaBlocks::STAINED_CLAY();
				if($clay instanceof StainedHardenedClay){
					return $clay->setColor($teamColor)->asItem();
				}
			}
			if($name === "wool"){
				$wool = VanillaBlocks::WOOL();
				if($wool instanceof Wool){
					return $wool->setColor($teamColor)->asItem();
				}
			}
		}

		return match ($name) {
			"sugar_cane", "sugarcane" => VanillaBlocks::SUGARCANE()->asItem(),
			"stained_clay" => VanillaBlocks::STAINED_CLAY()->asItem(),
			"hardened_clay" => VanillaBlocks::HARDENED_CLAY()->asItem(),
			"steak", "cooked_beef" => VanillaItems::STEAK(),
			"slime_ball", "slimeball" => VanillaItems::SLIMEBALL(),
			"splash_potion" => VanillaItems::SPLASH_POTION(),
			"enchanted_golden_apple" => VanillaItems::ENCHANTED_GOLDEN_APPLE(),
			"mushroom_stew" => VanillaItems::MUSHROOM_STEW(),
			default => StringToItemParser::getInstance()->parse($name),
		};
	}

	public static function parsePotionType(string $name) : ?PotionType{
		$upper = strtoupper(trim($name));
		foreach(PotionType::cases() as $case){
			if($case->name === $upper){
				return $case;
			}
		}
		return null;
	}

	/**
	 * @param array{effect: string, amplifier: int, duration: int, visible: bool} $spec
	 */
	public static function parseEffect(array $spec) : ?EffectInstance{
		$effect = StringToEffectParser::getInstance()->parse(strtolower(trim($spec["effect"])));
		if($effect === null){
			return null;
		}
		return new EffectInstance(
			$effect,
			max(1, $spec["duration"]),
			max(0, $spec["amplifier"]),
			$spec["visible"],
			false,
		);
	}
}
