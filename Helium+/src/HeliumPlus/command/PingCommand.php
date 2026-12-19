<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class PingCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
	){
		parent::__construct("ping", "Check your or another player's latency", "/ping [player]", "heliumplus.command.ping", $messages);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		if(empty($args)){
			$player = $this->requirePlayer($sender);
			if($player === null){
				return true;
			}
			$ping = $player->getNetworkSession()->getPing() ?? 0;
			$this->messages->send($player, "ping.self", ["ping" => $ping]);
			return true;
		}
		$target = $this->server->getPlayerByPrefix($args[0]);
		if($target === null){
			$this->messages->send($sender, "general.player-not-found", ["player" => $args[0]]);
			return true;
		}
		$ping = $target->getNetworkSession()->getPing() ?? 0;
		$this->messages->send($sender, "ping.other", ["player" => $target->getName(), "ping" => $ping]);
		return true;
	}
}
