<?php
declare(strict_types=1);

namespace HeliumPlus\task;

use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\kit\KitManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\party\PartyManager;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\scoreboard\ScoreboardService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use pocketmine\scheduler\Task;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function count;
use function time;

/**
 * Single centralized repeating task driving queues, matches, FFA cleanup, scoreboards,
 * actionbar combat metrics, and periodic player data autosaves.
 */
final class EngineTickTask extends Task{
	private int $tickCount = 0;
	private int $lastAutosaveAt = 0;
	private int $lastSecondAt = 0;

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly PartyManager $partyManager,
		private readonly KitManager $kitManager,
		private readonly RankingManager $rankingManager,
		private readonly CombatTracker $combatTracker,
		private readonly PlayerDataRepository $dataRepository,
		private readonly ScoreboardService $scoreboardService,
	){
		$now = time();
		$this->lastAutosaveAt = $now;
		$this->lastSecondAt = $now;
	}

	public function onRun() : void{
		$this->tickCount++;
		$now = time();

		// Per-second engine updates (match timers, matchmaking pairing, FFA cleanup, invite pruning).
		if($now > $this->lastSecondAt){
			$this->lastSecondAt = $now;
			$this->processMatchmaking();
			$this->duelManager->tick();
			$this->ffaManager->tick();
			$this->partyManager->pruneInvites();
		}

		// Scoreboard diff refresh (configurable interval, default 10 ticks).
		$sbInterval = max(5, (int) ($this->configManager->getScoreboard()["update-interval-ticks"] ?? 10));
		if($this->tickCount % $sbInterval === 0){
			$this->scoreboardService->updateAll();
		}

		// Optional actionbar CPS / Combo display only for active Duel or FFA fighters.
		$abInterval = max(5, $this->configManager->getInt("combat.actionbar-update-ticks", 10));
		if($this->tickCount % $abInterval === 0){
			$this->updateCombatActionBars();
		}

		// Periodic autosave of dirty player files only (never touches disk during hits).
		$autosaveSec = max(30, $this->configManager->getInt("storage.autosave-interval-seconds", 120));
		if(($now - $this->lastAutosaveAt) >= $autosaveSec){
			$this->lastAutosaveAt = $now;
			$this->dataRepository->saveAllDirty();
		}
	}

	private function processMatchmaking() : void{
		$pairs = $this->matchmakingManager->findMatches();
		foreach($pairs as [$entryA, $entryB]){
			$kit = $this->kitManager->get($entryA->kitId);
			if($kit === null){
				$this->matchmakingManager->dequeue($entryA->uuid, true);
				$this->matchmakingManager->dequeue($entryB->uuid, true);
				continue;
			}
			try{
				$playerA = $this->server->getPlayerByUUID(Uuid::fromString($entryA->uuid));
				$playerB = $this->server->getPlayerByUUID(Uuid::fromString($entryB->uuid));
			}catch(\InvalidArgumentException){
				$this->matchmakingManager->dequeue($entryA->uuid, true);
				$this->matchmakingManager->dequeue($entryB->uuid, true);
				continue;
			}
			if($playerA === null || !$playerA->isOnline()){
				$this->matchmakingManager->dequeue($entryA->uuid, true);
				continue;
			}
			if($playerB === null || !$playerB->isOnline()){
				$this->matchmakingManager->dequeue($entryB->uuid, true);
				continue;
			}

			$match = $this->duelManager->createMatch($kit, [$playerA], [$playerB], $entryA->ranked, false, false);
			if($match === null){
				// Leave players queued and throttle arena-unavailable notices.
				$now = time();
				foreach([$entryA, $entryB] as $idx => $entry){
					$p = $idx === 0 ? $playerA : $playerB;
					$sess = $this->sessionManager->get($entry->uuid);
					if($sess !== null && ($now - $sess->getLastQueueNoticeAt()) >= 10){
						$sess->setLastQueueNoticeAt($now);
						$this->messages->send($p, "queue.no-arena", ["kit" => $kit->displayName]);
					}
				}
				continue;
			}

			$this->matchmakingManager->consumePair($entryA, $entryB);
			$queueLabel = $entryA->ranked ? "Ranked" : "Unranked";
			$this->messages->send($playerA, "queue.match-found", [
				"opponent" => $playerB->getName(),
				"kit" => $kit->displayName,
				"queue" => $queueLabel,
			]);
			$this->messages->send($playerB, "queue.match-found", [
				"opponent" => $playerA->getName(),
				"kit" => $kit->displayName,
				"queue" => $queueLabel,
			]);
		}
	}

	private function updateCombatActionBars() : void{
		foreach($this->sessionManager->all() as $uuid => $session){
			if($session->getState() !== SessionState::DUEL && $session->getState() !== SessionState::FFA){
				continue;
			}
			$data = $this->dataRepository->getLoaded($uuid);
			if($data === null){
				continue;
			}
			$showCps = $data->getSettings()->isCpsDisplayEnabled();
			$showCombo = $data->getSettings()->isComboDisplayEnabled();
			if(!$showCps && !$showCombo){
				continue;
			}
			try{
				$player = $this->server->getPlayerByUUID(Uuid::fromString($uuid));
			}catch(\InvalidArgumentException){
				continue;
			}
			if($player === null || !$player->isOnline()){
				continue;
			}
			$parts = [];
			if($showCps){
				$parts[] = "§7CPS: §f" . $this->combatTracker->getCps($uuid);
			}
			if($showCombo){
				$combo = $this->combatTracker->getCombo($uuid);
				if($combo > 0){
					$parts[] = "§7Combo: §f" . $combo;
				}
			}
			if(!empty($parts)){
				$player->sendActionBarMessage(implode(" §8| ", $parts));
			}
		}
	}
}
