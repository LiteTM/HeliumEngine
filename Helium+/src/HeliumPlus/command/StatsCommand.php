<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\form\FormFactory;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\Server;

final class StatsCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly PlayerDataRepository $dataRepository,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("stats", "View player PvP statistics", "/stats [player]", "heliumplus.command.stats", $messages, ["profile"]);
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
			$data = $this->dataRepository->getLoaded($player->getUniqueId()->toString());
			if($data === null){
				return true;
			}
			$this->formFactory->openStatsMenu($player, $data);
			return true;
		}

		$targetOnline = $this->server->getPlayerByPrefix($args[0]);
		$data = $targetOnline !== null
			? $this->dataRepository->getLoaded($targetOnline->getUniqueId()->toString())
			: $this->dataRepository->loadOfflineByName($args[0]);
		if($data === null){
			$this->messages->send($sender, "general.data-not-found", ["player" => $args[0]]);
			return true;
		}
		if($sender instanceof Player){
			$this->formFactory->openStatsMenu($sender, $data);
		}else{
			$this->messages->sendRaw($sender, "§f{$data->name} §8| §7ELO: §f{$data->globalElo} §8| §7W/L: §f{$data->getTotalWins()}/{$data->getTotalLosses()} §8| §7KDR: §f{$data->getKdr()}");
		}
		return true;
	}
}
