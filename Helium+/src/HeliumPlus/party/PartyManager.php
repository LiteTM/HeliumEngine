<?php
declare(strict_types=1);

namespace HeliumPlus\party;

use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\session\SessionManager;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function array_values;
use function count;
use function random_bytes;
use function bin2hex;
use function strtolower;

final class PartyManager{
	/** @var array<string, Party> partyId => Party */
	private array $parties = [];
	/** @var array<string, string> playerUuid => partyId */
	private array $playerParty = [];

	public function __construct(
		private readonly Server $server,
		private readonly SessionManager $sessionManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly MessageService $messages,
		private int $maxSize = 8,
		private int $inviteExpireSeconds = 60,
	){
	}

	public function updateSettings(int $maxSize, int $inviteExpireSeconds) : void{
		$this->maxSize = $maxSize;
		$this->inviteExpireSeconds = $inviteExpireSeconds;
	}

	public function getPartyById(string $partyId) : ?Party{
		return $this->parties[$partyId] ?? null;
	}

	public function getPartyOf(string $uuid) : ?Party{
		$partyId = $this->playerParty[strtolower($uuid)] ?? null;
		return $partyId !== null ? ($this->parties[$partyId] ?? null) : null;
	}

	public function create(Player $leader) : ?Party{
		$uuid = strtolower($leader->getUniqueId()->toString());
		if(isset($this->playerParty[$uuid])){
			$this->messages->send($leader, "party.already-in-party");
			return null;
		}
		$id = "party_" . bin2hex(random_bytes(4));
		$party = new Party($id, $uuid, $leader->getName());
		$this->parties[$id] = $party;
		$this->playerParty[$uuid] = $id;
		$this->sessionManager->get($uuid)?->setPartyId($id);
		$this->messages->send($leader, "party.created");
		return $party;
	}

	public function invite(Player $sender, Player $target) : bool{
		$party = $this->getPartyOf($sender->getUniqueId()->toString());
		if($party === null){
			$party = $this->create($sender);
			if($party === null){
				return false;
			}
		}
		if(!$party->isLeader($sender->getUniqueId()->toString())){
			$this->messages->send($sender, "party.leader-only");
			return false;
		}
		if($party->getSize() >= $this->maxSize){
			$this->messages->send($sender, "party.full", ["max" => $this->maxSize]);
			return false;
		}
		$targetUuid = strtolower($target->getUniqueId()->toString());
		if(isset($this->playerParty[$targetUuid])){
			$this->messages->sendRaw($sender, "§f{$target->getName()} §7is already in a party.");
			return false;
		}
		$targetData = $this->dataRepository->getLoaded($targetUuid);
		if($targetData !== null){
			if(!$targetData->getSettings()->isPartyInvitesEnabled()){
				$this->messages->send($sender, "party.invites-disabled", ["player" => $target->getName()]);
				return false;
			}
			if($targetData->isBlocked($sender->getUniqueId()->toString()) || $targetData->isBlocked($sender->getName())){
				$this->messages->send($sender, "general.blocked-player", ["player" => $target->getName()]);
				return false;
			}
		}

		$party->addInvite($targetUuid, $this->inviteExpireSeconds);
		$this->messages->send($sender, "party.invited-sender", ["player" => $target->getName()]);
		$this->messages->send($target, "party.invited-target", ["sender" => $sender->getName()]);
		return true;
	}

	public function accept(Player $player, string $leaderName) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(isset($this->playerParty[$uuid])){
			$this->messages->send($player, "party.already-in-party");
			return false;
		}
		$found = null;
		foreach($this->parties as $party){
			$leader = $this->resolvePlayer($party->getLeaderUuid());
			if($leader !== null && strtolower($leader->getName()) === strtolower($leaderName) && $party->hasInvite($uuid)){
				$found = $party;
				break;
			}
		}
		if($found === null){
			$this->messages->send($player, "party.no-invite", ["player" => $leaderName]);
			return false;
		}
		if($found->getSize() >= $this->maxSize){
			$this->messages->send($player, "party.full", ["max" => $this->maxSize]);
			return false;
		}
		$found->addMember($uuid, $player->getName());
		$this->playerParty[$uuid] = $found->id;
		$this->sessionManager->get($uuid)?->setPartyId($found->id);
		$this->broadcast($found, $this->messages->get("party.joined", ["player" => $player->getName()], true));
		return true;
	}

	public function deny(Player $player, string $leaderName) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		foreach($this->parties as $party){
			$leader = $this->resolvePlayer($party->getLeaderUuid());
			if($leader !== null && strtolower($leader->getName()) === strtolower($leaderName) && $party->hasInvite($uuid)){
				$party->removeInvite($uuid);
				$this->messages->sendRaw($player, "Denied party invitation from §f{$leader->getName()}§7.");
				return true;
			}
		}
		$this->messages->send($player, "party.no-invite", ["player" => $leaderName]);
		return false;
	}

	public function leave(string $uuid, bool $silent = false) : void{
		$key = strtolower($uuid);
		$party = $this->getPartyOf($key);
		if($party === null){
			return;
		}
		$name = $party->getMembers()[$key] ?? "Player";
		$wasLeader = $party->isLeader($key);
		$party->removeMember($key);
		unset($this->playerParty[$key]);
		$this->sessionManager->get($key)?->setPartyId(null);

		if($party->getSize() === 0){
			unset($this->parties[$party->id]);
			return;
		}
		if(!$silent){
			$this->broadcast($party, $this->messages->get("party.left", ["player" => $name], true));
			if($wasLeader){
				$newLeaderName = $party->getMembers()[$party->getLeaderUuid()] ?? "Player";
				$this->broadcast($party, $this->messages->getPrefix() . "§f{$newLeaderName} §7is now the party leader.");
			}
		}
	}

	public function kick(Player $leader, Player $target) : bool{
		$party = $this->getPartyOf($leader->getUniqueId()->toString());
		if($party === null){
			$this->messages->send($leader, "party.not-in-party");
			return false;
		}
		if(!$party->isLeader($leader->getUniqueId()->toString())){
			$this->messages->send($leader, "party.leader-only");
			return false;
		}
		$targetUuid = strtolower($target->getUniqueId()->toString());
		if(!$party->hasMember($targetUuid) || $targetUuid === strtolower($leader->getUniqueId()->toString())){
			$this->messages->send($leader, "general.player-not-found", ["player" => $target->getName()]);
			return false;
		}
		$party->removeMember($targetUuid);
		unset($this->playerParty[$targetUuid]);
		$this->sessionManager->get($targetUuid)?->setPartyId(null);
		$this->messages->send($target, "party.you-were-kicked");
		$this->broadcast($party, $this->messages->get("party.kicked", ["player" => $target->getName()], true));
		return true;
	}

	public function disband(Player $leader) : bool{
		$party = $this->getPartyOf($leader->getUniqueId()->toString());
		if($party === null){
			$this->messages->send($leader, "party.not-in-party");
			return false;
		}
		if(!$party->isLeader($leader->getUniqueId()->toString())){
			$this->messages->send($leader, "party.leader-only");
			return false;
		}
		$msg = $this->messages->get("party.disbanded", [], true);
		foreach($party->getMemberUuids() as $memberUuid){
			unset($this->playerParty[$memberUuid]);
			$this->sessionManager->get($memberUuid)?->setPartyId(null);
			$p = $this->resolvePlayer($memberUuid);
			$p?->sendMessage($msg);
		}
		unset($this->parties[$party->id]);
		return true;
	}

	/**
	 * Splits online members into two balanced teams for party duels.
	 * @return array{0: list<Player>, 1: list<Player>}
	 */
	public function splitIntoTeams(Party $party) : array{
		$online = $this->getOnlineMembers($party);
		$teamA = [];
		$teamB = [];
		foreach(array_values($online) as $index => $player){
			if($index % 2 === 0){
				$teamA[] = $player;
			}else{
				$teamB[] = $player;
			}
		}
		return [$teamA, $teamB];
	}

	/**
	 * @return list<Player>
	 */
	public function getOnlineMembers(Party $party) : array{
		$result = [];
		foreach($party->getMemberUuids() as $uuid){
			$player = $this->resolvePlayer($uuid);
			if($player !== null && $player->isOnline()){
				$result[] = $player;
			}
		}
		return $result;
	}

	private function resolvePlayer(string $uuid) : ?Player{
		try{
			return $this->server->getPlayerByUUID(Uuid::fromString($uuid));
		}catch(\InvalidArgumentException){
			return null;
		}
	}

	public function broadcast(Party $party, string $message) : void{
		foreach($this->getOnlineMembers($party) as $member){
			$member->sendMessage($message);
		}
	}

	public function pruneInvites() : void{
		foreach($this->parties as $party){
			$party->pruneExpiredInvites();
		}
	}

	public function getPartyCount() : int{
		return count($this->parties);
	}
}
