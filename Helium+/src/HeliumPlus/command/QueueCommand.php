<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\form\FormFactory;
use pocketmine\command\CommandSender;
use function strtolower;

final class QueueCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("queue", "Join a ranked or unranked matchmaking queue", "/queue [kit] [ranked|unranked]", "heliumplus.command.queue", $messages, ["q"]);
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
			$this->formFactory->openQueueMenu($player, false);
			return true;
		}
		$modeArg = strtolower($args[0]);
		if($modeArg === "ranked" || $modeArg === "unranked"){
			if(isset($args[1])){
				$this->formFactory->tryJoinQueue($player, $args[1], $modeArg === "ranked");
			}else{
				$this->formFactory->openQueueMenu($player, $modeArg === "ranked");
			}
			return true;
		}
		$ranked = isset($args[1]) && strtolower($args[1]) === "ranked";
		$this->formFactory->tryJoinQueue($player, $args[0], $ranked);
		return true;
	}
}
