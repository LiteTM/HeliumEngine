<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\staff\StaffService;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class FreezeCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly StaffService $staffService,
	){
		parent::__construct("freeze", "Freeze or unfreeze a player", "/freeze <player>", "heliumplus.staff.freeze", $messages, ["ss"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$sender->hasPermission("heliumplus.staff.freeze") && !$sender->hasPermission("heliumplus.admin")){
			$this->messages->send($sender, "general.no-permission");
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		if(empty($args)){
			$this->messages->sendRaw($player, "Usage: §f" . $this->getUsage());
			return true;
		}
		$target = $this->server->getPlayerByPrefix($args[0]);
		if($target === null){
			$this->messages->send($player, "general.player-not-found", ["player" => $args[0]]);
			return true;
		}
		$this->staffService->toggleFreeze($player, $target);
		return true;
	}
}
