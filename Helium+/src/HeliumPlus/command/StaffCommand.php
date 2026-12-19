<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\staff\StaffService;
use pocketmine\command\CommandSender;

final class StaffCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly StaffService $staffService,
	){
		parent::__construct("staff", "Toggle Helium+ Staff Mode", "/staff", "heliumplus.command.staff", $messages, ["staffmode", "mod"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$sender->hasPermission("heliumplus.command.staff") && !$sender->hasPermission("heliumplus.admin")){
			$this->messages->send($sender, "general.no-permission");
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$this->staffService->toggleStaffMode($player);
		return true;
	}
}
