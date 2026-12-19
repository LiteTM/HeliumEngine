<?php
declare(strict_types=1);

namespace HeliumPlus\scoreboard;

use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\kit\KitManager;
use HeliumPlus\kit\WinCondition;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\util\TimeFormatter;
use pocketmine\network\mcpe\protocol\RemoveObjectivePacket;
use pocketmine\network\mcpe\protocol\SetDisplayObjectivePacket;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntry;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntryAction;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function count;
use function is_array;
use function is_string;
use function number_format;
use function strtolower;
use function time;

/**
 * Flicker-free dynamic scoreboard service targeting Axolotl-PM / Bedrock v26.60 (protocol 2225).
 * Only sends packets for lines whose displayed string actually changed.
 */
final class ScoreboardService{
	/** @var array<string, array{title: string, lines: array<int, string>}> uuid => last sent state */
	private array $playerCache = [];
	/** @var array<string, true> uuid => objective currently displayed */
	private array $displayed = [];

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly SessionManager $sessionManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly CombatTracker $combatTracker,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly RankingManager $rankingManager,
		private readonly KitManager $kitManager,
	){
	}

	public function isEnabled() : bool{
		return (bool) ($this->configManager->getScoreboard()["enabled"] ?? true);
	}

	public function getObjectiveName() : string{
		$name = $this->configManager->getScoreboard()["objective-name"] ?? "heliumplus";
		return is_string($name) && $name !== "" ? $name : "heliumplus";
	}

	public function updatePlayer(Player $player) : void{
		if(!$player->isOnline() || !$player->isConnected()){
			return;
		}
		$uuid = strtolower($player->getUniqueId()->toString());
		if(!$this->isEnabled()){
			$this->remove($player);
			return;
		}
		$data = $this->dataRepository->getLoaded($uuid);
		if($data !== null && !$data->getSettings()->isScoreboardVisible()){
			$this->remove($player);
			return;
		}
		$session = $this->sessionManager->get($uuid);
		if($session === null){
			return;
		}

		[$stateKey, $placeholders] = $this->buildStatePayload($player, $session->getState(), $uuid);
		$states = $this->configManager->getScoreboard()["states"] ?? [];
		$cfg = is_array($states[$stateKey] ?? null) ? $states[$stateKey] : [];
		$title = is_string($cfg["title"] ?? null) ? $cfg["title"] : "§l§fHELIUM§7+";
		$templateLines = is_array($cfg["lines"] ?? null) ? $cfg["lines"] : [];

		$cleanTemplate = [];
		foreach($templateLines as $line){
			if(is_string($line)){
				$cleanTemplate[] = $line;
			}
		}
		$formatted = ScoreboardLineFormatter::formatLines($cleanTemplate, $placeholders);
		$objective = $this->getObjectiveName();

		// Send objective packet if not yet shown or title changed.
		$prev = $this->playerCache[$uuid] ?? null;
		if(!isset($this->displayed[$uuid]) || $prev === null || $prev["title"] !== $title){
			if(isset($this->displayed[$uuid])){
				$player->getNetworkSession()->sendDataPacket(RemoveObjectivePacket::create($objective));
			}
			$player->getNetworkSession()->sendDataPacket(SetDisplayObjectivePacket::create(
				SetDisplayObjectivePacket::DISPLAY_SLOT_SIDEBAR,
				$objective,
				$title,
				"dummy",
				SetDisplayObjectivePacket::SORT_ORDER_ASCENDING
			));
			$this->displayed[$uuid] = true;
			$prev = ["title" => $title, "lines" => []];
		}

		// Diff lines: send only removed/changed scoreboard entries to prevent flickering.
		$removeEntries = [];
		$setEntries = [];

		foreach($prev["lines"] as $score => $oldText){
			if(!isset($formatted[$score]) || $formatted[$score] !== $oldText){
				$removeEntries[] = $this->makeRemoveEntry($score, $objective);
			}
		}
		foreach($formatted as $score => $newText){
			if(($prev["lines"][$score] ?? null) !== $newText){
				$setEntries[] = $this->makeFakePlayerEntry($score, $objective, $newText);
			}
		}

		if(!empty($removeEntries)){
			$player->getNetworkSession()->sendDataPacket(SetScorePacket::create($removeEntries));
		}
		if(!empty($setEntries)){
			$player->getNetworkSession()->sendDataPacket(SetScorePacket::create($setEntries));
		}

		$this->playerCache[$uuid] = [
			"title" => $title,
			"lines" => $formatted,
		];
	}

	public function updateAll() : void{
		if(!$this->isEnabled()){
			foreach($this->server->getOnlinePlayers() as $player){
				$this->remove($player);
			}
			return;
		}
		foreach($this->server->getOnlinePlayers() as $player){
			$this->updatePlayer($player);
		}
	}

	public function remove(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		if(isset($this->displayed[$uuid]) && $player->isOnline() && $player->isConnected()){
			$player->getNetworkSession()->sendDataPacket(RemoveObjectivePacket::create($this->getObjectiveName()));
		}
		unset($this->displayed[$uuid], $this->playerCache[$uuid]);
	}

	public function forget(string $uuid) : void{
		$key = strtolower($uuid);
		unset($this->displayed[$key], $this->playerCache[$key]);
	}

	/**
	 * @return array{0: string, 1: array<string, string|int|float>}
	 */
	private function buildStatePayload(Player $player, SessionState $state, string $uuid) : array{
		$data = $this->dataRepository->getLoaded($uuid);
		$ping = $player->getNetworkSession()->getPing() ?? 0;
		$now = time();

		$base = [
			"online" => count($this->server->getOnlinePlayers()),
			"in_queue" => $this->matchmakingManager->getTotalQueued(),
			"in_match" => $this->duelManager->getTotalPlayersInMatches(),
			"kills" => $data?->kills ?? 0,
			"deaths" => $data?->deaths ?? 0,
			"wins" => $data?->getTotalWins() ?? 0,
			"losses" => $data?->getTotalLosses() ?? 0,
			"elo" => $data?->globalElo ?? $this->rankingManager->getStartingElo(),
			"division" => $this->rankingManager->getDivisionForElo($data?->globalElo ?? $this->rankingManager->getStartingElo())->name,
			"ping" => $ping,
			"combo" => $this->combatTracker->getCombo($uuid),
			"cps" => $this->combatTracker->getCps($uuid),
			"ffa_kills" => $data?->ffaKills ?? 0,
			"ffa_deaths" => $data?->ffaDeaths ?? 0,
			"ffa_kdr" => number_format($data?->getFfaKdr() ?? 0.0, 2),
			"ffa_killstreak" => $data?->ffaKillstreak ?? 0,
		];

		if($state === SessionState::QUEUED){
			$entry = $this->matchmakingManager->getEntry($uuid);
			$kitName = $entry !== null ? ($this->kitManager->get($entry->kitId)?->displayName ?? ucfirst($entry->kitId)) : "Unknown";
			$queueType = ($entry !== null && $entry->ranked) ? "Ranked" : "Unranked";
			$wait = $entry !== null ? TimeFormatter::formatClock($entry->getWaitSeconds($now)) : "00:00";
			return ["queue", $base + [
				"kit" => $kitName,
				"queue_type" => $queueType,
				"wait_time" => $wait,
			]];
		}

		if($state === SessionState::DUEL){
			$match = $this->duelManager->getMatchOf($uuid);
			if($match !== null){
				$oppUuid = $match->getOpponentUuid($uuid);
				$oppPing = 0;
				if($oppUuid !== null){
					try{
						$oppPlayer = $this->server->getPlayerByUUID(Uuid::fromString($oppUuid));
						$oppPing = $oppPlayer?->getNetworkSession()->getPing() ?? 0;
					}catch(\InvalidArgumentException){
						$oppPing = 0;
					}
				}
				$myTeam = $match->getTeam($uuid);
				$oppTeam = $myTeam === 0 ? 1 : 0;
				$duration = TimeFormatter::formatClock($match->getElapsedSeconds($now));
				$payload = $base + [
					"kit" => $match->kit->displayName,
					"opponent" => $match->getOpponentName($uuid),
					"opponent_ping" => $oppPing,
					"duration" => $duration,
					"hits" => $match->getBoxingHits($uuid),
					"opponent_hits" => $oppUuid !== null ? $match->getBoxingHits($oppUuid) : 0,
					"score" => $match->getScore($myTeam),
					"opponent_score" => $match->getScore($oppTeam),
					"score_limit" => $match->kit->bridgeScoreLimit,
				];
				if($match->kit->winCondition === WinCondition::BOXING_HITS){
					return ["boxing", $payload];
				}
				if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
					return ["bridge", $payload];
				}
				return ["duel", $payload];
			}
		}

		if($state === SessionState::FFA){
			return ["ffa", $base];
		}

		if($state === SessionState::SPECTATING){
			$session = $this->sessionManager->get($uuid);
			$matchId = $session?->getSpectatingMatchId();
			$match = $matchId !== null ? $this->duelManager->getMatch($matchId) : null;
			return ["spectating", $base + [
				"kit" => $match?->kit->displayName ?? "Duel",
				"match_players" => $match !== null ? count($match->getParticipants()) : 0,
				"duration" => TimeFormatter::formatClock($match?->getElapsedSeconds($now) ?? 0),
			]];
		}

		return ["lobby", $base];
	}

	private function makeFakePlayerEntry(int $score, string $objective, string $text) : ScorePacketEntry{
		$entry = new ScorePacketEntry();
		$entry->scoreboardId = $score;
		$entry->objectiveName = $objective;
		$entry->score = $score;
		$entry->action = ScorePacketEntryAction::CHANGE_FAKE_PLAYER;
		$entry->customName = $text;
		return $entry;
	}

	private function makeRemoveEntry(int $score, string $objective) : ScorePacketEntry{
		$entry = new ScorePacketEntry();
		$entry->scoreboardId = $score;
		$entry->objectiveName = $objective;
		$entry->score = $score;
		$entry->action = ScorePacketEntryAction::REMOVE;
		return $entry;
	}
}
