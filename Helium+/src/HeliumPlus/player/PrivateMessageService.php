<?php
declare(strict_types=1);

namespace HeliumPlus\player;

use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\session\SessionManager;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;

final class PrivateMessageService{
	public function __construct(
		private readonly Server $server,
		private readonly SessionManager $sessionManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly MessageService $messages,
	){
	}

	public function sendMessage(Player $sender, Player $target, string $message) : bool{
		if($sender->getUniqueId()->equals($target->getUniqueId())){
			$this->messages->send($sender, "msg.self-msg");
			return false;
		}
		$senderData = $this->dataRepository->getLoaded($sender->getUniqueId()->toString());
		$targetData = $this->dataRepository->getLoaded($target->getUniqueId()->toString());

		if($targetData !== null){
			if(!$targetData->getSettings()->isPrivateMessagesEnabled()){
				$this->messages->send($sender, "msg.disabled", ["player" => $target->getName()]);
				return false;
			}
			if($targetData->isBlocked($sender->getUniqueId()->toString()) || $targetData->isBlocked($sender->getName())){
				$this->messages->send($sender, "general.blocked-player", ["player" => $target->getName()]);
				return false;
			}
		}
		if($senderData !== null && ($senderData->isBlocked($target->getUniqueId()->toString()) || $senderData->isBlocked($target->getName()))){
			$this->messages->send($sender, "general.blocked-player", ["player" => $target->getName()]);
			return false;
		}

		$clean = trim($message);
		if($clean === ""){
			return false;
		}

		$sender->sendMessage($this->messages->get("msg.format-sender", [
			"target" => $target->getName(),
			"message" => $clean,
		], false));
		$target->sendMessage($this->messages->get("msg.format-target", [
			"sender" => $sender->getName(),
			"message" => $clean,
		], false));

		$senderSession = $this->sessionManager->get($sender->getUniqueId()->toString());
		$targetSession = $this->sessionManager->get($target->getUniqueId()->toString());
		$senderSession?->setLastMessagePartnerUuid($target->getUniqueId()->toString());
		$targetSession?->setLastMessagePartnerUuid($sender->getUniqueId()->toString());
		return true;
	}

	public function reply(Player $sender, string $message) : bool{
		$session = $this->sessionManager->get($sender->getUniqueId()->toString());
		$partnerUuid = $session?->getLastMessagePartnerUuid();
		if($partnerUuid === null){
			$this->messages->send($sender, "msg.no-reply");
			return false;
		}
		try{
			$target = $this->server->getPlayerByUUID(Uuid::fromString($partnerUuid));
		}catch(\InvalidArgumentException){
			$target = null;
		}
		if($target === null || !$target->isOnline()){
			$this->messages->send($sender, "msg.no-reply");
			return false;
		}
		return $this->sendMessage($sender, $target, $message);
	}
}
