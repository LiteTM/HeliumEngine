<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\player\PrivateMessageService;
use pocketmine\command\CommandSender;
use function implode;

final class ReplyCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly PrivateMessageService $pmService,
	){
		parent::__construct("reply", "Reply to the last player who messaged you", "/reply <message>", "heliumplus.command.reply", $messages, ["r"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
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
		$this->pmService->reply($player, implode(" ", $args));
		return true;
	}
}
