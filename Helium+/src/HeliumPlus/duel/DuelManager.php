<?php
declare(strict_types=1);

namespace HeliumPlus\duel;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\ArenaManager;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\MatchHistoryEntry;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\KitManager;
use HeliumPlus\kit\WinCondition;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\ranking\LeaderboardService;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\session\SessionManager;
use HeliumPlus\session\SessionState;
use HeliumPlus\spectator\SpectatorService;
use HeliumPlus\util\SoundUtil;
use HeliumPlus\util\TimeFormatter;
use pocketmine\block\utils\DyeColor;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\projectile\Projectile;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function array_values;
use function bin2hex;
use function count;
use function random_bytes;
use function strtolower;
use function time;

final class DuelManager{
	/** @var array<string, DuelMatch> matchId => DuelMatch */
	private array $matches = [];
	/** @var array<string, string> playerUuid => matchId */
	private array $playerMatch = [];
	/** @var array<string, DuelRequest> "targetUuid:senderUuid" => DuelRequest */
	private array $requests = [];
	/** @var array<string, RematchOffer> playerUuid => RematchOffer */
	private array $rematchOffers = [];
	/** @var array<string, string> disconnectedUuid => matchId */
	private array $pendingReconnects = [];

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly ArenaManager $arenaManager,
		private readonly KitManager $kitManager,
		private readonly CombatTracker $combatTracker,
		private readonly PlayerDataRepository $dataRepository,
		private readonly RankingManager $rankingManager,
		private readonly LeaderboardService $leaderboardService,
		private readonly LobbyService $lobbyService,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly SpectatorService $spectatorService,
		private readonly SoundUtil $soundUtil,
	){
	}

	/**
	 * @return array<string, DuelMatch>
	 */
	public function getActiveMatches() : array{
		return $this->matches;
	}

	public function getMatch(string $matchId) : ?DuelMatch{
		return $this->matches[$matchId] ?? null;
	}

	public function getMatchOf(string $uuid) : ?DuelMatch{
		$matchId = $this->playerMatch[strtolower($uuid)] ?? null;
		return $matchId !== null ? ($this->matches[$matchId] ?? null) : null;
	}

	public function getPendingReconnectMatch(string $uuid) : ?DuelMatch{
		$matchId = $this->pendingReconnects[strtolower($uuid)] ?? null;
		return $matchId !== null ? ($this->matches[$matchId] ?? null) : null;
	}

	public function getActiveMatchCount() : int{
		return count($this->matches);
	}

	public function getTotalPlayersInMatches() : int{
		return count($this->playerMatch);
	}

	public function getFightingCountForKit(string $kitId) : int{
		$kitLower = strtolower($kitId);
		$total = 0;
		foreach($this->matches as $match){
			if($match->kit->id === $kitLower && !$match->getState()->isFinished()){
				$total += count($match->getParticipants());
			}
		}
		return $total;
	}

	/**
	 * @param list<Player> $teamA
	 * @param list<Player> $teamB
	 */
	public function createMatch(
		Kit $kit,
		array $teamA,
		array $teamB,
		bool $ranked = false,
		bool $isPrivate = false,
		bool $isPartyFfa = false,
	) : ?DuelMatch{
		if(empty($teamA) || (!$isPartyFfa && empty($teamB))){
			return null;
		}
		$matchId = "duel_" . bin2hex(random_bytes(5));
		$arena = $this->arenaManager->allocateForKit($kit, $matchId);
		if($arena === null){
			return null;
		}

		$worldManager = $this->server->getWorldManager();
		if(!$worldManager->isWorldLoaded($arena->worldName) && $worldManager->isWorldGenerated($arena->worldName)){
			$worldManager->loadWorld($arena->worldName);
		}
		$world = $worldManager->getWorldByName($arena->worldName);
		if($world === null){
			$this->arenaManager->release($arena->id, $matchId);
			return null;
		}

		$mapA = [];
		foreach($teamA as $p){
			$mapA[strtolower($p->getUniqueId()->toString())] = $p->getName();
		}
		$mapB = [];
		foreach($teamB as $p){
			$mapB[strtolower($p->getUniqueId()->toString())] = $p->getName();
		}

		$match = new DuelMatch(
			id: $matchId,
			kit: $kit,
			arena: $arena,
			ranked: $ranked && !$isPrivate && !$isPartyFfa && count($mapA) === 1 && count($mapB) === 1,
			isPrivate: $isPrivate,
			isPartyFfa: $isPartyFfa,
			teamA: $mapA,
			teamB: $mapB,
			countdownSeconds: $this->configManager->getInt("duel.countdown-seconds", 5),
			endingSeconds: $this->configManager->getInt("duel.ending-duration-seconds", 4),
			cleanupSeconds: $this->configManager->getInt("duel.cleanup-duration-seconds", 1),
		);

		$this->matches[$matchId] = $match;
		$allPlayers = array_values($teamA);
		foreach($teamB as $p){
			$allPlayers[] = $p;
		}

		foreach($allPlayers as $player){
			$uuid = strtolower($player->getUniqueId()->toString());
			// Ensure player is removed from any matchmaking queue first.
			$this->matchmakingManager->dequeue($uuid, false);
			$this->playerMatch[$uuid] = $matchId;
			$this->combatTracker->resetMatchStats($uuid);
			$this->combatTracker->clearCombatTag($uuid);
			$session = $this->sessionManager->get($uuid);
			if($session !== null){
				$session->clearActivityBindings();
				$session->setMatchId($matchId);
				$session->setState(SessionState::DUEL);
			}
			unset($this->rematchOffers[$uuid]);
			$this->prepareParticipant($player, $match, $world);
		}

		// Isolate visibility: match participants only see participants in their own match.
		foreach($this->server->getOnlinePlayers() as $online){
			$onlineUuid = strtolower($online->getUniqueId()->toString());
			$inThisMatch = $match->hasParticipant($onlineUuid);
			foreach($allPlayers as $p){
				if($online->getUniqueId()->equals($p->getUniqueId())){
					continue;
				}
				if($inThisMatch){
					$p->showPlayer($online);
					$online->showPlayer($p);
				}elseif($online->getWorld() === $world){
					$p->hidePlayer($online);
					if(!$this->lobbyService->isInStaffMode($onlineUuid)){
						$online->hidePlayer($p);
					}
				}
			}
		}

		$match->transitionTo(MatchState::STARTING);
		return $match;
	}

	private function prepareParticipant(Player $player, DuelMatch $match, \pocketmine\world\World $world) : void{
		$uuid = $player->getUniqueId()->toString();
		$team = $match->getTeam($uuid);
		$spawn = ($team % 2 === 0) ? $match->arena->spawn1 : $match->arena->spawn2;
		if($spawn !== null){
			$player->teleport(new Location($spawn["x"], $spawn["y"], $spawn["z"], $world, $spawn["yaw"], $spawn["pitch"]));
		}
		$teamColor = null;
		if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
			$teamColor = ($team === 0) ? DyeColor::BLUE : DyeColor::RED;
		}
		$this->kitManager->applyToPlayer($player, $match->kit, $teamColor);
		$player->setNoClientPredictions(true);
	}

	public function respawnInBridge(Player $player, DuelMatch $match) : void{
		$world = $this->server->getWorldManager()->getWorldByName($match->arena->worldName);
		if($world === null){
			return;
		}
		$team = $match->getTeam($player->getUniqueId()->toString());
		$spawn = ($team === 0) ? $match->arena->spawn1 : $match->arena->spawn2;
		if($spawn !== null){
			$player->teleport(new Location($spawn["x"], $spawn["y"], $spawn["z"], $world, $spawn["yaw"], $spawn["pitch"]));
		}
		$teamColor = ($team === 0) ? DyeColor::BLUE : DyeColor::RED;
		$this->kitManager->applyToPlayer($player, $match->kit, $teamColor);
		$player->setNoClientPredictions(false);
		$match->respawnPlayer($player->getUniqueId()->toString());
	}

	public function handleBridgeGoal(Player $scorer, DuelMatch $match) : void{
		if($match->getState() !== MatchState::PLAYING || $match->kit->winCondition !== WinCondition::BRIDGE_SCORE){
			return;
		}
		$now = time();
		$scorerUuid = strtolower($scorer->getUniqueId()->toString());
		if(($match->respawnCooldowns[$scorerUuid] ?? 0) > $now){
			return;
		}
		$team = $match->getTeam($scorerUuid);
		if($team !== 0 && $team !== 1){
			return;
		}
		$newScore = $match->addScore($team);
		$match->respawnCooldowns[$scorerUuid] = $now + 2;

		$msg = $this->messages->get("duel.bridge-score", [
			"player" => $scorer->getName(),
			"score_a" => $match->getScore(0),
			"score_b" => $match->getScore(1),
		], true);
		$this->broadcastMatch($match, $msg);
		foreach($this->getOnlineMatchPlayers($match) as $p){
			$this->soundUtil->playScore($p);
		}

		if($newScore >= $match->kit->bridgeScoreLimit){
			$this->endMatchWithWinningTeam($match, $team);
			return;
		}

		// Reset all participants back to team spawns cleanly.
		foreach($this->getOnlineMatchPlayers($match) as $p){
			$this->respawnInBridge($p, $match);
		}
	}

	public function handleBoxingHit(Player $attacker, DuelMatch $match) : void{
		if($match->getState() !== MatchState::PLAYING || $match->kit->winCondition !== WinCondition::BOXING_HITS){
			return;
		}
		$hits = $match->addBoxingHit($attacker->getUniqueId()->toString());
		if($hits >= $match->kit->boxingHits){
			$this->endMatchWithWinningTeam($match, $match->getTeam($attacker->getUniqueId()->toString()));
		}
	}

	public function handleElimination(DuelMatch $match, string $victimUuid) : void{
		if($match->getState() !== MatchState::PLAYING){
			return;
		}
		$key = strtolower($victimUuid);
		if(!$match->hasParticipant($key) || !$match->isAlive($key)){
			return;
		}
		if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
			$player = $this->resolvePlayer($key);
			if($player !== null){
				$this->respawnInBridge($player, $match);
			}
			return;
		}

		$match->eliminate($key);
		$aliveTeams = $match->getAliveTeams();
		if(count($aliveTeams) === 1){
			$this->endMatchWithWinningTeam($match, $aliveTeams[0]);
		}elseif(count($aliveTeams) === 0){
			$this->endMatchAsDraw($match);
		}
	}

	public function handleDisconnect(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		$match = $this->getMatchOf($uuid);
		if($match === null || $match->getState()->isFinished()){
			return;
		}
		$grace = $this->configManager->getInt("duel.reconnect-grace-seconds", 15);
		if($grace <= 0 || $match->getState() === MatchState::STARTING){
			$this->handleElimination($match, $uuid);
			return;
		}
		$match->markDisconnected($uuid, time() + $grace);
		$this->pendingReconnects[$uuid] = $match->id;
		$this->broadcastMatch($match, $this->messages->get("duel.reconnect-waiting", [
			"player" => $player->getName(),
			"seconds" => $grace,
		], true));
	}

	public function tryReconnect(Player $player) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		$matchId = $this->pendingReconnects[$uuid] ?? null;
		if($matchId === null){
			return false;
		}
		unset($this->pendingReconnects[$uuid]);
		$match = $this->matches[$matchId] ?? null;
		if($match === null || $match->getState()->isFinished() || !$match->isDisconnected($uuid)){
			return false;
		}
		$match->markReconnected($uuid);
		$this->playerMatch[$uuid] = $match->id;
		$session = $this->sessionManager->get($uuid);
		if($session !== null){
			$session->clearActivityBindings();
			$session->setMatchId($match->id);
			$session->setState(SessionState::DUEL);
		}
		$world = $this->server->getWorldManager()->getWorldByName($match->arena->worldName);
		if($world !== null){
			$this->prepareParticipant($player, $match, $world);
			if($match->getState() === MatchState::PLAYING){
				$player->setNoClientPredictions(false);
			}
		}
		$this->broadcastMatch($match, $this->messages->get("duel.reconnected", ["player" => $player->getName()], true));
		return true;
	}

	public function endMatchWithWinningTeam(DuelMatch $match, int $winningTeam) : void{
		if($match->resultFinalized || $match->getState()->isFinished()){
			return;
		}
		$match->winningTeam = $winningTeam;
		$match->isDraw = false;
		$winMembers = $match->getTeamMembers($winningTeam);
		$match->winnerUuid = $winMembers[0] ?? null;
		$this->finalizeMatch($match);
	}

	public function endMatchAsDraw(DuelMatch $match) : void{
		if($match->resultFinalized || $match->getState()->isFinished()){
			return;
		}
		$match->winningTeam = null;
		$match->winnerUuid = null;
		$match->isDraw = true;
		$this->finalizeMatch($match);
	}

	private function finalizeMatch(DuelMatch $match) : void{
		$match->resultFinalized = true;
		$match->transitionTo(MatchState::ENDING);

		$duration = $match->getElapsedSeconds();
		$startingElo = $this->rankingManager->getStartingElo();
		$maxHistory = $this->configManager->getInt("duel.max-match-history", 25);
		$now = time();

		// Clear any pending reconnect entries for this match.
		foreach(array_keys($match->getDisconnectedDeadlines()) as $discUuid){
			unset($this->pendingReconnects[$discUuid]);
		}

		// Record ELO strictly once for ranked 1v1 duels.
		if($match->ranked && !$match->isDraw && $match->isOneVsOne() && $match->winnerUuid !== null){
			$loserUuid = $match->getOpponentUuid($match->winnerUuid);
			if($loserUuid !== null){
				$winnerData = $this->dataRepository->getLoaded($match->winnerUuid) ?? $this->dataRepository->loadOfflineByUuid($match->winnerUuid);
				$loserData = $this->dataRepository->getLoaded($loserUuid) ?? $this->dataRepository->loadOfflineByUuid($loserUuid);
				if($winnerData !== null && $loserData !== null){
					$eloResult = $this->rankingManager->applyRankedResult(
						$match->id,
						$winnerData,
						$loserData,
						$match->kit->id,
						$this->kitManager->getAllIds()
					);
					if($eloResult !== null){
						$match->eloSummary[$match->winnerUuid] = [
							"old" => $eloResult["winner_elo"] - $eloResult["winner_delta"],
							"new" => $eloResult["winner_elo"],
							"delta" => $eloResult["winner_delta"],
							"division" => $eloResult["winner_division"]->name,
						];
						$match->eloSummary[$loserUuid] = [
							"old" => $eloResult["loser_elo"] - $eloResult["loser_delta"],
							"new" => $eloResult["loser_elo"],
							"delta" => $eloResult["loser_delta"],
							"division" => $eloResult["loser_division"]->name,
						];
					}
					if($this->dataRepository->getLoaded($match->winnerUuid) === null){
						$this->dataRepository->save($winnerData, true);
					}
					if($this->dataRepository->getLoaded($loserUuid) === null){
						$this->dataRepository->save($loserData, true);
					}
				}
			}
		}

		// Record stats & match history for every participant.
		foreach($match->getParticipants() as $uuid => $name){
			$data = $this->dataRepository->getLoaded($uuid) ?? $this->dataRepository->loadOfflineByUuid($uuid);
			if($data === null){
				continue;
			}
			$result = $match->isDraw ? "draw" : ($match->getTeam($uuid) === $match->winningTeam ? "win" : "loss");
			$data->recordDuelResult($match->kit->id, $match->ranked, $result, $startingElo);
			$eloDelta = $match->eloSummary[$uuid]["delta"] ?? 0;
			$data->addMatchHistory(new MatchHistoryEntry(
				matchId: $match->id,
				opponentName: $match->getOpponentName($uuid),
				kitId: $match->kit->id,
				ranked: $match->ranked,
				result: $result,
				eloDelta: $eloDelta,
				durationSeconds: $duration,
				hits: $this->combatTracker->getHits($uuid),
				accuracy: $this->combatTracker->getAccuracy($uuid),
				bestCombo: $this->combatTracker->getBestCombo($uuid),
				timestamp: $now,
			), $maxHistory);
			if($this->dataRepository->getLoaded($uuid) === null){
				$this->dataRepository->save($data, true);
			}
		}

		// Invalidate leaderboard cache after match results change.
		$this->leaderboardService->invalidate();

		// Offer rematch for 1v1 duels.
		if($match->isOneVsOne()){
			$uuids = $match->getParticipantUuids();
			if(count($uuids) === 2){
				$offer = new RematchOffer(
					playerAUuid: $uuids[0],
					playerAName: $match->getParticipantName($uuids[0]),
					playerBUuid: $uuids[1],
					playerBName: $match->getParticipantName($uuids[1]),
					kitId: $match->kit->id,
					ranked: $match->ranked,
					expiresAt: $now + $this->configManager->getInt("duel.rematch-expire-seconds", 30),
				);
				$this->rematchOffers[$uuids[0]] = $offer;
				$this->rematchOffers[$uuids[1]] = $offer;
			}
		}

		// Send monochrome summary to participants and spectators.
		$this->sendMatchSummary($match, $duration);
	}

	private function sendMatchSummary(DuelMatch $match, int $duration) : void{
		$recipients = $this->getOnlineMatchPlayers($match);
		foreach($match->getSpectators() as $specUuid){
			$spec = $this->resolvePlayer($specUuid);
			if($spec !== null){
				$recipients[] = $spec;
			}
		}

		$winnerName = $match->winnerUuid !== null ? $match->getParticipantName($match->winnerUuid) : "None";
		$loserName = ($match->winnerUuid !== null && $match->isOneVsOne()) ? $match->getOpponentName($match->winnerUuid) : "Opponents";

		foreach($recipients as $player){
			$uuid = strtolower($player->getUniqueId()->toString());
			$data = $this->dataRepository->getLoaded($uuid);
			if($data !== null && !$data->getSettings()->isMatchNotificationsEnabled()){
				continue;
			}
			$player->sendMessage($this->messages->get("duel.ended-header"));
			$player->sendMessage($this->messages->get("duel.ended-title"));
			if($match->isDraw){
				$player->sendMessage($this->messages->get("duel.ended-draw"));
			}else{
				$player->sendMessage($this->messages->get("duel.ended-winner", ["winner" => $winnerName]));
				$player->sendMessage($this->messages->get("duel.ended-loser", ["loser" => $loserName]));
			}
			$player->sendMessage($this->messages->get("duel.ended-duration", ["duration" => TimeFormatter::formatClock($duration)]));
			if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
				$player->sendMessage($this->messages->get("duel.ended-score", [
					"score_a" => $match->getScore(0),
					"score_b" => $match->getScore(1),
				]));
			}
			if($match->hasParticipant($uuid)){
				$player->sendMessage($this->messages->get("duel.ended-stats", [
					"hits" => $match->kit->winCondition === WinCondition::BOXING_HITS ? $match->getBoxingHits($uuid) : $this->combatTracker->getHits($uuid),
					"accuracy" => number_format($this->combatTracker->getAccuracy($uuid), 1),
					"combo" => $this->combatTracker->getBestCombo($uuid),
				]));
				if(isset($match->eloSummary[$uuid])){
					$elo = $match->eloSummary[$uuid];
					$deltaStr = $elo["delta"] >= 0 ? "+" . $elo["delta"] : (string) $elo["delta"];
					$player->sendMessage($this->messages->get("duel.ended-elo", [
						"new_elo" => $elo["new"],
						"delta" => $deltaStr,
						"division" => $elo["division"],
					]));
				}
				if($match->isDraw){
					$this->soundUtil->playClick($player);
				}elseif($match->getTeam($uuid) === $match->winningTeam){
					$this->soundUtil->playSuccess($player);
				}
			}
			$player->sendMessage($this->messages->get("duel.ended-footer"));
		}
	}

	public function tick() : void{
		$now = time();
		$this->pruneExpiredOffers($now);

		foreach(array_values($this->matches) as $match){
			switch($match->getState()){
				case MatchState::STARTING:
					$this->tickStarting($match);
					break;
				case MatchState::PLAYING:
					$this->tickPlaying($match, $now);
					break;
				case MatchState::ENDING:
					$match->endingRemaining--;
					if($match->endingRemaining <= 0){
						$this->beginCleanup($match);
					}
					break;
				case MatchState::CLEANUP:
					$this->tickCleanup($match);
					break;
				default:
					break;
			}
		}
	}

	private function tickStarting(DuelMatch $match) : void{
		if($match->countdownRemaining <= 0){
			$match->transitionTo(MatchState::PLAYING);
			$startMsg = $this->messages->get("duel.started", ["kit" => $match->kit->displayName], true);
			foreach($this->getOnlineMatchPlayers($match) as $p){
				$p->setNoClientPredictions(false);
				$p->sendMessage($startMsg);
				$p->sendTitle("§l§fFIGHT!", "§7" . $match->kit->displayName, 2, 18, 5);
				$this->soundUtil->playCountdown($p, true);
			}
			return;
		}
		$sec = $match->countdownRemaining;
		if($sec !== $match->lastCountdownSent){
			$match->lastCountdownSent = $sec;
			$msg = $this->messages->get("duel.countdown", ["seconds" => $sec], true);
			foreach($this->getOnlineMatchPlayers($match) as $p){
				$p->sendMessage($msg);
				$p->sendTitle("§l§f" . $sec, "§7" . $match->kit->displayName, 0, 15, 5);
				$this->soundUtil->playCountdown($p, false);
			}
		}
		$match->countdownRemaining--;
	}

	private function tickPlaying(DuelMatch $match, int $now) : void{
		// Check reconnection grace deadlines.
		foreach($match->getDisconnectedDeadlines() as $discUuid => $deadline){
			if($now >= $deadline){
				$match->markReconnected($discUuid);
				unset($this->pendingReconnects[$discUuid]);
				$this->broadcastMatch($match, $this->messages->get("duel.forfeit-disconnect", [
					"player" => $match->getParticipantName($discUuid),
				], true));
				$this->handleElimination($match, $discUuid);
				if($match->getState()->isFinished()){
					return;
				}
			}
		}

		// Timeout detection (draw or highest score in Bridge / highest hits in Boxing).
		if($match->getRemainingSeconds($now) <= 0){
			if($match->kit->winCondition === WinCondition::BRIDGE_SCORE){
				$s0 = $match->getScore(0);
				$s1 = $match->getScore(1);
				if($s0 > $s1){
					$this->endMatchWithWinningTeam($match, 0);
				}elseif($s1 > $s0){
					$this->endMatchWithWinningTeam($match, 1);
				}else{
					$this->endMatchAsDraw($match);
				}
			}elseif($match->kit->winCondition === WinCondition::BOXING_HITS && $match->isOneVsOne()){
				$uuids = $match->getParticipantUuids();
				$h0 = $match->getBoxingHits($uuids[0]);
				$h1 = $match->getBoxingHits($uuids[1]);
				if($h0 > $h1){
					$this->endMatchWithWinningTeam($match, $match->getTeam($uuids[0]));
				}elseif($h1 > $h0){
					$this->endMatchWithWinningTeam($match, $match->getTeam($uuids[1]));
				}else{
					$this->endMatchAsDraw($match);
				}
			}else{
				$this->endMatchAsDraw($match);
			}
		}
	}

	private function beginCleanup(DuelMatch $match) : void{
		$match->transitionTo(MatchState::CLEANUP);

		// Stop all spectators cleanly before teleporting fighters.
		foreach($match->getSpectators() as $specUuid){
			$spec = $this->resolvePlayer($specUuid);
			if($spec !== null){
				$this->spectatorService->stopSpectating($spec, $this, true);
			}
			$match->removeSpectator($specUuid);
		}

		// Return fighters to lobby and trigger optional auto-requeue for 1v1 duels.
		$autoRequeueCandidates = [];
		foreach($match->getParticipantUuids() as $uuid){
			unset($this->playerMatch[$uuid], $this->pendingReconnects[$uuid]);
			$this->combatTracker->resetMatchStats($uuid);
			$player = $this->resolvePlayer($uuid);
			if($player !== null && $player->isOnline()){
				$this->lobbyService->sendToLobby($player, true);
				if($match->isOneVsOne() && !$match->isPrivate){
					$data = $this->dataRepository->getLoaded($uuid);
					if($data !== null && $data->getSettings()->isAutoRequeueEnabled()){
						$autoRequeueCandidates[] = $player;
					}
				}
			}
		}

		// Clean dropped items and projectiles strictly within arena bounds/world.
		$this->cleanupArenaEntities($match->arena);

		// Prepare tracked block restoration.
		$match->blockTracker->prepareRestore();

		// Auto-requeue eligible players cleanly now that they are in LOBBY state.
		foreach($autoRequeueCandidates as $player){
			$uuid = strtolower($player->getUniqueId()->toString());
			$data = $this->dataRepository->getLoaded($uuid);
			$elo = $data !== null ? $data->getKitStats($match->kit->id, $this->rankingManager->getStartingElo())->elo : $this->rankingManager->getStartingElo();
			if($this->matchmakingManager->enqueue($uuid, $player->getName(), $match->kit->id, $match->ranked, $elo)){
				$this->messages->send($player, "queue.auto-requeue", ["kit" => $match->kit->displayName]);
			}
		}
	}

	private function tickCleanup(DuelMatch $match) : void{
		$world = $this->server->getWorldManager()->getWorldByName($match->arena->worldName);
		if($world !== null && $match->blockTracker->hasPendingRestore()){
			$limit = $this->configManager->getInt("duel.block-restore-per-tick", 250);
			$match->blockTracker->restoreBatch($world, $limit);
		}
		if($match->blockTracker->hasPendingRestore()){
			return;
		}
		$match->cleanupRemaining--;
		if($match->cleanupRemaining <= 0){
			$this->closeMatch($match);
		}
	}

	private function closeMatch(DuelMatch $match) : void{
		$match->transitionTo(MatchState::CLOSED);
		$match->blockTracker->clear();
		$this->arenaManager->release($match->arena->id, $match->id);
		unset($this->matches[$match->id]);
	}

	private function cleanupArenaEntities(Arena $arena) : void{
		$world = $this->server->getWorldManager()->getWorldByName($arena->worldName);
		if($world === null){
			return;
		}
		foreach($world->getEntities() as $entity){
			if(!($entity instanceof ItemEntity) && !($entity instanceof Projectile)){
				continue;
			}
			$pos = $entity->getPosition();
			if($arena->bounds !== null){
				if($arena->isInsideBounds($pos->x, $pos->y, $pos->z, 12.0)){
					$entity->flagForDespawn();
				}
			}elseif(!$arena->allowConcurrentMatches && $arena->spawn1 !== null){
				$dx = $pos->x - $arena->spawn1["x"];
				$dz = $pos->z - $arena->spawn1["z"];
				if(($dx * $dx + $dz * $dz) <= 10000.0){
					$entity->flagForDespawn();
				}
			}
		}
	}

	public function shutdownAll() : void{
		foreach(array_values($this->matches) as $match){
			$world = $this->server->getWorldManager()->getWorldByName($match->arena->worldName);
			if($world !== null){
				$match->blockTracker->restoreAllImmediately($world);
				$this->cleanupArenaEntities($match->arena);
			}
			foreach($match->getSpectators() as $specUuid){
				$spec = $this->resolvePlayer($specUuid);
				if($spec !== null && $spec->isOnline()){
					$this->lobbyService->sendToLobby($spec, false);
				}
			}
			foreach($match->getParticipantUuids() as $uuid){
				$p = $this->resolvePlayer($uuid);
				if($p !== null && $p->isOnline()){
					$this->lobbyService->sendToLobby($p, true);
				}
			}
			$this->arenaManager->release($match->arena->id, $match->id);
		}
		$this->matches = [];
		$this->playerMatch = [];
		$this->pendingReconnects = [];
		$this->requests = [];
		$this->rematchOffers = [];
	}

	// ---- Direct Duel Requests & Rematches ----

	public function sendDuelRequest(Player $sender, Player $target, Kit $kit, bool $ranked = false) : bool{
		$senderUuid = strtolower($sender->getUniqueId()->toString());
		$targetUuid = strtolower($target->getUniqueId()->toString());
		if($senderUuid === $targetUuid){
			$this->messages->send($sender, "duel.self-duel");
			return false;
		}
		$senderSession = $this->sessionManager->get($senderUuid);
		$targetSession = $this->sessionManager->get($targetUuid);
		if($senderSession === null || !$senderSession->isInLobby()){
			$this->messages->send($sender, "general.invalid-state", ["state" => $senderSession?->getState()->getDisplayName() ?? "Unknown"]);
			return false;
		}
		if($targetSession === null || !$targetSession->isInLobby()){
			$this->messages->send($sender, "duel.target-busy", ["player" => $target->getName()]);
			return false;
		}
		$targetData = $this->dataRepository->getLoaded($targetUuid);
		if($targetData !== null){
			if(!$targetData->getSettings()->isDuelRequestsEnabled()){
				$this->messages->send($sender, "duel.requests-disabled", ["player" => $target->getName()]);
				return false;
			}
			if($targetData->isBlocked($senderUuid) || $targetData->isBlocked($sender->getName())){
				$this->messages->send($sender, "general.blocked-player", ["player" => $target->getName()]);
				return false;
			}
		}

		$ttl = $this->configManager->getInt("duel.request-expire-seconds", 45);
		$key = $targetUuid . ":" . $senderUuid;
		$this->requests[$key] = new DuelRequest(
			senderUuid: $senderUuid,
			senderName: $sender->getName(),
			targetUuid: $targetUuid,
			targetName: $target->getName(),
			kitId: $kit->id,
			ranked: $ranked,
			expiresAt: time() + $ttl,
		);
		$this->messages->send($sender, "duel.request-sent", ["target" => $target->getName(), "kit" => $kit->displayName]);
		$this->messages->send($target, "duel.request-received", ["sender" => $sender->getName(), "kit" => $kit->displayName]);
		$this->soundUtil->playClick($target);
		return true;
	}

	/**
	 * @return list<DuelRequest>
	 */
	public function getIncomingRequests(string $targetUuid) : array{
		$keyPrefix = strtolower($targetUuid) . ":";
		$now = time();
		$result = [];
		foreach($this->requests as $key => $req){
			if(str_starts_with($key, $keyPrefix) && !$req->isExpired($now)){
				$result[] = $req;
			}
		}
		return $result;
	}

	public function acceptRequest(Player $target, ?string $senderName = null) : bool{
		$targetUuid = strtolower($target->getUniqueId()->toString());
		$incoming = $this->getIncomingRequests($targetUuid);
		if(empty($incoming)){
			$this->messages->send($target, "duel.no-requests");
			return false;
		}
		$selected = null;
		if($senderName === null || $senderName === ""){
			$selected = $incoming[0];
		}else{
			foreach($incoming as $req){
				if(strtolower($req->senderName) === strtolower($senderName)){
					$selected = $req;
					break;
				}
			}
		}
		if($selected === null){
			$this->messages->send($target, "duel.no-request", ["player" => $senderName ?? ""]);
			return false;
		}
		unset($this->requests[$targetUuid . ":" . $selected->senderUuid]);

		$sender = $this->resolvePlayer($selected->senderUuid);
		if($sender === null || !$sender->isOnline()){
			$this->messages->send($target, "general.player-not-found", ["player" => $selected->senderName]);
			return false;
		}
		$senderSession = $this->sessionManager->get($selected->senderUuid);
		$targetSession = $this->sessionManager->get($targetUuid);
		if($senderSession === null || !$senderSession->isInLobby() || $targetSession === null || !$targetSession->isInLobby()){
			$this->messages->send($target, "duel.target-busy", ["player" => $sender->getName()]);
			return false;
		}
		$kit = $this->kitManager->get($selected->kitId);
		if($kit === null){
			$this->messages->send($target, "general.unknown-kit", ["kit" => $selected->kitId]);
			return false;
		}
		$match = $this->createMatch($kit, [$sender], [$target], $selected->ranked, true, false);
		if($match === null){
			$this->messages->send($target, "queue.no-arena", ["kit" => $kit->displayName]);
			$this->messages->send($sender, "queue.no-arena", ["kit" => $kit->displayName]);
			return false;
		}
		return true;
	}

	public function denyRequest(Player $target, ?string $senderName = null) : bool{
		$targetUuid = strtolower($target->getUniqueId()->toString());
		$incoming = $this->getIncomingRequests($targetUuid);
		if(empty($incoming)){
			$this->messages->send($target, "duel.no-requests");
			return false;
		}
		$selected = null;
		if($senderName === null || $senderName === ""){
			$selected = $incoming[0];
		}else{
			foreach($incoming as $req){
				if(strtolower($req->senderName) === strtolower($senderName)){
					$selected = $req;
					break;
				}
			}
		}
		if($selected === null){
			$this->messages->send($target, "duel.no-request", ["player" => $senderName ?? ""]);
			return false;
		}
		unset($this->requests[$targetUuid . ":" . $selected->senderUuid]);
		$this->messages->send($target, "duel.request-denied-target", ["player" => $selected->senderName]);
		$sender = $this->resolvePlayer($selected->senderUuid);
		if($sender !== null && $sender->isOnline()){
			$this->messages->send($sender, "duel.request-denied-sender", ["player" => $target->getName()]);
		}
		return true;
	}

	public function requestRematch(Player $player) : bool{
		$uuid = strtolower($player->getUniqueId()->toString());
		$offer = $this->rematchOffers[$uuid] ?? null;
		if($offer === null || $offer->isExpired(time())){
			unset($this->rematchOffers[$uuid]);
			$this->messages->send($player, "duel.rematch-unavailable");
			return false;
		}
		$oppUuid = $offer->getOpponentUuid($uuid);
		if($oppUuid === null){
			$this->messages->send($player, "duel.rematch-unavailable");
			return false;
		}
		$opponent = $this->resolvePlayer($oppUuid);
		if($opponent === null || !$opponent->isOnline()){
			$this->messages->send($player, "duel.rematch-unavailable");
			return false;
		}
		$oppData = $this->dataRepository->getLoaded($oppUuid);
		if($oppData !== null && !$oppData->getSettings()->isRematchRequestsEnabled()){
			$this->messages->send($player, "duel.rematch-disabled", ["player" => $opponent->getName()]);
			return false;
		}
		$kit = $this->kitManager->get($offer->kitId);
		if($kit === null){
			$this->messages->send($player, "duel.rematch-unavailable");
			return false;
		}
		unset($this->rematchOffers[$uuid]);
		$ok = $this->sendDuelRequest($player, $opponent, $kit, false);
		if($ok){
			$this->soundUtil->playClick($opponent);
		}
		return $ok;
	}

	private function pruneExpiredOffers(int $now) : void{
		foreach($this->requests as $key => $req){
			if($req->isExpired($now)){
				unset($this->requests[$key]);
			}
		}
		foreach($this->rematchOffers as $uuid => $offer){
			if($offer->isExpired($now)){
				unset($this->rematchOffers[$uuid]);
			}
		}
	}

	public function broadcastMatch(DuelMatch $match, string $message) : void{
		foreach($this->getOnlineMatchPlayers($match) as $p){
			$p->sendMessage($message);
		}
		foreach($match->getSpectators() as $specUuid){
			$this->resolvePlayer($specUuid)?->sendMessage($message);
		}
	}

	/**
	 * @return list<Player>
	 */
	public function getOnlineMatchPlayers(DuelMatch $match) : array{
		$players = [];
		foreach($match->getParticipantUuids() as $uuid){
			$p = $this->resolvePlayer($uuid);
			if($p !== null && $p->isOnline()){
				$players[] = $p;
			}
		}
		return $players;
	}

	private function resolvePlayer(string $uuid) : ?Player{
		try{
			return $this->server->getPlayerByUUID(Uuid::fromString($uuid));
		}catch(\InvalidArgumentException){
			return null;
		}
	}
}
