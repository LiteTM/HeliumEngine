<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\config\MessageService;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\kit\KitManager;
use HeliumPlus\party\PartyManager;
use HeliumPlus\session\SessionManager;
use pocketmine\command\CommandSender;
use pocketmine\Server;
use function count;
use function strtolower;

final class PartyCommand extends BaseHeliumCommand{
	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly PartyManager $partyManager,
		private readonly SessionManager $sessionManager,
		private readonly KitManager $kitManager,
		private readonly DuelManager $duelManager,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("party", "Create and manage competitive parties", "/party [create|invite|accept|deny|leave|kick|disband|duel|ffa|info]", "heliumplus.command.party", $messages, ["p"]);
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
			$this->formFactory->openPartyMenu($player);
			return true;
		}

		$sub = strtolower($args[0]);
		switch($sub){
			case "create":
				$this->partyManager->create($player);
				break;
			case "invite":
				if(!isset($args[1])){
					$this->messages->sendRaw($player, "Usage: §f/party invite <player>");
					return true;
				}
				$target = $this->server->getPlayerByPrefix($args[1]);
				if($target === null){
					$this->messages->send($player, "general.player-not-found", ["player" => $args[1]]);
					return true;
				}
				$this->partyManager->invite($player, $target);
				break;
			case "accept":
				if(!isset($args[1])){
					$this->messages->sendRaw($player, "Usage: §f/party accept <leader>");
					return true;
				}
				$this->partyManager->accept($player, $args[1]);
				break;
			case "deny":
				if(!isset($args[1])){
					$this->messages->sendRaw($player, "Usage: §f/party deny <leader>");
					return true;
				}
				$this->partyManager->deny($player, $args[1]);
				break;
			case "leave":
				$party = $this->partyManager->getPartyOf($player->getUniqueId()->toString());
				if($party === null){
					$this->messages->send($player, "party.not-in-party");
					return true;
				}
				$this->partyManager->leave($player->getUniqueId()->toString());
				break;
			case "kick":
				if(!isset($args[1])){
					$this->messages->sendRaw($player, "Usage: §f/party kick <player>");
					return true;
				}
				$target = $this->server->getPlayerByPrefix($args[1]);
				if($target === null){
					$this->messages->send($player, "general.player-not-found", ["player" => $args[1]]);
					return true;
				}
				$this->partyManager->kick($player, $target);
				break;
			case "disband":
				$this->partyManager->disband($player);
				break;
			case "info":
				$party = $this->partyManager->getPartyOf($player->getUniqueId()->toString());
				if($party === null){
					$this->messages->send($player, "party.not-in-party");
					return true;
				}
				$names = [];
				foreach($party->getMembers() as $uuid => $name){
					$names[] = $party->isLeader($uuid) ? "§f{$name} §8(Leader)" : "§7{$name}";
				}
				$this->messages->sendRaw($player, "Party (§f{$party->getSize()}§7): " . implode("§8, ", $names));
				break;
			case "duel":
			case "ffa":
				$party = $this->partyManager->getPartyOf($player->getUniqueId()->toString());
				if($party === null){
					$this->messages->send($player, "party.not-in-party");
					return true;
				}
				if(!$party->isLeader($player->getUniqueId()->toString())){
					$this->messages->send($player, "party.leader-only");
					return true;
				}
				$kitId = $args[1] ?? "nodebuff";
				$kit = $this->kitManager->get($kitId);
				if($kit === null){
					$this->messages->send($player, "general.unknown-kit", ["kit" => $kitId]);
					return true;
				}
				$members = $this->partyManager->getOnlineMembers($party);
				if(count($members) < 2){
					$this->messages->send($player, "queue.party-too-small");
					return true;
				}
				foreach($members as $m){
					$ms = $this->sessionManager->get($m->getUniqueId()->toString());
					if($ms === null || !$ms->isInLobby()){
						$this->messages->send($player, "duel.target-busy", ["player" => $m->getName()]);
						return true;
					}
				}
				if($sub === "ffa"){
					$match = $this->duelManager->createMatch($kit, $members, [], false, true, true);
				}else{
					[$teamA, $teamB] = $this->partyManager->splitIntoTeams($party);
					$match = $this->duelManager->createMatch($kit, $teamA, $teamB, false, true, false);
				}
				if($match === null){
					$this->messages->send($player, "queue.no-arena", ["kit" => $kit->displayName]);
					return true;
				}
				$this->partyManager->broadcast($party, $this->messages->get("party.match-started", [
					"mode" => $sub === "ffa" ? "FFA" : "Duel",
					"kit" => $kit->displayName,
				], true));
				break;
			default:
				$this->formFactory->openPartyMenu($player);
				break;
		}
		return true;
	}
}
