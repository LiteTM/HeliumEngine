<?php
declare(strict_types=1);

namespace HeliumPlus\config;

use pocketmine\command\CommandSender;
use function is_string;
use function str_replace;

final class MessageService{
	public function __construct(
		private readonly ConfigManager $configManager
	){
	}

	public function getPrefix() : string{
		$prefix = $this->configManager->resolve($this->configManager->getMessages(), "prefix");
		if(is_string($prefix)){
			return $prefix;
		}
		return $this->configManager->getString("branding.prefix", "§8[§l§fHelium§7+§r§8] §7");
	}

	/**
	 * @param array<string, string|int|float> $replacements
	 */
	public function get(string $key, array $replacements = [], bool $withPrefix = false) : string{
		$raw = $this->configManager->resolve($this->configManager->getMessages(), $key);
		$text = is_string($raw) ? $raw : $key;
		foreach($replacements as $placeholder => $value){
			$text = str_replace("{" . $placeholder . "}", (string) $value, $text);
		}
		return $withPrefix ? $this->getPrefix() . $text : $text;
	}

	/**
	 * @param array<string, string|int|float> $replacements
	 */
	public function send(CommandSender $sender, string $key, array $replacements = [], bool $withPrefix = true) : void{
		$sender->sendMessage($this->get($key, $replacements, $withPrefix));
	}

	public function sendRaw(CommandSender $sender, string $message, bool $withPrefix = true) : void{
		$sender->sendMessage($withPrefix ? $this->getPrefix() . $message : $message);
	}
}
