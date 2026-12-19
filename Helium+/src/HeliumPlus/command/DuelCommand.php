<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\kit\KitManager;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class DuelCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly KitManager $kitManager,
		private readonly DuelManager $duelManager,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("duel", "Challenge another player to a duel", "/duel <player> [kit]", "heliumplus.command.duel", $messages);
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
		if($target === null){
			$this->messages->send($player, "general.player-not-found", ["player" => $args[0]]);
			return true;
		}
		if(!isset($args[1])){
			$this->formFactory->openDuelRequestMenu($player, $target);
			return true;
		}
		$kit = $this->kitManager->get($args[1]);
		if($kit === null){
			$this->messages->send($player, "general.unknown-kit", ["kit" => $args[1]]);
			return true;
		}
		$this->duelManager->sendDuelRequest($player, $target, $kit, false);
		return true;
	}
}
