<?php
declare(strict_types=1);

namespace HeliumPlus\form;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\ArenaResetStrategy;
use HeliumPlus\arena\ArenaType;
use HeliumPlus\combat\KnockbackProfile;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerData;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\KitManager;
use HeliumPlus\kit\WinCondition;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\party\PartyManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\player\PlayerSettings;
use HeliumPlus\ranking\LeaderboardService;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\ranking\SeasonManager;
use HeliumPlus\scoreboard\ScoreboardService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorService;
use HeliumPlus\staff\StaffService;
use HeliumPlus\util\PositionSerializer;
use HeliumPlus\util\SoundUtil;
use HeliumPlus\util\TimeFormatter;
use pocketmine\entity\Location;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function array_slice;
use function array_values;
use function count;
use function date;
use function implode;
use function in_array;
use function is_float;
use function is_string;
use function number_format;
use function str_replace;
use function strtolower;
use function strtoupper;
use function ucfirst;
use function ucwords;

/**
 * Complete internal Bedrock UI Form factory (zero external library dependency).
 * Integrates seamlessly with the HeliumPlusUI monochrome JSON UI resource pack via
 * zero-width monochrome title markers while preserving standard Minecraft forms
 * for any unrelated plugin or server form.
 */
final class FormFactory{
	/** Routes server_form.long_form to helium_navigation.helium_nav_root (3-column card grid). */
	public const MARKER_NAV = "§8§0§1§r";
	/** Routes server_form.long_form to helium_statistics.helium_stats_root (stat dashboard/list). */
	public const MARKER_STATS = "§8§0§2§r";
	/** Routes server_form.long_form to helium_navigation.helium_list_root (compact action list). */
	public const MARKER_LIST = "§8§0§3§r";
	/** Routes server_form.custom_form to helium_settings.helium_settings_root (monochrome toggles). */
	public const MARKER_SETTINGS = "§8§0§4§r";

	private const ICON_BASE = "textures/ui/helium/icons/";
	/** @var list<string> */
	private const BUILTIN_KIT_ICONS = [
		"nodebuff", "debuff", "builduhc", "boxing", "sumo", "gapple",
		"combo", "classic", "archer", "soup", "axe", "bridge",
	];

	/** @var array<string, array{x: float, y: float, z: float}> temp pos1 corner for GUI arena editor */
	private array $guiTempPos1 = [];
	/** @var array<string, array{x: float, y: float, z: float}> temp goal1 corner for GUI arena editor */
	private array $guiTempGoal1 = [];
	/** @var array<string, array{x: float, y: float, z: float}> temp goal2 corner for GUI arena editor */
	private array $guiTempGoal2 = [];

	public function __construct(
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly MessageService $messages,
		private readonly SessionManager $sessionManager,
		private readonly KitManager $kitManager,
		private readonly ArenaManager $arenaManager,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly PartyManager $partyManager,
		private readonly PlayerDataRepository $dataRepository,
		private readonly RankingManager $rankingManager,
		private readonly SeasonManager $seasonManager,
		private readonly LeaderboardService $leaderboardService,
		private readonly LobbyService $lobbyService,
		private readonly SpectatorService $spectatorService,
		private readonly ScoreboardService $scoreboardService,
		private readonly SoundUtil $soundUtil,
		private readonly StaffService $staffService,
	){
	}

	private static function iconPath(string $name) : string{
		return self::ICON_BASE . $name;
	}

	private static function resolveKitIcon(string $kitId) : string{
		$key = strtolower($kitId);
		return self::iconPath(in_array($key, self::BUILTIN_KIT_ICONS, true) ? $key : "classic");
	}

	public function openQueueMenu(Player $player, bool $ranked) : void{
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		if($session === null){
			return;
		}
		if($ranked && $this->configManager->getBool("maintenance.enabled", false) && !$player->hasPermission("heliumplus.maintenance.bypass") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.maintenance-active");
			return;
		}

		$data = $this->dataRepository->getLoaded($player->getUniqueId()->toString());
		$title = self::MARKER_NAV . ($ranked ? "§fRANKED DUELS" : "§fUNRANKED DUELS");
		$online = count($this->server->getOnlinePlayers());
		$totalQueued = $this->matchmakingManager->getTotalQueued();
		$totalFighting = $this->duelManager->getTotalPlayersInMatches();
		if($ranked && $data !== null){
			$globalElo = $data->globalElo;
			$content = "§fSelect a ranked mode. §7ELO: §f{$globalElo} §7· Queue: §f{$totalQueued} §7· Fighting: §f{$totalFighting}";
		}else{
			$content = "§fSelect a mode. §7Online: §f{$online} §7· Queue: §f{$totalQueued} §7· Fighting: §f{$totalFighting}";
		}

		$form = new SimpleForm($title, $content, function(Player $submitter, int $idx, ?string $key) use ($ranked) : void{
			if($key === null){
				return;
			}
			if($key === "__leave_queue__"){
				$entry = $this->matchmakingManager->dequeue($submitter->getUniqueId()->toString(), true);
				if($entry !== null){
					$this->messages->send($submitter, "queue.left", ["kit" => $entry->kitId]);
				}
				return;
			}
			$kit = $this->kitManager->get($key);
			if($kit === null){
				return;
			}
			$this->tryJoinQueue($submitter, $kit->id, $ranked);
		});

		if($session->isQueued()){
			$entry = $this->matchmakingManager->getEntry($player->getUniqueId()->toString());
			$curr = $entry !== null ? ($this->kitManager->get($entry->kitId)?->displayName ?? ucfirst($entry->kitId)) : "Queue";
			$form->addButton("§fLEAVE QUEUE\n§r§7{$curr}", "__leave_queue__", 0, self::iconPath("back"));
		}

		$kits = $ranked ? $this->kitManager->getRankedKits() : array_values($this->kitManager->getAll());
		foreach($kits as $kit){
			$queued = $this->matchmakingManager->getQueueSize($kit->id, $ranked);
			$fighting = $this->duelManager->getFightingCountForKit($kit->id);
			if($ranked && $data !== null){
				$elo = $data->getKitStats($kit->id, $this->rankingManager->getStartingElo())->elo;
				$sub = "§r§7{$fighting}p · {$queued}q · {$elo} ELO";
			}else{
				$sub = "§r§7{$fighting} playing · {$queued} queued";
			}
			$form->addButton("§f" . strtoupper($kit->displayName) . "\n{$sub}", $kit->id, 0, self::resolveKitIcon($kit->id));
		}

		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function tryJoinQueue(Player $player, string $kitId, bool $ranked) : void{
		if($this->configManager->getBool("maintenance.enabled", false) && !$player->hasPermission("heliumplus.maintenance.bypass") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.maintenance-active");
			return;
		}
		$kit = $this->kitManager->get($kitId);
		if($kit === null){
			$this->messages->send($player, "general.unknown-kit", ["kit" => $kitId]);
			return;
		}
		if($ranked && !$kit->rankedEnabled){
			$this->messages->sendRaw($player, "Ranked queue is disabled for §f{$kit->displayName}§7.");
			return;
		}
		$uuid = strtolower($player->getUniqueId()->toString());
		$session = $this->sessionManager->get($uuid);
		if($session === null || !$session->isInLobby()){
			$this->messages->send($player, "general.invalid-state", ["state" => $session?->getState()->getDisplayName() ?? "Unknown"]);
			return;
		}
		if($this->arenaManager->countAvailableForKit($kit) <= 0){
			$this->messages->send($player, "queue.no-arena", ["kit" => $kit->displayName]);
			return;
		}
		$data = $this->dataRepository->getLoaded($uuid);
		$elo = $data !== null ? $data->getKitStats($kit->id, $this->rankingManager->getStartingElo())->elo : $this->rankingManager->getStartingElo();
		if($this->matchmakingManager->enqueue($uuid, $player->getName(), $kit->id, $ranked, $elo)){
			$this->messages->send($player, "queue.joined", [
				"queue" => $ranked ? "Ranked" : "Unranked",
				"kit" => $kit->displayName,
			]);
			$this->soundUtil->playClick($player);
		}else{
			$this->messages->send($player, "queue.already-queued", ["kit" => $kit->displayName]);
		}
	}

	public function openFfaMenu(Player $player) : void{
		$arenas = $this->ffaManager->getAvailableArenas();
		$session = $this->sessionManager->get($player->getUniqueId()->toString());
		$content = "§fSelect an arena. §7Players in FFA: §f" . $this->ffaManager->getTotalPlayersInFfa();

		$form = new SimpleForm(self::MARKER_NAV . "§fFREE FOR ALL", $content, function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__leave_ffa__"){
				$this->ffaManager->leave($submitter);
				return;
			}
			$arena = $this->arenaManager->get($key);
			if($arena !== null){
				$this->ffaManager->join($submitter, $arena);
			}
		});

		if($session !== null && $session->isInFfa()){
			$form->addButton("§fLEAVE FFA\n§r§7Return to lobby", "__leave_ffa__", 0, self::iconPath("back"));
		}

		if(empty($arenas)){
			$form->addButton("§fNO ARENAS\n§r§7None configured", null, 0, self::iconPath("ffa"));
		}else{
			foreach($arenas as $arena){
				$kitId = $arena->ffaKitId ?? "ffa";
				$kitName = $arena->ffaKitId !== null ? ($this->kitManager->get($arena->ffaKitId)?->displayName ?? $arena->ffaKitId) : "None";
				$count = $this->ffaManager->getPlayerCount($arena->id);
				$icon = in_array(strtolower($kitId), self::BUILTIN_KIT_ICONS, true) ? self::iconPath(strtolower($kitId)) : self::iconPath("ffa");
				$form->addButton("§f" . strtoupper($arena->displayName) . "\n§r§7{$count} playing · {$kitName}", $arena->id, 0, $icon);
			}
		}

		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openStatsMenu(Player $viewer, PlayerData $targetData) : void{
		$division = $this->rankingManager->getDivisionForElo($targetData->globalElo);
		$lines = [
			"§f{$targetData->name}",
			"§7Division: §f{$division->name} §7({$targetData->globalElo} ELO)",
			"§7Season: §f{$targetData->seasonNumber} §7({$targetData->seasonalWins}W / {$targetData->seasonalLosses}L)",
			"",
			"§7Matches: §f{$targetData->getTotalMatchesPlayed()} §7| Win Rate: §f{$targetData->getWinPercentage()}%",
			"§7Ranked: §f{$targetData->rankedWins}W / {$targetData->rankedLosses}L",
			"§7Unranked: §f{$targetData->unrankedWins}W / {$targetData->unrankedLosses}L",
			"§7Kills: §f{$targetData->kills} §7| Deaths: §f{$targetData->deaths} §7| KDR: §f" . number_format($targetData->getKdr(), 2),
			"§7Streak: §f{$targetData->currentWinStreak} §7| Best Streak: §f{$targetData->highestWinStreak}",
			"§7FFA: §f{$targetData->ffaKills}K / {$targetData->ffaDeaths}D §7| Best KS: §f{$targetData->ffaHighestKillstreak}",
			"§7Playtime: §f" . TimeFormatter::formatPlaytime($targetData->getEffectivePlaytime()),
		];

		$form = new SimpleForm(self::MARKER_STATS . "§fSTATISTICS", implode("\n", $lines), function(Player $submitter, int $idx, ?string $key) use ($targetData) : void{
			if($key === "kits"){
				$this->openKitStatsMenu($submitter, $targetData);
			}elseif($key === "history"){
				$this->openMatchHistoryMenu($submitter, $targetData);
			}elseif($key === "leaderboards"){
				$this->openLeaderboardsMenu($submitter);
			}
		});
		$form->addButton("§fPer-Kit Statistics §7- ELO & records by kit", "kits", 0, self::iconPath("stats"));
		$form->addButton("§fMatch History §7- Recent duel outcomes", "history", 0, self::iconPath("history"));
		$form->addButton("§fLeaderboards §7- Server competitive rankings", "leaderboards", 0, self::iconPath("leaderboard"));

		$this->soundUtil->playClick($viewer);
		$viewer->sendForm($form);
	}

	public function openKitStatsMenu(Player $viewer, PlayerData $targetData) : void{
		$lines = ["§7Per-kit breakdown for §f{$targetData->name}§7:", ""];
		$starting = $this->rankingManager->getStartingElo();
		foreach($this->kitManager->getAll() as $kit){
			$ks = $targetData->getKitStats($kit->id, $starting);
			$div = $this->rankingManager->getDivisionForElo($ks->elo)->name;
			$lines[] = "§f{$kit->displayName} §7| ELO: §f{$ks->elo} §7({$div}) | R: §f{$ks->rankedWins}W/{$ks->rankedLosses}L §7| U: §f{$ks->unrankedWins}W/{$ks->unrankedLosses}L";
		}
		$form = new SimpleForm(self::MARKER_STATS . "§fKIT STATISTICS", implode("\n", $lines), function(Player $submitter, int $idx, ?string $key) use ($targetData) : void{
			if($key === "back"){
				$this->openStatsMenu($submitter, $targetData);
			}
		});
		$form->addButton("§fBack to Statistics", "back", 0, self::iconPath("back"));
		$viewer->sendForm($form);
	}

	public function openMatchHistoryMenu(Player $viewer, PlayerData $targetData) : void{
		$history = $targetData->getMatchHistory();
		$lines = ["§7Recent matches for §f{$targetData->name}§7:", ""];
		if(empty($history)){
			$lines[] = "§7No matches recorded yet.";
		}else{
			foreach(array_slice($history, 0, 15) as $entry){
				$delta = $entry->ranked ? " (" . ($entry->eloDelta >= 0 ? "+" : "") . $entry->eloDelta . ")" : "";
				$date = $entry->timestamp > 0 ? date("M d H:i", $entry->timestamp) : "";
				$lines[] = "§f" . strtoupper($entry->result) . " §7vs §f{$entry->opponentName} §7| {$entry->kitId}{$delta} | " . TimeFormatter::formatClock($entry->durationSeconds) . " {$date}";
			}
		}
		$form = new SimpleForm(self::MARKER_STATS . "§fMATCH HISTORY", implode("\n", $lines), function(Player $submitter, int $idx, ?string $key) use ($targetData) : void{
			if($key === "back"){
				$this->openStatsMenu($submitter, $targetData);
			}
		});
		$form->addButton("§fBack to Statistics", "back", 0, self::iconPath("back"));
		$viewer->sendForm($form);
	}

	public function openSettingsMenu(Player $player) : void{
		$uuid = strtolower($player->getUniqueId()->toString());
		$data = $this->dataRepository->getLoaded($uuid);
		if($data === null){
			return;
		}
		$settings = $data->getSettings();
		$labels = $this->configManager->getSettings()["labels"] ?? [];

		$form = new CustomForm(self::MARKER_SETTINGS . "§fSETTINGS", function(Player $submitter, array $values) use ($data) : void{
			$settings = $data->getSettings();
			foreach(PlayerSettings::ALL_KEYS as $key){
				if(isset($values[$key])){
					$settings->set($key, (bool) $values[$key]);
				}
			}
			$data->markDirty();
			$this->lobbyService->applyVisibilityFor($submitter);
			if(!$settings->isScoreboardVisible()){
				$this->scoreboardService->remove($submitter);
			}else{
				$this->scoreboardService->updatePlayer($submitter);
			}
			$this->messages->sendRaw($submitter, "Your settings have been saved.");
			$this->soundUtil->playSuccess($submitter);
		});

		foreach(PlayerSettings::ALL_KEYS as $key){
			$label = is_string($labels[$key] ?? null) ? $labels[$key] : ucwords(str_replace("-", " ", $key));
			$form->addToggle($key, "§f" . $label, $settings->get($key));
		}

		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openLeaderboardsMenu(Player $player) : void{
		$categories = [
			"elo" => ["Global ELO", "ranked"],
			"wins" => ["Total Wins", "leaderboard"],
			"ranked_wins" => ["Ranked Wins", "ranked"],
			"kills" => ["Duel Kills", "classic"],
			"kdr" => ["Global KDR", "stats"],
			"streak" => ["Best Streak", "combo"],
			"ffa_kills" => ["FFA Kills", "ffa"],
			"ffa_streak" => ["FFA Streak", "ffa"],
			"seasonal_wins" => ["Seasonal", "leaderboard"],
		];
		$form = new SimpleForm(self::MARKER_NAV . "§fLEADERBOARDS", "§fTop rankings. §7Select a category.", function(Player $submitter, int $idx, ?string $key) use ($categories) : void{
			if($key === null){
				return;
			}
			if(str_starts_with($key, "kit_elo:")){
				$kitId = substr($key, 8);
				$label = ($this->kitManager->get($kitId)?->displayName ?? ucfirst($kitId)) . " ELO";
			}else{
				$label = $categories[$key][0] ?? ucfirst($key);
			}
			$this->openLeaderboardView($submitter, $key, $label);
		});
		foreach($categories as $key => [$label, $icon]){
			$form->addButton("§f" . strtoupper($label) . "\n§r§7Top players", $key, 0, self::iconPath($icon));
		}
		foreach($this->kitManager->getRankedKits() as $kit){
			$form->addButton("§f" . strtoupper($kit->displayName) . "\n§r§7Kit ELO", "kit_elo:" . $kit->id, 0, self::resolveKitIcon($kit->id));
		}
		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openLeaderboardView(Player $player, string $category, string $label) : void{
		$pageSize = $this->configManager->getInt("leaderboard.page-size", 10);
		$entries = $this->leaderboardService->getTop($category, $pageSize);
		$lines = ["§f" . strtoupper($label), ""];
		if(empty($entries)){
			$lines[] = "§7No leaderboard entries yet.";
		}else{
			foreach($entries as $i => $row){
				$rank = $i + 1;
				$val = is_float($row["value"]) ? number_format($row["value"], 2) : (string) $row["value"];
				$lines[] = "§7#{$rank} §f{$row["name"]} §7- {$val}";
			}
		}
		$form = new SimpleForm(self::MARKER_STATS . "§fLEADERBOARD", implode("\n", $lines), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === "back"){
				$this->openLeaderboardsMenu($submitter);
			}
		});
		$form->addButton("§fBack to Leaderboards", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openDuelRequestMenu(Player $sender, Player $target) : void{
		$form = new SimpleForm(
			self::MARKER_NAV . "§fDUEL " . strtoupper($target->getName()),
			"§fChallenge {$target->getName()}. §7Select a kit.",
			function(Player $submitter, int $idx, ?string $key) use ($target) : void{
				if($key === null || !$target->isOnline()){
					return;
				}
				$kit = $this->kitManager->get($key);
				if($kit !== null){
					$this->duelManager->sendDuelRequest($submitter, $target, $kit, false);
				}
			}
		);
		foreach($this->kitManager->getAll() as $kit){
			$form->addButton("§f" . strtoupper($kit->displayName) . "\n§r§7Send invite", $kit->id, 0, self::resolveKitIcon($kit->id));
		}
		$this->soundUtil->playClick($sender);
		$sender->sendForm($form);
	}

	public function openSpectateMenu(Player $player) : void{
		$matches = $this->duelManager->getActiveMatches();
		$form = new SimpleForm(self::MARKER_NAV . "§fSPECTATE", "§fLive matches. §7Active duels: §f" . count($matches), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			$match = $this->duelManager->getMatch($key);
			if($match !== null){
				$this->spectatorService->startSpectating($submitter, $match, $this->duelManager);
			}
		});
		if(empty($matches)){
			$form->addButton("§fNO MATCHES\n§r§7Check back soon", null, 0, self::iconPath("spectate"));
		}else{
			foreach($matches as $match){
				if($match->getState()->isFinished()){
					continue;
				}
				$names = implode(" vs ", array_values($match->getParticipants()));
				$form->addButton("§f" . strtoupper($match->kit->displayName) . "\n§r§7{$names}", $match->id, 0, self::resolveKitIcon($match->kit->id));
			}
		}
		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openSpectatorTeleportMenu(Player $spectator) : void{
		$session = $this->sessionManager->get($spectator->getUniqueId()->toString());
		$matchId = $session?->getSpectatingMatchId();
		$match = $matchId !== null ? $this->duelManager->getMatch($matchId) : null;
		if($match === null){
			return;
		}
		$form = new SimpleForm(self::MARKER_LIST . "§fTELEPORT", "§7Select a fighter to teleport to.", function(Player $submitter, int $idx, ?string $key) use ($match) : void{
			if($key !== null){
				$this->spectatorService->teleportToParticipant($submitter, $key, $match);
			}
		});
		foreach($match->getParticipants() as $uuid => $name){
			$form->addButton("§f{$name}", $uuid, 0, self::iconPath("spectate"));
		}
		$spectator->sendForm($form);
	}

	public function openPartyMenu(Player $player) : void{
		$party = $this->partyManager->getPartyOf($player->getUniqueId()->toString());
		if($party === null){
			$form = new SimpleForm(self::MARKER_NAV . "§fPARTY", "§fGroup play. §7Create a party to fight together.", function(Player $submitter, int $idx, ?string $key) : void{
				if($key === "create"){
					$this->partyManager->create($submitter);
				}
			});
			$form->addButton("§fCREATE PARTY\n§r§7Invite players", "create", 0, self::iconPath("party"));
			$player->sendForm($form);
			return;
		}
		$names = implode(", ", array_values($party->getMembers()));
		$content = "§fMembers ({$party->getSize()}): §7{$names}";
		$isLeader = $party->isLeader($player->getUniqueId()->toString());
		$form = new SimpleForm(self::MARKER_NAV . "§fPARTY", $content, function(Player $submitter, int $idx, ?string $key) : void{
			if($key === "duel"){
				$this->openPartyModeKitMenu($submitter, false);
			}elseif($key === "ffa"){
				$this->openPartyModeKitMenu($submitter, true);
			}elseif($key === "leave"){
				$this->partyManager->leave($submitter->getUniqueId()->toString());
			}elseif($key === "disband"){
				$this->partyManager->disband($submitter);
			}
		});
		if($isLeader){
			$form->addButton("§fPARTY DUEL\n§r§7Split into 2 teams", "duel", 0, self::iconPath("unranked"));
			$form->addButton("§fPARTY FFA\n§r§7Free for all match", "ffa", 0, self::iconPath("ffa"));
			$form->addButton("§fDISBAND\n§r§7Close party", "disband", 0, self::iconPath("close"));
		}
		$form->addButton("§fLEAVE PARTY\n§r§7Exit group", "leave", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	private function openPartyModeKitMenu(Player $leader, bool $isFfa) : void{
		$party = $this->partyManager->getPartyOf($leader->getUniqueId()->toString());
		if($party === null || !$party->isLeader($leader->getUniqueId()->toString())){
			return;
		}
		$form = new SimpleForm(
			self::MARKER_NAV . ($isFfa ? "§fPARTY FFA" : "§fPARTY DUEL"),
			"§fChoose a kit. §7Members must be in the lobby.",
			function(Player $submitter, int $idx, ?string $key) use ($party, $isFfa) : void{
				if($key === null){
					return;
				}
				$kit = $this->kitManager->get($key);
				if($kit === null){
					return;
				}
				$members = $this->partyManager->getOnlineMembers($party);
				if(count($members) < 2){
					$this->messages->send($submitter, "queue.party-too-small");
					return;
				}
				foreach($members as $m){
					$ms = $this->sessionManager->get($m->getUniqueId()->toString());
					if($ms === null || !$ms->isInLobby()){
						$this->messages->send($submitter, "duel.target-busy", ["player" => $m->getName()]);
						return;
					}
				}
				if($isFfa){
					$match = $this->duelManager->createMatch($kit, $members, [], false, true, true);
				}else{
					[$teamA, $teamB] = $this->partyManager->splitIntoTeams($party);
					$match = $this->duelManager->createMatch($kit, $teamA, $teamB, false, true, false);
				}
				if($match === null){
					$this->messages->send($submitter, "queue.no-arena", ["kit" => $kit->displayName]);
					return;
				}
				$this->partyManager->broadcast($party, $this->messages->get("party.match-started", [
					"mode" => $isFfa ? "FFA" : "Duel",
					"kit" => $kit->displayName,
				], true));
			}
		);
		foreach($this->kitManager->getAll() as $kit){
			$form->addButton("§f" . strtoupper($kit->displayName) . "\n§r§7Start match", $kit->id, 0, self::resolveKitIcon($kit->id));
		}
		$leader->sendForm($form);
	}

	public function openAdminMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.command.helium") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$maintenance = $this->configManager->getBool("maintenance.enabled", false) ? "ON" : "OFF";
		$content = "§7Arenas: §f" . count($this->arenaManager->getAll())
			. " §7| Kits: §f" . count($this->kitManager->getAll())
			. " §7| Matches: §f" . $this->duelManager->getActiveMatchCount()
			. "\n§7Season: §f" . $this->seasonManager->getCurrentSeason()
			. " §7| Maintenance: §f{$maintenance}";

		$form = new SimpleForm(self::MARKER_LIST . "§fHELIUM+ ADMIN", $content, function(Player $submitter, int $idx, ?string $key) : void{
			match ($key) {
				"arenas" => $this->openArenaListMenu($submitter),
				"kits" => $this->openKitListMenu($submitter),
				"ffa" => $this->openFfaAdminMenu($submitter),
				"lobby" => $this->openLobbyAdminMenu($submitter),
				"players" => $this->openPlayerAdminSearchMenu($submitter),
				"elo" => $this->openEloAdminForm($submitter),
				"season" => $this->openSeasonAdminMenu($submitter),
				"config" => $this->openEngineConfigForm($submitter),
				"staff" => $this->staffService->toggleStaffMode($submitter),
				"debug" => $this->openDebugMenu($submitter),
				"maintenance" => (function() use ($submitter) : void{
					$next = !$this->configManager->getBool("maintenance.enabled", false);
					$this->configManager->setConfigValue("maintenance.enabled", $next);
					$this->messages->send($submitter, "admin.maintenance-set", ["state" => $next ? "ON" : "OFF"]);
					$this->openAdminMenu($submitter);
				})(),
				"reload" => (function() use ($submitter) : void{
					$this->reloadAllSystems();
					$this->messages->send($submitter, "general.reloaded");
					$this->openAdminMenu($submitter);
				})(),
				default => null,
			};
		});
		$form->addButton("§fArena Manager §7- Create & edit arenas", "arenas", 0, self::iconPath("bridge"));
		$form->addButton("§fKit Manager §7- Edit kits, KB & items", "kits", 0, self::iconPath("classic"));
		$form->addButton("§fFFA Manager §7- Configure FFA arenas", "ffa", 0, self::iconPath("ffa"));
		$form->addButton("§fLobby Settings §7- Spawn, protections & double jump", "lobby", 0, self::iconPath("unranked"));
		$form->addButton("§fPlayer Data §7- Inspect, save or reset players", "players", 0, self::iconPath("party"));
		$form->addButton("§fELO Manager §7- Set or adjust player ELO", "elo", 0, self::iconPath("ranked"));
		$form->addButton("§fSeason & Ranked §7- K-factors & season reset", "season", 0, self::iconPath("leaderboard"));
		$form->addButton("§fEngine Config §7- Matchmaking, duel, FFA & chat", "config", 0, self::iconPath("settings"));
		$form->addButton("§fToggle Staff Mode §7- Freeze stick & staff tools", "staff", 0, self::iconPath("spectate"));
		$form->addButton("§fDebug Info §7- Live engine status & TPS", "debug", 0, self::iconPath("stats"));
		$form->addButton("§fToggle Maintenance §7- Currently: {$maintenance}", "maintenance", 0, self::iconPath("close"));
		$form->addButton("§fReload Configs §7- Reload all YAML files", "reload", 0, self::iconPath("history"));
		$player->sendForm($form);
	}

	private function reloadAllSystems() : void{
		$this->configManager->reloadAll();
		$this->kitManager->reload();
		$this->arenaManager->reload();
		$this->rankingManager->reload();
		$this->seasonManager->reload();
		$this->matchmakingManager->updateSettings(
			$this->configManager->getInt("matchmaking.initial-elo-range", 100),
			$this->configManager->getInt("matchmaking.range-expansion-step", 50),
			$this->configManager->getInt("matchmaking.range-expansion-interval-seconds", 5),
			$this->configManager->getInt("matchmaking.max-elo-range", 1000),
			$this->configManager->getBool("matchmaking.unranked-wait-ignore-elo", true),
		);
		$this->partyManager->updateSettings(
			$this->configManager->getInt("party.max-size", 8),
			$this->configManager->getInt("party.invite-expire-seconds", 60),
		);
		$this->leaderboardService->invalidate();
	}

	// ---- Interactive Kit Manager Menus ----

	public function openKitListMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.kit") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$kits = $this->kitManager->getAll();
		$form = new SimpleForm(self::MARKER_LIST . "§fKIT MANAGER", "§7Total kits: §f" . count($kits), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__create__"){
				$this->openCreateKitForm($submitter);
				return;
			}
			if($key === "__back__"){
				$this->openAdminMenu($submitter);
				return;
			}
			$kit = $this->kitManager->get($key);
			if($kit !== null){
				$this->openKitEditMenu($submitter, $kit);
			}
		});
		$form->addButton("§fCreate New Kit §7- From your current inventory", "__create__", 0, self::iconPath("settings"));
		foreach($kits as $kit){
			$flags = [];
			if($kit->rankedEnabled){
				$flags[] = "Ranked";
			}
			if($kit->ffaEnabled){
				$flags[] = "FFA";
			}
			$tag = empty($flags) ? "Unranked" : implode("/", $flags);
			$form->addButton("§f{$kit->displayName} §7({$kit->winCondition->value}) - {$tag}", $kit->id, 0, self::resolveKitIcon($kit->id));
		}
		$form->addButton("§fBack to Admin Menu", "__back__", 0, self::iconPath("back"));
		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openCreateKitForm(Player $player) : void{
		$winOptions = ["elimination", "boxing_hits", "bridge_score", "sumo_out"];
		$form = new CustomForm(self::MARKER_SETTINGS . "§fCREATE KIT", function(Player $submitter, array $values) use ($winOptions) : void{
			$id = strtolower(trim((string) ($values["id"] ?? "")));
			$id = preg_replace('/[^a-z0-9_\-]/', '', $id) ?? "";
			if($id === ""){
				$this->messages->sendRaw($submitter, "Kit ID must contain letters or numbers.");
				return;
			}
			if($this->kitManager->get($id) !== null){
				$this->messages->sendRaw($submitter, "Kit §f{$id} §7already exists.");
				return;
			}
			$display = trim((string) ($values["display"] ?? ""));
			$win = WinCondition::fromString($winOptions[(int) ($values["win"] ?? 0)] ?? "elimination");
			$kit = new Kit(
				id: $id,
				displayName: $display !== "" ? $display : ucfirst($id),
				description: trim((string) ($values["desc"] ?? "")),
				winCondition: $win,
				rankedEnabled: (bool) ($values["ranked"] ?? true),
				ffaEnabled: (bool) ($values["ffa"] ?? false),
			);
			$this->kitManager->captureFromPlayer($submitter, $kit);
			$this->messages->sendRaw($submitter, "Created kit §f{$kit->id} §7from your inventory.");
			$this->openKitEditMenu($submitter, $kit);
		});
		$form->addInput("id", "§fKit ID (no spaces)", "e.g. mykit", "");
		$form->addInput("display", "§fDisplay Name", "e.g. My Kit", "");
		$form->addInput("desc", "§fDescription", "Short description", "");
		$form->addDropdown("win", "§fWin Condition", ["Elimination", "Boxing Hits", "Bridge Score", "Sumo Out"], 0);
		$form->addToggle("ranked", "§fRanked Enabled", true);
		$form->addToggle("ffa", "§fFFA Enabled", false);
		$player->sendForm($form);
	}

	public function openKitEditMenu(Player $player, Kit $kit) : void{
		$content = "§f{$kit->displayName} §7({$kit->id}) | Win: §f{$kit->winCondition->value}"
			. "\n§7KB: §f{$kit->knockback->horizontal}/{$kit->knockback->vertical} §7| CD: §f{$kit->knockback->attackCooldown}t §7| DMG: §f{$kit->knockback->damageMultiplier}x";
		$form = new SimpleForm(self::MARKER_LIST . "§fEDIT " . strtoupper($kit->id), $content, function(Player $submitter, int $idx, ?string $key) use ($kit) : void{
			match ($key) {
				"props" => $this->openKitPropertiesForm($submitter, $kit),
				"kb" => $this->openKitKnockbackForm($submitter, $kit),
				"capture" => (function() use ($submitter, $kit) : void{
					$this->kitManager->captureFromPlayer($submitter, $kit);
					$this->messages->sendRaw($submitter, "Captured your inventory and armor into kit §f{$kit->id}§7.");
					$this->openKitEditMenu($submitter, $kit);
				})(),
				"equip" => (function() use ($submitter, $kit) : void{
					$this->kitManager->applyToPlayer($submitter, $kit);
					$this->messages->sendRaw($submitter, "Equipped kit §f{$kit->displayName} §7for testing.");
				})(),
				"arenas" => $this->openKitArenasForm($submitter, $kit),
				"delete" => $this->openKitDeleteConfirm($submitter, $kit),
				"back" => $this->openKitListMenu($submitter),
				default => null,
			};
		});
		$form->addButton("§fEdit Properties §7- Name, rules, duration, win limits", "props", 0, self::iconPath("settings"));
		$form->addButton("§fKnockback & Combat §7- H/V KB, cooldown, damage", "kb", 0, self::iconPath("combo"));
		$form->addButton("§fCapture Inventory §7- Save your current items & armor", "capture", 0, self::iconPath("stats"));
		$form->addButton("§fEquip Kit §7- Test items on yourself", "equip", 0, self::resolveKitIcon($kit->id));
		$form->addButton("§fAllowed Blocks & Arenas §7- Restrict compatibility", "arenas", 0, self::iconPath("bridge"));
		$form->addButton("§fDelete Kit §7- Remove permanently", "delete", 0, self::iconPath("close"));
		$form->addButton("§fBack to Kits", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openKitPropertiesForm(Player $player, Kit $kit) : void{
		$wins = ["elimination", "boxing_hits", "bridge_score", "sumo_out"];
		$winIdx = array_search($kit->winCondition->value, $wins, true);
		if($winIdx === false){
			$winIdx = 0;
		}
		$form = new CustomForm(self::MARKER_SETTINGS . "§fKIT PROPERTIES", function(Player $submitter, array $values) use ($kit, $wins) : void{
			$display = trim((string) ($values["display"] ?? $kit->displayName));
			if($display !== ""){
				$kit->displayName = $display;
			}
			$kit->description = trim((string) ($values["desc"] ?? $kit->description));
			$kit->winCondition = WinCondition::fromString($wins[(int) ($values["win"] ?? 0)] ?? $kit->winCondition->value);
			if(is_numeric($values["duration"] ?? null)){
				$kit->durationSeconds = max(30, (int) $values["duration"]);
			}
			$kit->rankedEnabled = (bool) ($values["ranked"] ?? $kit->rankedEnabled);
			$kit->ffaEnabled = (bool) ($values["ffa"] ?? $kit->ffaEnabled);
			$kit->hungerEnabled = (bool) ($values["hunger"] ?? $kit->hungerEnabled);
			$kit->naturalRegen = (bool) ($values["regen"] ?? $kit->naturalRegen);
			$kit->blockPlace = (bool) ($values["bplace"] ?? $kit->blockPlace);
			$kit->blockBreak = (bool) ($values["bbreak"] ?? $kit->blockBreak);
			$kit->dropItems = (bool) ($values["drop"] ?? $kit->dropItems);
			if(is_numeric($values["pearl"] ?? null)){
				$kit->pearlCooldownSeconds = max(0, (int) $values["pearl"]);
			}
			if(is_numeric($values["soup"] ?? null)){
				$kit->soupHeal = max(0.0, (float) $values["soup"]);
			}
			if(is_numeric($values["boxing"] ?? null)){
				$kit->boxingHits = max(1, (int) $values["boxing"]);
			}
			if(is_numeric($values["bridge"] ?? null)){
				$kit->bridgeScoreLimit = max(1, (int) $values["bridge"]);
			}
			$this->kitManager->saveKit($kit);
			$this->messages->sendRaw($submitter, "Saved properties for kit §f{$kit->id}§7.");
			$this->openKitEditMenu($submitter, $kit);
		});
		$form->addInput("display", "§fDisplay Name", "", $kit->displayName);
		$form->addInput("desc", "§fDescription", "", $kit->description);
		$form->addDropdown("win", "§fWin Condition", ["Elimination", "Boxing Hits", "Bridge Score", "Sumo Out"], $winIdx);
		$form->addInput("duration", "§fMatch Duration (seconds)", "300", (string) $kit->durationSeconds);
		$form->addToggle("ranked", "§fRanked Enabled", $kit->rankedEnabled);
		$form->addToggle("ffa", "§fFFA Enabled", $kit->ffaEnabled);
		$form->addToggle("hunger", "§fHunger Enabled", $kit->hungerEnabled);
		$form->addToggle("regen", "§fNatural Regeneration", $kit->naturalRegen);
		$form->addToggle("bplace", "§fAllow Block Place", $kit->blockPlace);
		$form->addToggle("bbreak", "§fAllow Block Break", $kit->blockBreak);
		$form->addToggle("drop", "§fAllow Item Dropping", $kit->dropItems);
		$form->addInput("pearl", "§fEnderPearl Cooldown (seconds)", "0", (string) $kit->pearlCooldownSeconds);
		$form->addInput("soup", "§fSoup Heal Amount (HP)", "0", (string) $kit->soupHeal);
		$form->addInput("boxing", "§fBoxing Hit Target", "100", (string) $kit->boxingHits);
		$form->addInput("bridge", "§fBridge Score Limit", "5", (string) $kit->bridgeScoreLimit);
		$player->sendForm($form);
	}

	public function openKitKnockbackForm(Player $player, Kit $kit) : void{
		$kb = $kit->knockback;
		$form = new CustomForm(self::MARKER_SETTINGS . "§fKNOCKBACK " . strtoupper($kit->id), function(Player $submitter, array $values) use ($kit, $kb) : void{
			$h = is_numeric($values["h"] ?? null) ? max(0.0, (float) $values["h"]) : $kb->horizontal;
			$v = is_numeric($values["v"] ?? null) ? max(0.0, (float) $values["v"]) : $kb->vertical;
			$cd = is_numeric($values["cd"] ?? null) ? max(0, (int) $values["cd"]) : $kb->attackCooldown;
			$dmg = is_numeric($values["dmg"] ?? null) ? max(0.0, (float) $values["dmg"]) : $kb->damageMultiplier;
			$pkb = is_numeric($values["pkb"] ?? null) ? max(0.0, (float) $values["pkb"]) : $kb->projectileKnockback;
			$pot = is_numeric($values["pot"] ?? null) ? max(0.1, (float) $values["pot"]) : $kb->potionSpeedMultiplier;
			$kit->knockback = new KnockbackProfile($h, $v, $cd, $dmg, $pkb, $pot);
			$this->kitManager->saveKit($kit);
			$this->messages->sendRaw($submitter, "Saved combat profile for §f{$kit->id}§7.");
			$this->openKitEditMenu($submitter, $kit);
		});
		$form->addInput("h", "§fHorizontal Knockback", "0.40", (string) $kb->horizontal);
		$form->addInput("v", "§fVertical Knockback Limit", "0.395", (string) $kb->vertical);
		$form->addInput("cd", "§fAttack Cooldown (ticks)", "10", (string) $kb->attackCooldown);
		$form->addInput("dmg", "§fDamage Multiplier", "1.0", (string) $kb->damageMultiplier);
		$form->addInput("pkb", "§fProjectile Knockback", "0.38", (string) $kb->projectileKnockback);
		$form->addInput("pot", "§fSplash Potion Speed Multiplier", "1.0", (string) $kb->potionSpeedMultiplier);
		$player->sendForm($form);
	}

	public function openKitArenasForm(Player $player, Kit $kit) : void{
		$arenas = $this->arenaManager->getAll();
		$form = new CustomForm(self::MARKER_SETTINGS . "§fKIT COMPATIBILITY", function(Player $submitter, array $values) use ($kit, $arenas) : void{
			$blocksRaw = trim((string) ($values["blocks"] ?? ""));
			$kit->allowedBlocks = $blocksRaw === ""
				? []
				: array_values(array_filter(array_map(static fn(string $s) : string => strtolower(trim($s)), explode(",", $blocksRaw))));
			$selected = [];
			foreach($arenas as $arena){
				if($arena->type !== ArenaType::FFA && !empty($values["arena_" . $arena->id])){
					$selected[] = $arena->id;
				}
			}
			$kit->compatibleArenas = $selected;
			$this->kitManager->saveKit($kit);
			$this->messages->sendRaw($submitter, "Updated blocks & arenas for kit §f{$kit->id}§7.");
			$this->openKitEditMenu($submitter, $kit);
		});
		$form->addInput("blocks", "§fAllowed Blocks (comma-separated, blank = all)", "e.g. stained_clay, hardened_clay", implode(", ", $kit->allowedBlocks));
		$form->addLabel("§7Leave all arena toggles OFF to allow every matching arena.");
		foreach($arenas as $arena){
			if($arena->type !== ArenaType::FFA){
				$form->addToggle("arena_" . $arena->id, "§f{$arena->id} ({$arena->type->value})", in_array($arena->id, $kit->compatibleArenas, true));
			}
		}
		$player->sendForm($form);
	}

	public function openKitDeleteConfirm(Player $player, Kit $kit) : void{
		$form = new ModalForm(
			"Delete Kit?",
			"§7Are you sure you want to delete kit §f{$kit->id}§7?",
			"Delete",
			"Cancel",
			function(Player $submitter, bool $confirmed) use ($kit) : void{
				if(!$confirmed){
					$this->openKitEditMenu($submitter, $kit);
					return;
				}
				$this->kitManager->deleteKit($kit->id);
				$this->messages->sendRaw($submitter, "Deleted kit §f{$kit->id}§7.");
				$this->openKitListMenu($submitter);
			}
		);
		$player->sendForm($form);
	}

	// ---- FFA Manager Menus ----

	public function openFfaAdminMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.ffa") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$ffaArenas = array_filter($this->arenaManager->getAll(), static fn(Arena $a) : bool => $a->type === ArenaType::FFA);
		$form = new SimpleForm(self::MARKER_LIST . "§fFFA MANAGER", "§7Total FFA arenas: §f" . count($ffaArenas) . " §7| Playing: §f" . $this->ffaManager->getTotalPlayersInFfa(), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__create__"){
				$this->openCreateArenaForm($submitter);
				return;
			}
			if($key === "__settings__"){
				$this->openEngineConfigForm($submitter);
				return;
			}
			if($key === "__back__"){
				$this->openAdminMenu($submitter);
				return;
			}
			$arena = $this->arenaManager->get($key);
			if($arena !== null){
				$this->openArenaEditMenu($submitter, $arena);
			}
		});
		$form->addButton("§fCreate FFA Arena §7- Set type to FFA", "__create__", 0, self::iconPath("ffa"));
		$form->addButton("§fFFA Global Rules §7- Combat tag, heal, refill, rewards", "__settings__", 0, self::iconPath("settings"));
		foreach($ffaArenas as $arena){
			$kitName = $arena->ffaKitId ?? "None";
			$state = $arena->enabled ? "Enabled" : "Disabled";
			$form->addButton("§f{$arena->id} §7- Kit: {$kitName} ({$state}, " . $this->ffaManager->getPlayerCount($arena->id) . " playing)", $arena->id, 0, self::iconPath("ffa"));
		}
		$form->addButton("§fBack to Admin Menu", "__back__", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	// ---- Lobby Settings Menus ----

	public function openLobbyAdminMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.lobby") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$world = $this->configManager->getString("lobby.world", "world");
		$voidY = $this->configManager->getFloat("lobby.void-y", 0.0);
		$form = new SimpleForm(self::MARKER_LIST . "§fLOBBY SETTINGS", "§7World: §f{$world} §7| Void Y: §f{$voidY}", function(Player $submitter, int $idx, ?string $key) : void{
			match ($key) {
				"setspawn" => (function() use ($submitter) : void{
					$this->lobbyService->setLobbySpawn($submitter->getLocation());
					$this->messages->sendRaw($submitter, "Lobby spawn saved at your current location.");
					$this->openLobbyAdminMenu($submitter);
				})(),
				"config" => $this->openLobbyConfigForm($submitter),
				"tp" => (function() use ($submitter) : void{
					$this->lobbyService->sendToLobby($submitter, true);
					$this->messages->send($submitter, "general.teleported-spawn");
				})(),
				"back" => $this->openAdminMenu($submitter),
				default => null,
			};
		});
		$form->addButton("§fSet Lobby Spawn Here §7- Save coordinates & rotation", "setspawn", 0, self::iconPath("unranked"));
		$form->addButton("§fProtections & Double Jump §7- Edit lobby flags", "config", 0, self::iconPath("settings"));
		$form->addButton("§fTeleport to Lobby §7- Test spawn point", "tp", 0, self::iconPath("spectate"));
		$form->addButton("§fBack to Admin Menu", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openLobbyConfigForm(Player $player) : void{
		$form = new CustomForm(self::MARKER_SETTINGS . "§fLOBBY CONFIG", function(Player $submitter, array $values) : void{
			if(is_numeric($values["void_y"] ?? null)){
				$this->configManager->setConfigValue("lobby.void-y", (float) $values["void_y"]);
			}
			$this->configManager->setConfigValue("lobby.disable-pvp", (bool) ($values["no_pvp"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-hunger", (bool) ($values["no_hunger"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-fall-damage", (bool) ($values["no_fall"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-item-drop", (bool) ($values["no_drop"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-inventory-modification", (bool) ($values["no_inv"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-block-place", (bool) ($values["no_place"] ?? true));
			$this->configManager->setConfigValue("lobby.disable-block-break", (bool) ($values["no_break"] ?? true));
			$this->configManager->setConfigValue("lobby.double-jump.enabled", (bool) ($values["dj_en"] ?? true));
			if(is_numeric($values["dj_h"] ?? null)){
				$this->configManager->setConfigValue("lobby.double-jump.horizontal-velocity", (float) $values["dj_h"]);
			}
			if(is_numeric($values["dj_v"] ?? null)){
				$this->configManager->setConfigValue("lobby.double-jump.vertical-velocity", (float) $values["dj_v"]);
			}
			if(is_numeric($values["dj_cd"] ?? null)){
				$this->configManager->setConfigValue("lobby.double-jump.cooldown-ms", max(0, (int) $values["dj_cd"]));
			}
			$this->messages->sendRaw($submitter, "Saved lobby settings.");
			$this->openLobbyAdminMenu($submitter);
		});
		$form->addInput("void_y", "§fVoid Rescue Y", "0", (string) $this->configManager->getFloat("lobby.void-y", 0.0));
		$form->addToggle("no_pvp", "§fDisable PvP", $this->configManager->getBool("lobby.disable-pvp", true));
		$form->addToggle("no_hunger", "§fDisable Hunger", $this->configManager->getBool("lobby.disable-hunger", true));
		$form->addToggle("no_fall", "§fDisable Fall Damage", $this->configManager->getBool("lobby.disable-fall-damage", true));
		$form->addToggle("no_drop", "§fDisable Item Drop", $this->configManager->getBool("lobby.disable-item-drop", true));
		$form->addToggle("no_inv", "§fDisable Inventory Edit", $this->configManager->getBool("lobby.disable-inventory-modification", true));
		$form->addToggle("no_place", "§fDisable Block Place", $this->configManager->getBool("lobby.disable-block-place", true));
		$form->addToggle("no_break", "§fDisable Block Break", $this->configManager->getBool("lobby.disable-block-break", true));
		$form->addToggle("dj_en", "§fDouble Jump Enabled", $this->configManager->getBool("lobby.double-jump.enabled", true));
		$form->addInput("dj_h", "§fDouble Jump Horizontal", "1.15", (string) $this->configManager->getFloat("lobby.double-jump.horizontal-velocity", 1.15));
		$form->addInput("dj_v", "§fDouble Jump Vertical", "0.65", (string) $this->configManager->getFloat("lobby.double-jump.vertical-velocity", 0.65));
		$form->addInput("dj_cd", "§fDouble Jump Cooldown (ms)", "1500", (string) $this->configManager->getInt("lobby.double-jump.cooldown-ms", 1500));
		$player->sendForm($form);
	}

	// ---- Player Data & ELO Admin Menus ----

	public function openPlayerAdminSearchMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.player") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$form = new SimpleForm(self::MARKER_LIST . "§fPLAYER DATA", "§7Cached players: §f" . $this->dataRepository->getLoadedCount(), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__lookup__"){
				$this->openOfflinePlayerLookupForm($submitter);
				return;
			}
			if($key === "__back__"){
				$this->openAdminMenu($submitter);
				return;
			}
			$data = $this->dataRepository->getLoaded($key) ?? $this->dataRepository->loadOfflineByUuid($key);
			if($data !== null){
				$this->openPlayerAdminActionsMenu($submitter, $data);
			}
		});
		$form->addButton("§fLookup Offline Player §7- Search by name", "__lookup__", 0, self::iconPath("spectate"));
		foreach($this->server->getOnlinePlayers() as $online){
			$uuid = $online->getUniqueId()->toString();
			$elo = $this->dataRepository->getLoaded($uuid)?->globalElo ?? $this->rankingManager->getStartingElo();
			$form->addButton("§f{$online->getName()} §7- ELO: {$elo}", $uuid, 0, self::iconPath("party"));
		}
		$form->addButton("§fBack to Admin Menu", "__back__", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openOfflinePlayerLookupForm(Player $player) : void{
		$form = new CustomForm(self::MARKER_SETTINGS . "§fLOOKUP PLAYER", function(Player $submitter, array $values) : void{
			$name = trim((string) ($values["name"] ?? ""));
			if($name === ""){
				return;
			}
			$online = $this->server->getPlayerByPrefix($name);
			$data = $online !== null
				? $this->dataRepository->getLoaded($online->getUniqueId()->toString())
				: $this->dataRepository->loadOfflineByName($name);
			if($data === null){
				$this->messages->send($submitter, "general.data-not-found", ["player" => $name]);
				return;
			}
			$this->openPlayerAdminActionsMenu($submitter, $data);
		});
		$form->addInput("name", "§fPlayer Name", "Enter exact or partial name", "");
		$player->sendForm($form);
	}

	public function openPlayerAdminActionsMenu(Player $player, PlayerData $data) : void{
		$div = $this->rankingManager->getDivisionForElo($data->globalElo)->name;
		$content = "§f{$data->name} §7({$data->uuid})"
			. "\n§7Global ELO: §f{$data->globalElo} §7({$div}) | Matches: §f{$data->getTotalMatchesPlayed()}"
			. "\n§7Ranked: §f{$data->rankedWins}W/{$data->rankedLosses}L §7| FFA: §f{$data->ffaKills}K/{$data->ffaDeaths}D";
		$form = new SimpleForm(self::MARKER_LIST . "§fMANAGE " . strtoupper($data->name), $content, function(Player $submitter, int $idx, ?string $key) use ($data) : void{
			match ($key) {
				"stats" => $this->openStatsMenu($submitter, $data),
				"elo" => $this->openEloAdminForm($submitter, $data->name),
				"save" => (function() use ($submitter, $data) : void{
					$this->dataRepository->save($data, true);
					$this->messages->sendRaw($submitter, "Saved data for §f{$data->name}§7.");
					$this->openPlayerAdminActionsMenu($submitter, $data);
				})(),
				"reset" => $this->openResetPlayerConfirm($submitter, $data),
				"back" => $this->openPlayerAdminSearchMenu($submitter),
				default => null,
			};
		});
		$form->addButton("§fView Full Statistics", "stats", 0, self::iconPath("stats"));
		$form->addButton("§fEdit Player ELO", "elo", 0, self::iconPath("ranked"));
		$form->addButton("§fSave YAML Now", "save", 0, self::iconPath("history"));
		$form->addButton("§fReset Statistics", "reset", 0, self::iconPath("close"));
		$form->addButton("§fBack to Players", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openResetPlayerConfirm(Player $player, PlayerData $data) : void{
		$form = new ModalForm(
			"Reset Statistics?",
			"§7Reset ALL stats, ELO, and match history for §f{$data->name}§7?",
			"Reset",
			"Cancel",
			function(Player $submitter, bool $confirmed) use ($data) : void{
				if(!$confirmed){
					$this->openPlayerAdminActionsMenu($submitter, $data);
					return;
				}
				$data->resetStats($this->rankingManager->getStartingElo());
				$this->dataRepository->save($data, true);
				$this->leaderboardService->invalidate();
				$this->messages->sendRaw($submitter, "Reset statistics for §f{$data->name}§7.");
				$this->openPlayerAdminActionsMenu($submitter, $data);
			}
		);
		$player->sendForm($form);
	}

	public function openEloAdminForm(Player $player, string $prefillName = "") : void{
		if(!$player->hasPermission("heliumplus.admin.elo") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$kitIds = $this->kitManager->getAllIds();
		if(empty($kitIds)){
			$this->messages->sendRaw($player, "No kits are configured yet. Create a kit first.");
			return;
		}
		$form = new CustomForm(self::MARKER_SETTINGS . "§fELO MANAGER", function(Player $submitter, array $values) use ($kitIds) : void{
			$name = trim((string) ($values["name"] ?? ""));
			if($name === ""){
				return;
			}
			$online = $this->server->getPlayerByPrefix($name);
			$data = $online !== null
				? $this->dataRepository->getLoaded($online->getUniqueId()->toString())
				: $this->dataRepository->loadOfflineByName($name);
			if($data === null){
				$this->messages->send($submitter, "general.data-not-found", ["player" => $name]);
				return;
			}
			$kitId = $kitIds[(int) ($values["kit"] ?? 0)] ?? "nodebuff";
			$mode = (int) ($values["mode"] ?? 0); // 0 = Set, 1 = Add
			$valRaw = $values["amount"] ?? "";
			if(!is_numeric($valRaw)){
				$this->messages->sendRaw($submitter, "Please enter a valid number.");
				return;
			}
			$amount = (int) $valRaw;
			$ks = $data->getKitStats($kitId, $this->rankingManager->getStartingElo());
			$targetElo = $mode === 1 ? ($ks->elo + $amount) : $amount;
			$this->rankingManager->setPlayerElo($data, $kitId, $targetElo, $this->kitManager->getAllIds());
			$this->dataRepository->save($data, true);
			$this->leaderboardService->invalidate();
			$this->messages->sendRaw($submitter, "Updated §f{$data->name} §7{$kitId} ELO to §f{$ks->elo} §7(Global: §f{$data->globalElo}§7).");
		});
		$form->addInput("name", "§fPlayer Name", "Enter player name", $prefillName);
		$form->addDropdown("kit", "§fKit", $kitIds, 0);
		$form->addDropdown("mode", "§fAction", ["Set ELO", "Add / Subtract ELO"], 0);
		$form->addInput("amount", "§fValue", "e.g. 1200 or +25", "");
		$player->sendForm($form);
	}

	// ---- Season & Ranked Settings Menus ----

	public function openSeasonAdminMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.season") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$content = "§7Current Season: §f" . $this->seasonManager->getCurrentSeason()
			. "\n§7Started: §f" . $this->seasonManager->getStartedAt()
			. "\n§7Soft Reset Ratio: §f" . $this->seasonManager->getSoftResetRatio()
			. "\n§7Starting ELO: §f" . $this->rankingManager->getStartingElo();
		$form = new SimpleForm(self::MARKER_LIST . "§fSEASON & RANKED", $content, function(Player $submitter, int $idx, ?string $key) : void{
			match ($key) {
				"ranked_cfg" => $this->openRankedConfigForm($submitter),
				"reset" => $this->openSeasonResetConfirm($submitter),
				"back" => $this->openAdminMenu($submitter),
				default => null,
			};
		});
		$form->addButton("§fEdit Ranked Settings §7- ELO, K-factors, placements", "ranked_cfg", 0, self::iconPath("ranked"));
		$form->addButton("§fReset / Advance Season §7- Soft-reset all players", "reset", 0, self::iconPath("close"));
		$form->addButton("§fBack to Admin Menu", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	public function openRankedConfigForm(Player $player) : void{
		$ranks = $this->configManager->getRanks();
		$kf = is_array($ranks["k-factor"] ?? null) ? $ranks["k-factor"] : [];
		$season = is_array($ranks["season"] ?? null) ? $ranks["season"] : [];
		$modes = ["average_played", "average_all", "peak_weighted"];
		$currMode = array_search((string) ($ranks["global-elo-mode"] ?? "average_played"), $modes, true);
		if($currMode === false){
			$currMode = 0;
		}

		$form = new CustomForm(self::MARKER_SETTINGS . "§fRANKED CONFIG", function(Player $submitter, array $values) use ($ranks, $modes) : void{
			if(!is_array($ranks["k-factor"] ?? null)){
				$ranks["k-factor"] = [];
			}
			if(!is_array($ranks["season"] ?? null)){
				$ranks["season"] = [];
			}
			if(is_numeric($values["start"] ?? null)){ $ranks["starting-elo"] = max(0, (int) $values["start"]); }
			if(is_numeric($values["min"] ?? null)){ $ranks["min-elo"] = max(0, (int) $values["min"]); }
			if(is_numeric($values["max"] ?? null)){ $ranks["max-elo"] = max(100, (int) $values["max"]); }
			if(is_numeric($values["kf_def"] ?? null)){ $ranks["k-factor"]["default"] = max(1, (int) $values["kf_def"]); }
			if(is_numeric($values["kf_place"] ?? null)){ $ranks["k-factor"]["placement"] = max(1, (int) $values["kf_place"]); }
			if(is_numeric($values["kf_high_t"] ?? null)){ $ranks["k-factor"]["high-elo-threshold"] = max(0, (int) $values["kf_high_t"]); }
			if(is_numeric($values["kf_high"] ?? null)){ $ranks["k-factor"]["high-elo"] = max(1, (int) $values["kf_high"]); }
			if(is_numeric($values["place"] ?? null)){ $ranks["placement-matches"] = max(0, (int) $values["place"]); }
			if(is_numeric($values["ratio"] ?? null)){ $ranks["season"]["soft-reset-ratio"] = max(0.0, min(1.0, (float) $values["ratio"])); }
			$ranks["global-elo-mode"] = $modes[(int) ($values["mode"] ?? 0)] ?? "average_played";
			$this->configManager->saveYaml("ranks.yml", $ranks);
			$this->rankingManager->reload();
			$this->seasonManager->reload();
			$this->messages->sendRaw($submitter, "Saved ranked & ELO configuration.");
			$this->openSeasonAdminMenu($submitter);
		});
		$form->addInput("start", "§fStarting ELO", "1000", (string) ($ranks["starting-elo"] ?? 1000));
		$form->addInput("min", "§fMinimum ELO", "100", (string) ($ranks["min-elo"] ?? 100));
		$form->addInput("max", "§fMaximum ELO", "3500", (string) ($ranks["max-elo"] ?? 3500));
		$form->addInput("kf_def", "§fDefault K-Factor", "32", (string) ($kf["default"] ?? 32));
		$form->addInput("kf_place", "§fPlacement K-Factor", "48", (string) ($kf["placement"] ?? 48));
		$form->addInput("kf_high_t", "§fHigh-ELO Threshold", "1800", (string) ($kf["high-elo-threshold"] ?? 1800));
		$form->addInput("kf_high", "§fHigh-ELO K-Factor", "20", (string) ($kf["high-elo"] ?? 20));
		$form->addInput("place", "§fPlacement Matches", "5", (string) ($ranks["placement-matches"] ?? 5));
		$form->addInput("ratio", "§fSeason Soft-Reset Ratio (0.0-1.0)", "0.5", (string) ($season["soft-reset-ratio"] ?? 0.5));
		$form->addDropdown("mode", "§fGlobal ELO Mode", ["Average Played", "Average All", "Peak Weighted"], $currMode);
		$player->sendForm($form);
	}

	public function openSeasonResetConfirm(Player $player) : void{
		$next = $this->seasonManager->getCurrentSeason() + 1;
		$ratio = $this->seasonManager->getSoftResetRatio();
		$form = new ModalForm(
			"Advance to Season {$next}?",
			"§7Soft-reset all player ratings (ratio §f{$ratio}§7) and start §fSeason {$next}§7?",
			"Advance Season",
			"Cancel",
			function(Player $submitter, bool $confirmed) : void{
				if(!$confirmed){
					$this->openSeasonAdminMenu($submitter);
					return;
				}
				$summary = $this->seasonManager->resetSeason($this->rankingManager);
				foreach($summary["rewards"] as $reward){
					foreach($reward["commands"] as $cmd){
						$formatted = str_replace(["{player}", "{division}"], [$reward["name"], $reward["division"]], $cmd);
						$this->server->dispatchCommand(new \pocketmine\console\ConsoleCommandSender($this->server, $this->server->getLanguage()), $formatted);
					}
				}
				$this->leaderboardService->invalidate();
				$this->messages->send($submitter, "admin.season-reset", ["season" => $summary["new_season"]]);
				$this->messages->sendRaw($submitter, "Players soft-reset: §f{$summary["players_reset"]}");
				$this->openSeasonAdminMenu($submitter);
			}
		);
		$player->sendForm($form);
	}

	// ---- Engine Config & Debug Menus ----

	public function openEngineConfigForm(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.reload") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$form = new CustomForm(self::MARKER_SETTINGS . "§fENGINE CONFIG", function(Player $submitter, array $values) : void{
			$setInt = fn(string $k, string $path, int $min = 0) => is_numeric($values[$k] ?? null) ? $this->configManager->setConfigValue($path, max($min, (int) $values[$k])) : null;
			$setFloat = fn(string $k, string $path, float $min = 0.0) => is_numeric($values[$k] ?? null) ? $this->configManager->setConfigValue($path, max($min, (float) $values[$k])) : null;

			$setInt("mm_init", "matchmaking.initial-elo-range", 10);
			$setInt("mm_step", "matchmaking.range-expansion-step", 10);
			$setInt("mm_int", "matchmaking.range-expansion-interval-seconds", 1);
			$setInt("mm_max", "matchmaking.max-elo-range", 50);
			$this->configManager->setConfigValue("matchmaking.unranked-wait-ignore-elo", (bool) ($values["mm_unr"] ?? true));

			$setInt("duel_cd", "duel.countdown-seconds", 1);
			$setInt("duel_end", "duel.ending-duration-seconds", 1);
			$setInt("duel_req", "duel.request-expire-seconds", 5);
			$setInt("duel_rem", "duel.rematch-expire-seconds", 5);
			$setInt("duel_rc", "duel.reconnect-grace-seconds", 0);

			$setInt("ffa_tag", "ffa.combat-tag-seconds", 0);
			$setInt("ffa_sp", "ffa.spawn-protection-seconds", 0);
			$setFloat("ffa_heal", "ffa.kill-heal-amount", 0.0);
			$this->configManager->setConfigValue("ffa.refill-kit-on-kill", (bool) ($values["ffa_refill"] ?? true));
			$this->configManager->setConfigValue("ffa.combat-log-death-penalty", (bool) ($values["ffa_log"] ?? true));
			$setInt("ffa_clean", "ffa.cleanup-interval-seconds", 5);

			$setInt("party_max", "party.max-size", 2);
			$this->configManager->setConfigValue("chat.format-enabled", (bool) ($values["chat_en"] ?? false));
			$this->configManager->setConfigValue("chat.format", (string) ($values["chat_fmt"] ?? "§8[§f{division}§8] §7{player}§8: §f{message}"));
			$this->configManager->setConfigValue("maintenance.message", (string) ($values["maint_msg"] ?? ""));

			$this->reloadAllSystems();
			$this->messages->sendRaw($submitter, "Saved and applied engine configuration.");
			$this->openAdminMenu($submitter);
		});
		$form->addInput("mm_init", "§fMatchmaking Initial ELO Range", "100", (string) $this->configManager->getInt("matchmaking.initial-elo-range", 100));
		$form->addInput("mm_step", "§fMatchmaking Range Expansion Step", "50", (string) $this->configManager->getInt("matchmaking.range-expansion-step", 50));
		$form->addInput("mm_int", "§fMatchmaking Expansion Interval (s)", "5", (string) $this->configManager->getInt("matchmaking.range-expansion-interval-seconds", 5));
		$form->addInput("mm_max", "§fMatchmaking Max ELO Range", "1000", (string) $this->configManager->getInt("matchmaking.max-elo-range", 1000));
		$form->addToggle("mm_unr", "§fUnranked Ignores ELO", $this->configManager->getBool("matchmaking.unranked-wait-ignore-elo", true));

		$form->addInput("duel_cd", "§fDuel Countdown (s)", "5", (string) $this->configManager->getInt("duel.countdown-seconds", 5));
		$form->addInput("duel_end", "§fDuel Summary Hold (s)", "4", (string) $this->configManager->getInt("duel.ending-duration-seconds", 4));
		$form->addInput("duel_req", "§fDuel Request Expire (s)", "45", (string) $this->configManager->getInt("duel.request-expire-seconds", 45));
		$form->addInput("duel_rem", "§fRematch Expire (s)", "30", (string) $this->configManager->getInt("duel.rematch-expire-seconds", 30));
		$form->addInput("duel_rc", "§fReconnect Grace (s)", "15", (string) $this->configManager->getInt("duel.reconnect-grace-seconds", 15));

		$form->addInput("ffa_tag", "§fFFA Combat Tag (s)", "15", (string) $this->configManager->getInt("ffa.combat-tag-seconds", 15));
		$form->addInput("ffa_sp", "§fFFA Spawn Protection (s)", "3", (string) $this->configManager->getInt("ffa.spawn-protection-seconds", 3));
		$form->addInput("ffa_heal", "§fFFA Kill Heal Amount (HP)", "20", (string) $this->configManager->getFloat("ffa.kill-heal-amount", 20.0));
		$form->addToggle("ffa_refill", "§fFFA Refill Kit On Kill", $this->configManager->getBool("ffa.refill-kit-on-kill", true));
		$form->addToggle("ffa_log", "§fFFA Combat-Log Penalty", $this->configManager->getBool("ffa.combat-log-death-penalty", true));
		$form->addInput("ffa_clean", "§fFFA Entity Cleanup Interval (s)", "30", (string) $this->configManager->getInt("ffa.cleanup-interval-seconds", 30));

		$form->addInput("party_max", "§fParty Max Size", "8", (string) $this->configManager->getInt("party.max-size", 8));
		$form->addToggle("chat_en", "§fCustom Monochrome Chat Format", $this->configManager->getBool("chat.format-enabled", false));
		$form->addInput("chat_fmt", "§fChat Format", "", $this->configManager->getString("chat.format", "§8[§f{division}§8] §7{player}§8: §f{message}"));
		$form->addInput("maint_msg", "§fMaintenance Message", "", $this->configManager->getString("maintenance.message", ""));
		$player->sendForm($form);
	}

	public function openDebugMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.debug") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$lines = [
			"§fHELIUM+ ENGINE STATUS",
			"",
			"§7Sessions: §f{$this->sessionManager->totalCount()} §7| Cached Data: §f{$this->dataRepository->getLoadedCount()}",
			"§7Queued: §f{$this->matchmakingManager->getTotalQueued()} §7| Active Matches: §f{$this->duelManager->getActiveMatchCount()}",
			"§7FFA Players: §f{$this->ffaManager->getTotalPlayersInFfa()} §7| Staff Active: §f{$this->staffService->getStaffCount()}",
			"§7Frozen Players: §f{$this->staffService->getFrozenCount()}",
			"§7Arenas: §f" . count($this->arenaManager->getAll()) . " §7(Reserved: §f{$this->arenaManager->getReservedCount()}§7)",
			"§7Kits: §f" . count($this->kitManager->getAll()) . " §7| Season: §f" . $this->seasonManager->getCurrentSeason(),
			"§7Maintenance: §f" . ($this->configManager->getBool("maintenance.enabled", false) ? "ON" : "OFF"),
			"§7Server TPS: §f" . number_format($this->server->getTicksPerSecond(), 2),
		];
		$form = new SimpleForm(self::MARKER_STATS . "§fDEBUG INFO", implode("\n", $lines), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === "refresh"){
				$this->openDebugMenu($submitter);
			}elseif($key === "back"){
				$this->openAdminMenu($submitter);
			}
		});
		$form->addButton("§fRefresh", "refresh", 0, self::iconPath("history"));
		$form->addButton("§fBack to Admin Menu", "back", 0, self::iconPath("back"));
		$player->sendForm($form);
	}

	// ---- Interactive Arena Editor Menus ----

	public function openArenaListMenu(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.arena") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$arenas = $this->arenaManager->getAll();
		$content = "§7Total arenas: §f" . count($arenas) . " §7| Reserved: §f" . $this->arenaManager->getReservedCount();

		$form = new SimpleForm(self::MARKER_LIST . "§fARENA MANAGER", $content, function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__create__"){
				$this->openCreateArenaForm($submitter);
				return;
			}
			if($key === "__back__"){
				$this->openAdminMenu($submitter);
				return;
			}
			$arena = $this->arenaManager->get($key);
			if($arena !== null){
				$this->openArenaEditMenu($submitter, $arena);
			}
		});

		$form->addButton("§fCreate New Arena §7- Add duel, FFA, sumo, or bridge", "__create__", 0, self::iconPath("settings"));
		foreach($arenas as $arena){
			$status = !$arena->enabled ? "Disabled" : ($arena->isReady() ? "Ready" : "Incomplete");
			if($this->arenaManager->isReserved($arena->id)){
				$status = "In Use";
			}
			$icon = match ($arena->type) {
				ArenaType::FFA => "ffa",
				ArenaType::SUMO => "sumo",
				ArenaType::BRIDGE => "bridge",
				default => "classic",
			};
			$form->addButton("§f{$arena->id} §7({$arena->type->value}) - {$status}", $arena->id, 0, self::iconPath($icon));
		}
		$form->addButton("§fBack to Admin Menu", "__back__", 0, self::iconPath("back"));

		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openCreateArenaForm(Player $player) : void{
		if(!$player->hasPermission("heliumplus.admin.arena") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$types = ["duel", "ffa", "sumo", "bridge"];
		$form = new CustomForm(self::MARKER_SETTINGS . "§fCREATE ARENA", function(Player $submitter, array $values) use ($types) : void{
			$id = strtolower(trim((string) ($values["id"] ?? "")));
			$id = preg_replace('/[^a-z0-9_\-]/', '', $id) ?? "";
			if($id === ""){
				$this->messages->sendRaw($submitter, "Arena ID must contain letters or numbers.");
				return;
			}
			if($this->arenaManager->get($id) !== null){
				$this->messages->sendRaw($submitter, "Arena §f{$id} §7already exists.");
				return;
			}
			$displayName = trim((string) ($values["display"] ?? ""));
			$typeIdx = (int) ($values["type"] ?? 0);
			$type = ArenaType::fromString($types[$typeIdx] ?? "duel");
			$arena = new Arena(
				id: $id,
				displayName: $displayName !== "" ? $displayName : $id,
				worldName: $submitter->getWorld()->getFolderName(),
				type: $type,
				resetStrategy: $type === ArenaType::SUMO ? ArenaResetStrategy::NONE : ArenaResetStrategy::TRACKED_BLOCKS,
				spawn1: PositionSerializer::serializeLocation($submitter->getLocation()),
				minY: round($submitter->getPosition()->y - 20.0, 1),
			);
			$this->arenaManager->saveArena($arena);
			$this->messages->sendRaw($submitter, "Created arena §f{$arena->id} §7({$type->value}) with Spawn 1 at your position.");
			$this->openArenaEditMenu($submitter, $arena);
		});

		$form->addInput("id", "§fArena ID (no spaces)", "e.g. arena1", "");
		$form->addInput("display", "§fDisplay Name", "e.g. Oasis", "");
		$form->addDropdown("type", "§fArena Type", ["Duel", "FFA", "Sumo", "Bridge"], 0);
		$player->sendForm($form);
	}

	public function openArenaEditMenu(Player $player, Arena $arena) : void{
		if(!$player->hasPermission("heliumplus.admin.arena") && !$player->hasPermission("heliumplus.admin")){
			$this->messages->send($player, "general.no-permission");
			return;
		}
		$status = !$arena->enabled ? "Disabled" : ($arena->isReady() ? "Ready" : "Incomplete");
		$s1 = $arena->spawn1 !== null ? "Set" : "Unset";
		$s2 = $arena->spawn2 !== null ? "Set" : "Unset";
		$sp = $arena->spectatorSpawn !== null ? "Set" : "Unset";
		$bd = $arena->bounds !== null ? "Set" : "Unset";
		$kitsLabel = $arena->type === ArenaType::FFA
			? ($arena->ffaKitId ?? "None")
			: (empty($arena->compatibleKits) ? "All compatible" : implode(", ", $arena->compatibleKits));

		$content = "§f{$arena->displayName} §7({$arena->id}) | Type: §f{$arena->type->value} §7| Status: §f{$status}"
			. "\n§7World: §f{$arena->worldName} §7| Min Y: §f{$arena->minY} §7| Kits: §f{$kitsLabel}"
			. "\n§7Spawn1: §f{$s1} §7| Spawn2: §f{$s2} §7| Spec: §f{$sp} §7| Bounds: §f{$bd}";

		$form = new SimpleForm(self::MARKER_LIST . "§fEDIT " . strtoupper($arena->id), $content, function(Player $submitter, int $idx, ?string $key) use ($arena) : void{
			if($key === null){
				return;
			}
			$uuid = strtolower($submitter->getUniqueId()->toString());
			$pos = $submitter->getPosition();
			$loc = $submitter->getLocation();
			switch($key){
				case "settings":
					$this->openArenaSettingsForm($submitter, $arena);
					return;
				case "kits":
					$this->openArenaKitsForm($submitter, $arena);
					return;
				case "spawn1":
					$arena->spawn1 = PositionSerializer::serializeLocation($loc);
					$arena->worldName = $loc->getWorld()->getFolderName();
					$this->arenaManager->saveArena($arena);
					$this->messages->sendRaw($submitter, "Set §fSpawn 1 §7and world (§f{$arena->worldName}§7) for §f{$arena->id}§7.");
					break;
				case "spawn2":
					$arena->spawn2 = PositionSerializer::serializeLocation($loc);
					$this->arenaManager->saveArena($arena);
					$this->messages->sendRaw($submitter, "Set §fSpawn 2 §7for §f{$arena->id}§7.");
					break;
				case "spectator":
					$arena->spectatorSpawn = PositionSerializer::serializeLocation($loc);
					$this->arenaManager->saveArena($arena);
					$this->messages->sendRaw($submitter, "Set §fSpectator Spawn §7for §f{$arena->id}§7.");
					break;
				case "pos1":
					$this->guiTempPos1[$uuid] = ["x" => $pos->x, "y" => $pos->y, "z" => $pos->z];
					$this->messages->sendRaw($submitter, "Saved §fBounds Pos 1§7. Move to opposite corner and click §fSet Bounds Pos 2§7.");
					break;
				case "pos2":
					if(!isset($this->guiTempPos1[$uuid])){
						$this->messages->sendRaw($submitter, "Set §fBounds Pos 1 §7first.");
					}else{
						$p1 = $this->guiTempPos1[$uuid];
						$arena->bounds = Arena::makeBox($p1["x"], $p1["y"], $p1["z"], $pos->x, $pos->y, $pos->z);
						unset($this->guiTempPos1[$uuid]);
						$this->arenaManager->saveArena($arena);
						$this->messages->sendRaw($submitter, "Saved §fBounds §7for §f{$arena->id}§7.");
					}
					break;
				case "goal1":
					if(isset($this->guiTempGoal1[$uuid])){
						$g1 = $this->guiTempGoal1[$uuid];
						$arena->goal1 = Arena::makeBox($g1["x"], $g1["y"], $g1["z"], $pos->x, $pos->y, $pos->z);
						unset($this->guiTempGoal1[$uuid]);
						$this->arenaManager->saveArena($arena);
						$this->messages->sendRaw($submitter, "Saved §fGoal 1 §7for §f{$arena->id}§7.");
					}else{
						$this->guiTempGoal1[$uuid] = ["x" => $pos->x, "y" => $pos->y, "z" => $pos->z];
						$this->messages->sendRaw($submitter, "Saved §fGoal 1 Corner 1§7. Stand at opposite corner and click §fGoal 1 §7again.");
					}
					break;
				case "goal2":
					if(isset($this->guiTempGoal2[$uuid])){
						$g2 = $this->guiTempGoal2[$uuid];
						$arena->goal2 = Arena::makeBox($g2["x"], $g2["y"], $g2["z"], $pos->x, $pos->y, $pos->z);
						unset($this->guiTempGoal2[$uuid]);
						$this->arenaManager->saveArena($arena);
						$this->messages->sendRaw($submitter, "Saved §fGoal 2 §7for §f{$arena->id}§7.");
					}else{
						$this->guiTempGoal2[$uuid] = ["x" => $pos->x, "y" => $pos->y, "z" => $pos->z];
						$this->messages->sendRaw($submitter, "Saved §fGoal 2 Corner 1§7. Stand at opposite corner and click §fGoal 2 §7again.");
					}
					break;
				case "tp":
					$wm = $this->server->getWorldManager();
					if(!$wm->isWorldLoaded($arena->worldName) && $wm->isWorldGenerated($arena->worldName)){
						$wm->loadWorld($arena->worldName);
					}
					$world = $wm->getWorldByName($arena->worldName);
					if($world !== null && $arena->spawn1 !== null){
						$submitter->teleport(new Location($arena->spawn1["x"], $arena->spawn1["y"], $arena->spawn1["z"], $world, $arena->spawn1["yaw"], $arena->spawn1["pitch"]));
						$this->messages->sendRaw($submitter, "Teleported to §f{$arena->id} §7Spawn 1.");
					}else{
						$this->messages->sendRaw($submitter, "Spawn 1 or world §f{$arena->worldName} §7is not available.");
					}
					return;
				case "delete":
					$this->openArenaDeleteConfirm($submitter, $arena);
					return;
				case "back":
					$this->openArenaListMenu($submitter);
					return;
			}
			$this->openArenaEditMenu($submitter, $arena);
		});

		$uuidKey = strtolower($player->getUniqueId()->toString());
		$g1Label = isset($this->guiTempGoal1[$uuidKey]) ? "Set Goal 1 Corner 2" : "Set Goal 1 Corner 1";
		$g2Label = isset($this->guiTempGoal2[$uuidKey]) ? "Set Goal 2 Corner 2" : "Set Goal 2 Corner 1";

		$form->addButton("§fEdit Properties §7- Name, type, min-Y, flags", "settings", 0, self::iconPath("settings"));
		$form->addButton("§fManage Kits §7- Assign FFA or duel kits", "kits", 0, self::iconPath("classic"));
		$form->addButton("§fSet Spawn 1 §7- Use current position", "spawn1", 0, self::iconPath("unranked"));
		if($arena->type !== ArenaType::FFA){
			$form->addButton("§fSet Spawn 2 §7- Use current position", "spawn2", 0, self::iconPath("unranked"));
		}
		$form->addButton("§fSet Spectator Spawn §7- Use current position", "spectator", 0, self::iconPath("spectate"));
		$form->addButton("§fSet Bounds Pos 1 §7- First corner here", "pos1", 0, self::iconPath("bridge"));
		$form->addButton("§fSet Bounds Pos 2 §7- Save bounds box here", "pos2", 0, self::iconPath("bridge"));
		if($arena->type === ArenaType::BRIDGE){
			$form->addButton("§f{$g1Label} §7- Blue goal", "goal1", 0, self::iconPath("bridge"));
			$form->addButton("§f{$g2Label} §7- Red goal", "goal2", 0, self::iconPath("bridge"));
		}
		$form->addButton("§fTeleport to Spawn 1 §7- Inspect arena", "tp", 0, self::iconPath("ranked"));
		$form->addButton("§fDelete Arena §7- Remove permanently", "delete", 0, self::iconPath("close"));
		$form->addButton("§fBack to Arenas", "back", 0, self::iconPath("back"));

		$this->soundUtil->playClick($player);
		$player->sendForm($form);
	}

	public function openArenaSettingsForm(Player $player, Arena $arena) : void{
		$types = ["duel", "ffa", "sumo", "bridge"];
		$typeLabels = ["Duel", "FFA", "Sumo", "Bridge"];
		$currentTypeIdx = array_search($arena->type->value, $types, true);
		if($currentTypeIdx === false){
			$currentTypeIdx = 0;
		}
		$kitIds = array_values($this->kitManager->getAllIds());
		$ffaOptions = array_merge(["(None)"], $kitIds);
		$currentFfaIdx = 0;
		if($arena->ffaKitId !== null){
			$found = array_search($arena->ffaKitId, $kitIds, true);
			if($found !== false){
				$currentFfaIdx = $found + 1;
			}
		}

		$form = new CustomForm(self::MARKER_SETTINGS . "§fARENA PROPERTIES", function(Player $submitter, array $values) use ($arena, $types, $kitIds) : void{
			$display = trim((string) ($values["display"] ?? $arena->displayName));
			if($display !== ""){
				$arena->displayName = $display;
			}
			$arena->type = ArenaType::fromString($types[(int) ($values["type"] ?? 0)] ?? $arena->type->value);
			$minYRaw = $values["min_y"] ?? (string) $arena->minY;
			if(is_numeric($minYRaw)){
				$arena->minY = (float) $minYRaw;
			}
			$arena->enabled = (bool) ($values["enabled"] ?? $arena->enabled);
			$arena->allowBlockPlace = (bool) ($values["block_place"] ?? $arena->allowBlockPlace);
			$arena->allowBlockBreak = (bool) ($values["block_break"] ?? $arena->allowBlockBreak);
			$arena->allowConcurrentMatches = (bool) ($values["concurrent"] ?? $arena->allowConcurrentMatches);
			$protRaw = $values["spawn_prot"] ?? (string) $arena->ffaSpawnProtectionSeconds;
			if(is_numeric($protRaw)){
				$arena->ffaSpawnProtectionSeconds = max(0, (int) $protRaw);
			}
			$ffaIdx = (int) ($values["ffa_kit"] ?? 0);
			$arena->ffaKitId = $ffaIdx > 0 ? ($kitIds[$ffaIdx - 1] ?? null) : null;
			$this->arenaManager->saveArena($arena);
			$this->messages->sendRaw($submitter, "Saved properties for arena §f{$arena->id}§7.");
			$this->openArenaEditMenu($submitter, $arena);
		});

		$form->addInput("display", "§fDisplay Name", "Arena display name", $arena->displayName);
		$form->addDropdown("type", "§fArena Type", $typeLabels, $currentTypeIdx);
		$form->addInput("min_y", "§fMin Y (Void Height)", "e.g. 40", (string) $arena->minY);
		$form->addToggle("enabled", "§fEnabled", $arena->enabled);
		$form->addToggle("block_place", "§fAllow Block Place (FFA)", $arena->allowBlockPlace);
		$form->addToggle("block_break", "§fAllow Block Break (FFA)", $arena->allowBlockBreak);
		$form->addToggle("concurrent", "§fAllow Concurrent Matches", $arena->allowConcurrentMatches);
		$form->addDropdown("ffa_kit", "§fFFA Kit", $ffaOptions, $currentFfaIdx);
		$form->addInput("spawn_prot", "§fFFA Spawn Protection (seconds)", "3", (string) $arena->ffaSpawnProtectionSeconds);

		$player->sendForm($form);
	}

	public function openArenaKitsForm(Player $player, Arena $arena) : void{
		$kits = $this->kitManager->getAll();
		if($arena->type === ArenaType::FFA){
			if(empty($kits)){
				$this->messages->sendRaw($player, "No kits are configured yet. Create a kit first.");
				return;
			}
			$ids = $this->kitManager->getAllIds();
			$labels = array_values(array_map(static fn(Kit $k) : string => $k->displayName, $kits));
			$default = $arena->ffaKitId !== null ? array_search($arena->ffaKitId, $ids, true) : 0;
			if($default === false){
				$default = 0;
			}
			$form = new CustomForm(self::MARKER_SETTINGS . "§fFFA KIT", function(Player $submitter, array $values) use ($arena, $ids) : void{
				$idx = (int) ($values["kit"] ?? 0);
				$arena->ffaKitId = $ids[$idx] ?? null;
				$this->arenaManager->saveArena($arena);
				$this->messages->sendRaw($submitter, "Set FFA kit for §f{$arena->id} §7to §f" . ($arena->ffaKitId ?? "none") . "§7.");
				$this->openArenaEditMenu($submitter, $arena);
			});
			$form->addDropdown("kit", "§fSelect FFA Kit", $labels, $default);
			$player->sendForm($form);
			return;
		}

		$form = new CustomForm(self::MARKER_SETTINGS . "§fARENA KITS", function(Player $submitter, array $values) use ($arena, $kits) : void{
			$selected = [];
			foreach($kits as $kit){
				if(!empty($values["kit_" . $kit->id])){
					$selected[] = $kit->id;
				}
			}
			$arena->compatibleKits = $selected;
			$this->arenaManager->saveArena($arena);
			$label = empty($selected) ? "All compatible kits" : implode(", ", $selected);
			$this->messages->sendRaw($submitter, "Updated kits for §f{$arena->id}§7: §f{$label}");
			$this->openArenaEditMenu($submitter, $arena);
		});
		$form->addLabel("§7Leave all OFF to allow every compatible kit.");
		foreach($kits as $kit){
			$form->addToggle("kit_" . $kit->id, "§f" . $kit->displayName, in_array($kit->id, $arena->compatibleKits, true));
		}
		$player->sendForm($form);
	}

	public function openArenaDeleteConfirm(Player $player, Arena $arena) : void{
		$form = new ModalForm(
			"Delete Arena?",
			"§7Are you sure you want to delete arena §f{$arena->id}§7?\n§7World files will NOT be deleted.",
			"Delete",
			"Cancel",
			function(Player $submitter, bool $confirmed) use ($arena) : void{
				if(!$confirmed){
					$this->openArenaEditMenu($submitter, $arena);
					return;
				}
				if($this->arenaManager->deleteArena($arena->id)){
					$this->messages->sendRaw($submitter, "Deleted arena §f{$arena->id}§7.");
				}else{
					$this->messages->sendRaw($submitter, "Could not delete §f{$arena->id} §7(currently reserved).");
				}
				$this->openArenaListMenu($submitter);
			}
		);
		$player->sendForm($form);
	}

	// ---- Staff Mode Management Menus ----

	public function openStaffMenu(Player $staff) : void{
		if(!$staff->hasPermission("heliumplus.command.staff") && !$staff->hasPermission("heliumplus.admin")){
			$this->messages->send($staff, "general.no-permission");
			return;
		}
		$vanish = $this->staffService->isVanished($staff->getUniqueId()->toString()) ? "ON" : "OFF";
		$content = "§7Online: §f" . count($this->server->getOnlinePlayers())
			. " §7| Staff: §f" . $this->staffService->getStaffCount()
			. " §7| Frozen: §f" . $this->staffService->getFrozenCount()
			. " §7| Matches: §f" . $this->duelManager->getActiveMatchCount()
			. " §7| Vanish: §f{$vanish}";

		$form = new SimpleForm(self::MARKER_LIST . "§fSTAFF MENU", $content, function(Player $submitter, int $idx, ?string $key) : void{
			match ($key) {
				"players" => $this->openStaffPlayersMenu($submitter),
				"frozen" => $this->openStaffFrozenMenu($submitter),
				"matches" => $this->openSpectateMenu($submitter),
				"arenas" => $this->openArenaListMenu($submitter),
				"vanish" => $this->staffService->toggleVanish($submitter),
				"exit" => $this->staffService->disableStaffMode($submitter),
				default => null,
			};
		});
		$form->addButton("§fOnline Players §7- Freeze, TP, bring, stats, kick", "players", 0, self::iconPath("party"));
		$form->addButton("§fFrozen Players §7- Currently frozen: " . $this->staffService->getFrozenCount(), "frozen", 0, self::iconPath("close"));
		$form->addButton("§fActive Matches §7- Spectate live duels", "matches", 0, self::iconPath("spectate"));
		if($staff->hasPermission("heliumplus.admin.arena") || $staff->hasPermission("heliumplus.admin")){
			$form->addButton("§fArena Manager §7- Create & edit arenas", "arenas", 0, self::iconPath("bridge"));
		}
		$form->addButton("§fToggle Vanish §7- Currently: {$vanish}", "vanish", 0, self::iconPath("spectate"));
		$form->addButton("§fExit Staff Mode §7- Return to lobby hotbar", "exit", 0, self::iconPath("back"));

		$this->soundUtil->playClick($staff);
		$staff->sendForm($form);
	}

	public function openStaffPlayersMenu(Player $staff) : void{
		$form = new SimpleForm(self::MARKER_LIST . "§fONLINE PLAYERS", "§7Select a player to manage.", function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			if($key === "__back__"){
				$this->openStaffMenu($submitter);
				return;
			}
			try{
				$target = $this->server->getPlayerByUUID(Uuid::fromString($key));
			}catch(\InvalidArgumentException){
				$target = null;
			}
			if($target !== null && $target->isOnline()){
				$this->openStaffPlayerActionsMenu($submitter, $target);
			}else{
				$this->messages->sendRaw($submitter, "That player is no longer online.");
			}
		});
		foreach($this->server->getOnlinePlayers() as $online){
			$uuid = $online->getUniqueId()->toString();
			$flags = [];
			if($this->staffService->isFrozen($uuid)){
				$flags[] = "FROZEN";
			}
			if($this->staffService->isInStaffMode($uuid)){
				$flags[] = "STAFF";
			}
			$ping = $online->getNetworkSession()->getPing() ?? 0;
			$state = $this->sessionManager->get($uuid)?->getState()->getDisplayName() ?? "Lobby";
			$tag = empty($flags) ? "" : " [" . implode(",", $flags) . "]";
			$form->addButton("§f{$online->getName()}{$tag} §7- {$state} ({$ping}ms)", $uuid, 0, self::iconPath("party"));
		}
		$form->addButton("§fBack to Staff Menu", "__back__", 0, self::iconPath("back"));
		$staff->sendForm($form);
	}

	public function openStaffPlayerActionsMenu(Player $staff, Player $target) : void{
		$targetUuid = $target->getUniqueId()->toString();
		$isFrozen = $this->staffService->isFrozen($targetUuid);
		$ping = $target->getNetworkSession()->getPing() ?? 0;
		$state = $this->sessionManager->get($targetUuid)?->getState()->getDisplayName() ?? "Lobby";
		$content = "§f{$target->getName()} §7| State: §f{$state} §7| Ping: §f{$ping}ms §7| Frozen: §f" . ($isFrozen ? "YES" : "NO");

		$form = new SimpleForm(self::MARKER_LIST . "§f" . strtoupper($target->getName()), $content, function(Player $submitter, int $idx, ?string $key) use ($target) : void{
			if($key === null){
				return;
			}
			if($key === "back"){
				$this->openStaffPlayersMenu($submitter);
				return;
			}
			if(!$target->isOnline()){
				$this->messages->sendRaw($submitter, "That player is no longer online.");
				return;
			}
			switch($key){
				case "freeze":
					$this->staffService->toggleFreeze($submitter, $target);
					break;
				case "tp":
					$submitter->teleport($target->getLocation());
					$this->messages->sendRaw($submitter, "Teleported to §f{$target->getName()}§7.");
					break;
				case "bring":
					$target->teleport($submitter->getLocation());
					$this->messages->sendRaw($submitter, "Brought §f{$target->getName()} §7to your location.");
					break;
				case "spectate":
					$match = $this->duelManager->getMatchOf($target->getUniqueId()->toString());
					if($match !== null){
						$this->spectatorService->startSpectating($submitter, $match, $this->duelManager);
					}else{
						$this->messages->sendRaw($submitter, "§f{$target->getName()} §7is not in an active duel.");
					}
					break;
				case "stats":
					$data = $this->dataRepository->getLoaded($target->getUniqueId()->toString());
					if($data !== null){
						$this->openStatsMenu($submitter, $data);
					}
					break;
				case "kick":
					$target->kick("Kicked by Helium+ staff.");
					$this->messages->sendRaw($submitter, "Kicked §f{$target->getName()}§7.");
					break;
			}
		});

		$form->addButton($isFrozen ? "§fUnfreeze Player" : "§fFreeze Player", "freeze", 0, self::iconPath("close"));
		$form->addButton("§fTeleport To Player", "tp", 0, self::iconPath("spectate"));
		$form->addButton("§fBring Player Here", "bring", 0, self::iconPath("party"));
		$form->addButton("§fSpectate Match", "spectate", 0, self::iconPath("unranked"));
		$form->addButton("§fView Statistics", "stats", 0, self::iconPath("stats"));
		$form->addButton("§fKick Player", "kick", 0, self::iconPath("close"));
		$form->addButton("§fBack to Players", "back", 0, self::iconPath("back"));

		$staff->sendForm($form);
	}

	public function openStaffFrozenMenu(Player $staff) : void{
		$frozenUuids = $this->staffService->getFrozenUuids();
		$form = new SimpleForm(self::MARKER_LIST . "§fFROZEN PLAYERS", "§7Total frozen: §f" . count($frozenUuids), function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null || $key === "__back__"){
				if($key === "__back__"){
					$this->openStaffMenu($submitter);
				}
				return;
			}
			try{
				$target = $this->server->getPlayerByUUID(Uuid::fromString($key));
			}catch(\InvalidArgumentException){
				$target = null;
			}
			if($target !== null && $target->isOnline()){
				$this->openStaffPlayerActionsMenu($submitter, $target);
			}
		});
		if(empty($frozenUuids)){
			$form->addButton("§fNo players are currently frozen", null, 0, self::iconPath("close"));
		}else{
			foreach($frozenUuids as $uuid){
				try{
					$p = $this->server->getPlayerByUUID(Uuid::fromString($uuid));
				}catch(\InvalidArgumentException){
					continue;
				}
				if($p !== null && $p->isOnline()){
					$by = $this->staffService->getFrozenBy($uuid) ?? "Staff";
					$form->addButton("§f{$p->getName()} §7- Frozen by {$by}", $uuid, 0, self::iconPath("close"));
				}
			}
		}
		$form->addButton("§fBack to Staff Menu", "__back__", 0, self::iconPath("back"));
		$staff->sendForm($form);
	}

	public function openStaffTeleportMenu(Player $staff) : void{
		$form = new SimpleForm(self::MARKER_LIST . "§fPLAYER TELEPORT", "§7Select a player to teleport to.", function(Player $submitter, int $idx, ?string $key) : void{
			if($key === null){
				return;
			}
			try{
				$target = $this->server->getPlayerByUUID(Uuid::fromString($key));
			}catch(\InvalidArgumentException){
				$target = null;
			}
			if($target !== null && $target->isOnline()){
				$submitter->teleport($target->getLocation());
				$this->messages->sendRaw($submitter, "Teleported to §f{$target->getName()}§7.");
			}
		});
		foreach($this->server->getOnlinePlayers() as $online){
			if($online->getUniqueId()->equals($staff->getUniqueId())){
				continue;
			}
			$state = $this->sessionManager->get($online->getUniqueId()->toString())?->getState()->getDisplayName() ?? "Lobby";
			$form->addButton("§f{$online->getName()} §7- {$state}", $online->getUniqueId()->toString(), 0, self::iconPath("spectate"));
		}
		$staff->sendForm($form);
	}
}
