<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;

abstract class BaseHeliumCommand extends Command{
	public function __construct(
		string $name,
		string $description,
		string $usageMessage,
		string $permission,
		protected readonly MessageService $messages,
		array $aliases = [],
	){
		parent::__construct($name, $description, $usageMessage, $aliases);
		$this->setPermission($permission);
	}

	protected function requirePlayer(CommandSender $sender) : ?Player{
		if(!($sender instanceof Player)){
			$this->messages->send($sender, "general.players-only");
			return null;
		}
		return $sender;
	}
}
