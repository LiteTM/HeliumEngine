<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\ArenaType;
use HeliumPlus\config\MessageService;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\form\FormFactory;
use pocketmine\command\CommandSender;
use function strtolower;

final class FfaCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly ArenaManager $arenaManager,
		private readonly FfaManager $ffaManager,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("ffa", "Open the FFA menu or join an FFA arena", "/ffa [arena|leave]", "heliumplus.command.ffa", $messages);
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
			$this->formFactory->openFfaMenu($player);
			return true;
		}
		if(strtolower($args[0]) === "leave"){
			if(!$this->ffaManager->leave($player, false)){
				$this->messages->send($player, "general.nothing-to-leave");
			}
			return true;
		}
		$arena = $this->arenaManager->get($args[0]);
		if($arena === null || $arena->type !== ArenaType::FFA){
			$this->messages->send($player, "general.unknown-arena", ["arena" => $args[0]]);
			return true;
		}
		$this->ffaManager->join($player, $arena);
		return true;
	}
}
