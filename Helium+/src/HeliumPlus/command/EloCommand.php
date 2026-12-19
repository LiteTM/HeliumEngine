<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\kit\KitManager;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\ranking\SeasonManager;
use pocketmine\command\CommandSender;
use pocketmine\Server;

final class EloCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly PlayerDataRepository $dataRepository,
		private readonly RankingManager $rankingManager,
		private readonly SeasonManager $seasonManager,
		private readonly KitManager $kitManager,
	){
		parent::__construct("elo", "Inspect ELO ratings and ranked divisions", "/elo [player] [kit]", "heliumplus.command.elo", $messages, ["rank", "rating"]);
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
		}else{
			$online = $this->server->getPlayerByPrefix($args[0]);
			$data = $online !== null
				? $this->dataRepository->getLoaded($online->getUniqueId()->toString())
				: $this->dataRepository->loadOfflineByName($args[0]);
			if($data === null){
				$this->messages->send($sender, "general.data-not-found", ["player" => $args[0]]);
				return true;
			}
		}

		$starting = $this->rankingManager->getStartingElo();
		if(isset($args[1])){
			$kit = $this->kitManager->get($args[1]);
			if($kit === null){
				$this->messages->send($sender, "general.unknown-kit", ["kit" => $args[1]]);
				return true;
			}
			$ks = $data->getKitStats($kit->id, $starting);
			$div = $this->rankingManager->getDivisionForElo($ks->elo);
			$this->messages->send($sender, "elo.kit-line", [
				"kit" => $kit->displayName,
				"elo" => $ks->elo,
				"division" => $div->name,
				"wins" => $ks->rankedWins,
				"losses" => $ks->rankedLosses,
			]);
			return true;
		}

		$globalDiv = $this->rankingManager->getDivisionForElo($data->globalElo);
		$this->messages->send($sender, "elo.summary", [
			"player" => $data->name,
			"global" => $data->globalElo,
			"division" => $globalDiv->name,
			"season" => $this->seasonManager->getCurrentSeason(),
		]);
		foreach($this->kitManager->getRankedKits() as $kit){
			$ks = $data->getKitStats($kit->id, $starting);
			if($ks->getRankedMatches() === 0 && $ks->elo === $starting){
				continue;
			}
			$div = $this->rankingManager->getDivisionForElo($ks->elo);
			$this->messages->send($sender, "elo.kit-line", [
				"kit" => $kit->displayName,
				"elo" => $ks->elo,
				"division" => $div->name,
				"wins" => $ks->rankedWins,
				"losses" => $ks->rankedLosses,
			], false);
		}
		return true;
	}
}
