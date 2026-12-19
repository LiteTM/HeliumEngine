<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\player\PrivateMessageService;
use pocketmine\command\CommandSender;
use pocketmine\Server;
use function array_shift;
use function implode;

final class MsgCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly PrivateMessageService $pmService,
	){
		parent::__construct("msg", "Send a private message to a player", "/msg <player> <message>", "heliumplus.command.msg", $messages, ["tell", "w", "whisper"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		if(count($args) < 2){
			$this->messages->sendRaw($player, "Usage: §f" . $this->getUsage());
			return true;
		}
		$targetName = array_shift($args);
		$target = $this->server->getPlayerByPrefix($targetName);
		if($target === null){
			$this->messages->send($player, "general.player-not-found", ["player" => $targetName]);
			return true;
		}
		$this->pmService->sendMessage($player, $target, implode(" ", $args));
		return true;
	}
}
