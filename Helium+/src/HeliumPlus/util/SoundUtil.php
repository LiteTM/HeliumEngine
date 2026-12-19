<?php
declare(strict_types=1);

namespace HeliumPlus\util;

use HeliumPlus\data\PlayerDataRepository;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\player\Player;

final class SoundUtil{
	public function __construct(
		private readonly PlayerDataRepository $dataRepository
	){
	}

	public function playToPlayer(Player $player, string $soundName, float $volume = 1.0, float $pitch = 1.0) : void{
		if(!$player->isOnline() || !$player->isConnected()){
			return;
		}
		$data = $this->dataRepository->getLoaded($player->getUniqueId()->toString());
		if($data !== null && !$data->getSettings()->isSoundEffects()){
			return;
		}
		$pos = $player->getPosition();
		// Axolotl-PM (Bedrock v26.60, protocol 2225) PlaySoundPacket::create requires 10 parameters.
		$pk = PlaySoundPacket::create(
			$soundName,
			$pos->x,
			$pos->y,
			$pos->z,
			$volume,
			$pitch,
			0,
			false,
			null,
			null
		);
		$player->getNetworkSession()->sendDataPacket($pk);
	}

	public function playClick(Player $player) : void{
		$this->playToPlayer($player, "random.click", 0.6, 1.2);
	}

	public function playCountdown(Player $player, bool $final = false) : void{
		$this->playToPlayer($player, $final ? "note.pling" : "note.hat", 0.9, $final ? 1.5 : 1.0);
	}

	public function playSuccess(Player $player) : void{
		$this->playToPlayer($player, "random.levelup", 0.8, 1.15);
	}

	public function playScore(Player $player) : void{
		$this->playToPlayer($player, "random.orb", 1.0, 1.2);
	}

	public function playHitConfirm(Player $player) : void{
		$this->playToPlayer($player, "note.bass", 0.25, 1.8);
	}
}
