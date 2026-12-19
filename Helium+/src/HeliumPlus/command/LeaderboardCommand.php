<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\form\FormFactory;
use HeliumPlus\ranking\LeaderboardService;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use function is_float;
use function number_format;
use function strtolower;

final class LeaderboardCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly ConfigManager $configManager,
		private readonly LeaderboardService $leaderboardService,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("leaderboard", "View competitive leaderboards", "/leaderboard [category]", "heliumplus.command.leaderboard", $messages, ["lb", "top"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		if(empty($args)){
			if($sender instanceof Player){
				$this->formFactory->openLeaderboardsMenu($sender);
				return true;
			}
			$category = "elo";
		}else{
			$category = strtolower($args[0]);
		}

		if($sender instanceof Player){
			$this->formFactory->openLeaderboardView($sender, $category, ucfirst($category));
			return true;
		}

		$limit = $this->configManager->getInt("leaderboard.page-size", 10);
		$entries = $this->leaderboardService->getTop($category, $limit);
		$this->messages->sendRaw($sender, "§l§fLEADERBOARD ({$category})");
		foreach($entries as $i => $row){
			$val = is_float($row["value"]) ? number_format($row["value"], 2) : (string) $row["value"];
			$this->messages->sendRaw($sender, "§8#" . ($i + 1) . " §f{$row["name"]} §8- §7{$val}", false);
		}
		return true;
	}
}
