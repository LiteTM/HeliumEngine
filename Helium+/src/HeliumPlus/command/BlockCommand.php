<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class BlockCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly PlayerDataRepository $dataRepository,
	){
		parent::__construct("block", "Block or unblock a player from messaging and inviting you", "/block <player>", "heliumplus.command.block", $messages, ["ignore"]);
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
		$target = $this->server->getPlayerByPrefix($args[0]);
		$targetId = $target !== null ? $target->getUniqueId()->toString() : $args[0];
		$targetName = $target !== null ? $target->getName() : $args[0];
		if($target !== null && $target->getUniqueId()->equals($player->getUniqueId())){
			$this->messages->sendRaw($player, "You cannot block yourself.");
			return true;
		}
		$data = $this->dataRepository->getLoaded($player->getUniqueId()->toString());
		if($data === null){
			return true;
		}
		$blocked = $data->toggleBlock($targetId);
		$this->messages->sendRaw($player, $blocked ? "Blocked §f{$targetName}§7." : "Unblocked §f{$targetName}§7.");
		return true;
	}
}
