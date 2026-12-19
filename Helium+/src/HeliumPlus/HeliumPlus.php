<?php
declare(strict_types=1);

namespace HeliumPlus;

use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\ArenaSetupWizard;
use HeliumPlus\combat\CombatEngine;
use HeliumPlus\combat\CombatTracker;
use HeliumPlus\combat\FishingHook;
use HeliumPlus\command\AcceptCommand;
use HeliumPlus\command\BlockCommand;
use HeliumPlus\command\DenyCommand;
use HeliumPlus\command\DuelCommand;
use HeliumPlus\command\EloCommand;
use HeliumPlus\command\FfaCommand;
use HeliumPlus\command\FreezeCommand;
use HeliumPlus\command\HeliumAdminCommand;
use HeliumPlus\command\LeaderboardCommand;
use HeliumPlus\command\LeaveCommand;
use HeliumPlus\command\MsgCommand;
use HeliumPlus\command\PartyCommand;
use HeliumPlus\command\PingCommand;
use HeliumPlus\command\QueueCommand;
use HeliumPlus\command\ReplyCommand;
use HeliumPlus\command\RematchCommand;
use HeliumPlus\command\SettingsCommand;
use HeliumPlus\command\SpawnCommand;
use HeliumPlus\command\SpectateCommand;
use HeliumPlus\command\StaffCommand;
use HeliumPlus\command\StatsCommand;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\kit\KitManager;
use HeliumPlus\listener\CombatListener;
use HeliumPlus\listener\LobbyInteractListener;
use HeliumPlus\listener\MatchListener;
use HeliumPlus\listener\PlayerSessionListener;
use HeliumPlus\listener\StaffListener;
use HeliumPlus\listener\WorldProtectionListener;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\party\PartyManager;
use HeliumPlus\player\LobbyItemService;
use HeliumPlus\player\LobbyService;
use HeliumPlus\player\PrivateMessageService;
use HeliumPlus\ranking\LeaderboardService;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\ranking\SeasonManager;
use HeliumPlus\scoreboard\ScoreboardService;
use HeliumPlus\session\SessionManager;
use HeliumPlus\spectator\SpectatorHotbar;
use HeliumPlus\spectator\SpectatorService;
use HeliumPlus\staff\StaffHotbar;
use HeliumPlus\staff\StaffService;
use HeliumPlus\task\EngineTickTask;
use HeliumPlus\util\SoundUtil;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\plugin\PluginBase;
use pocketmine\world\World;

/**
 * Helium+ PvP Engine — Main Plugin Composition Root.
 * Uses strict dependency injection without global singletons.
 */
final class HeliumPlus extends PluginBase{
	private ?ConfigManager $configManager = null;
	private ?PlayerDataRepository $dataRepository = null;
	private ?DuelManager $duelManager = null;
	private ?FfaManager $ffaManager = null;
	private ?MatchmakingManager $matchmakingManager = null;
	private ?ArenaManager $arenaManager = null;
	private ?StaffService $staffService = null;

	protected function onEnable() : void{
		$resourceNames = [
			"config.yml",
			"messages.yml",
			"kits.yml",
			"arenas.yml",
			"scoreboard.yml",
			"ranks.yml",
			"settings.yml",
		];
		$resourcePaths = [];
		foreach($resourceNames as $name){
			$this->saveResource($name, false);
			$resourcePaths[$name] = $this->getResourcePath($name);
		}

		$server = $this->getServer();
		$this->configManager = new ConfigManager($this->getDataFolder(), $resourcePaths);
		$messages = new MessageService($this->configManager);

		// Register lightweight FishingHook projectile for Classic & BuildUHC rod PvP.
		EntityFactory::getInstance()->register(
			FishingHook::class,
			static function(World $world, CompoundTag $nbt) : FishingHook{
				return new FishingHook(EntityDataHelper::parseLocation($nbt, $world), null, $nbt);
			},
			["HeliumFishingHook", "helium:fishing_hook"]
		);

		$rankingManager = new RankingManager($this->configManager);
		$defaultSettings = is_array($this->configManager->getSettings()["defaults"] ?? null)
			? $this->configManager->getSettings()["defaults"]
			: [];
		$playersDir = $this->getDataFolder() . DIRECTORY_SEPARATOR . $this->configManager->getString("storage.players-folder", "players");
		$this->dataRepository = new PlayerDataRepository(
			playersDir: $playersDir,
			startingElo: $rankingManager->getStartingElo(),
			currentSeason: max(1, (int) (($this->configManager->getRanks()["season"]["current"] ?? 1))),
			defaultSettings: $defaultSettings,
			logger: fn(string $msg) => $this->getLogger()->warning($msg),
		);

		$seasonManager = new SeasonManager($this->configManager, $this->dataRepository, $rankingManager->getStartingElo());
		$leaderboardService = new LeaderboardService(
			$this->dataRepository,
			$rankingManager->getStartingElo(),
			$this->configManager->getInt("leaderboard.cache-seconds", 30)
		);

		$sessionManager = new SessionManager();
		$soundUtil = new SoundUtil($this->dataRepository);

		$combatTracker = new CombatTracker(
			$this->configManager->getInt("combat.cps-window-ms", 1000),
			$this->configManager->getInt("combat.combo-reset-ms", 3500)
		);
		$combatEngine = new CombatEngine($combatTracker, $this->configManager->getFloat("combat.max-reasonable-reach", 6.0));

		$kitManager = new KitManager($this->configManager);
		$this->arenaManager = new ArenaManager(
			$this->configManager,
			static function(string $worldName) use ($server) : bool{
				$wm = $server->getWorldManager();
				if($wm->isWorldLoaded($worldName)){
					return true;
				}
				if($wm->isWorldGenerated($worldName)){
					return $wm->loadWorld($worldName);
				}
				return false;
			}
		);
		$setupWizard = new ArenaSetupWizard();

		$lobbyItemService = new LobbyItemService();
		$lobbyService = new LobbyService($server, $this->configManager, $sessionManager, $this->dataRepository, $lobbyItemService, $soundUtil);
		$spectatorHotbar = new SpectatorHotbar();
		$spectatorService = new SpectatorService($server, $sessionManager, $lobbyService, $messages, $spectatorHotbar);

		$this->matchmakingManager = new MatchmakingManager(
			$sessionManager,
			$this->configManager->getInt("matchmaking.initial-elo-range", 100),
			$this->configManager->getInt("matchmaking.range-expansion-step", 50),
			$this->configManager->getInt("matchmaking.range-expansion-interval-seconds", 5),
			$this->configManager->getInt("matchmaking.max-elo-range", 1000),
			$this->configManager->getBool("matchmaking.unranked-wait-ignore-elo", true),
		);

		$this->duelManager = new DuelManager(
			$server,
			$this->configManager,
			$messages,
			$sessionManager,
			$this->arenaManager,
			$kitManager,
			$combatTracker,
			$this->dataRepository,
			$rankingManager,
			$leaderboardService,
			$lobbyService,
			$this->matchmakingManager,
			$spectatorService,
			$soundUtil,
		);

		$this->ffaManager = new FfaManager(
			$server,
			$this->configManager,
			$messages,
			$sessionManager,
			$this->arenaManager,
			$kitManager,
			$combatTracker,
			$this->dataRepository,
			$leaderboardService,
			$lobbyService,
			$soundUtil,
		);

		$partyManager = new PartyManager(
			$server,
			$sessionManager,
			$this->dataRepository,
			$messages,
			$this->configManager->getInt("party.max-size", 8),
			$this->configManager->getInt("party.invite-expire-seconds", 60),
		);

		$pmService = new PrivateMessageService($server, $sessionManager, $this->dataRepository, $messages);

		$scoreboardService = new ScoreboardService(
			$server,
			$this->configManager,
			$sessionManager,
			$this->dataRepository,
			$combatTracker,
			$this->matchmakingManager,
			$this->duelManager,
			$rankingManager,
			$kitManager,
		);

		$staffHotbar = new StaffHotbar();
		$this->staffService = new StaffService(
			$server,
			$messages,
			$sessionManager,
			$lobbyService,
			$this->matchmakingManager,
			$this->duelManager,
			$this->ffaManager,
			$spectatorService,
			$staffHotbar,
			$soundUtil,
		);
		$lobbyService->setStaffHooks(
			fn(string $uuid) : bool => $this->staffService->isVanished($uuid),
			fn(string $uuid) : bool => $this->staffService->isInStaffMode($uuid),
			function(\pocketmine\player\Player $p) : void{ $this->staffService->reapplyStaffState($p); },
		);

		$formFactory = new FormFactory(
			$server,
			$this->configManager,
			$messages,
			$sessionManager,
			$kitManager,
			$this->arenaManager,
			$this->matchmakingManager,
			$this->duelManager,
			$this->ffaManager,
			$partyManager,
			$this->dataRepository,
			$rankingManager,
			$seasonManager,
			$leaderboardService,
			$lobbyService,
			$spectatorService,
			$scoreboardService,
			$soundUtil,
			$this->staffService,
		);

		// Register event listeners.
		$pm = $server->getPluginManager();
		$pm->registerEvents(new PlayerSessionListener(
			$this->configManager,
			$sessionManager,
			$this->dataRepository,
			$seasonManager,
			$rankingManager,
			$lobbyService,
			$this->matchmakingManager,
			$this->duelManager,
			$this->ffaManager,
			$partyManager,
			$spectatorService,
			$scoreboardService,
			$combatTracker,
			$setupWizard,
		), $this);

		$pm->registerEvents(new LobbyInteractListener(
			$sessionManager,
			$lobbyItemService,
			$spectatorHotbar,
			$spectatorService,
			$this->duelManager,
			$formFactory,
			$this->dataRepository,
		), $this);

		$pm->registerEvents(new CombatListener(
			$this->configManager,
			$messages,
			$sessionManager,
			$combatEngine,
			$combatTracker,
			$this->duelManager,
			$this->ffaManager,
			$this->arenaManager,
			$kitManager,
			$lobbyService,
			$soundUtil,
		), $this);

		$pm->registerEvents(new WorldProtectionListener(
			$this->configManager,
			$sessionManager,
			$this->duelManager,
			$this->ffaManager,
			$this->arenaManager,
			$kitManager,
			$lobbyItemService,
			$spectatorHotbar,
		), $this);

		$pm->registerEvents(new MatchListener(
			$this->configManager,
			$sessionManager,
			$lobbyService,
			$this->duelManager,
			$this->ffaManager,
			$this->arenaManager,
			$combatTracker,
		), $this);

		$pm->registerEvents(new StaffListener(
			$this->staffService,
			$staffHotbar,
			$formFactory,
		), $this);

		// Register all commands.
		$commandMap = $server->getCommandMap();
		$commands = [
			new SpawnCommand($messages, $sessionManager, $lobbyService, $this->matchmakingManager, $this->duelManager, $this->ffaManager, $spectatorService),
			new DuelCommand($messages, $server, $kitManager, $this->duelManager, $formFactory),
			new AcceptCommand($messages, $this->duelManager),
			new DenyCommand($messages, $this->duelManager),
			new QueueCommand($messages, $formFactory),
			new LeaveCommand($messages, $sessionManager, $this->matchmakingManager, $this->duelManager, $this->ffaManager, $spectatorService),
			new FfaCommand($messages, $this->arenaManager, $this->ffaManager, $formFactory),
			new StatsCommand($messages, $server, $this->dataRepository, $formFactory),
			new SettingsCommand($messages, $formFactory),
			new LeaderboardCommand($messages, $this->configManager, $leaderboardService, $formFactory),
			new SpectateCommand($messages, $server, $this->duelManager, $spectatorService, $formFactory),
			new RematchCommand($messages, $this->duelManager),
			new PartyCommand($messages, $server, $partyManager, $sessionManager, $kitManager, $this->duelManager, $formFactory),
			new MsgCommand($messages, $server, $pmService),
			new ReplyCommand($messages, $pmService),
			new PingCommand($messages, $server),
			new EloCommand($messages, $server, $this->dataRepository, $rankingManager, $seasonManager, $kitManager),
			new BlockCommand($messages, $server, $this->dataRepository),
			new StaffCommand($messages, $this->staffService),
			new FreezeCommand($messages, $server, $this->staffService),
			new HeliumAdminCommand(
				$messages,
				$server,
				$this->configManager,
				$this->arenaManager,
				$setupWizard,
				$kitManager,
				$lobbyService,
				$this->dataRepository,
				$rankingManager,
				$seasonManager,
				$leaderboardService,
				$this->matchmakingManager,
				$this->duelManager,
				$this->ffaManager,
				$sessionManager,
				$formFactory,
			),
		];
		$commandMap->registerAll("heliumplus", $commands);

		// Start single centralized tick task (5 ticks = 0.25s resolution for responsive timers and scoreboards).
		$interval = max(1, min(10, $this->configManager->getInt("matchmaking.tick-interval-ticks", 5)));
		$this->getScheduler()->scheduleRepeatingTask(new EngineTickTask(
			$server,
			$this->configManager,
			$messages,
			$sessionManager,
			$this->matchmakingManager,
			$this->duelManager,
			$this->ffaManager,
			$partyManager,
			$kitManager,
			$rankingManager,
			$combatTracker,
			$this->dataRepository,
			$scoreboardService,
		), $interval);

		$this->getLogger()->info("Helium+ v" . $this->getDescription()->getVersion() . " enabled (" . count($kitManager->getAll()) . " kits, " . count($this->arenaManager->getAll()) . " arenas, Season " . $seasonManager->getCurrentSeason() . ").");
	}

	protected function onDisable() : void{
		$this->staffService?->shutdownAll();
		$this->matchmakingManager?->clearAll();
		$this->duelManager?->shutdownAll();
		$this->ffaManager?->shutdownAll();
		$this->arenaManager?->releaseAll();
		$this->dataRepository?->saveAllForce();
		$this->getLogger()->info("Helium+ disabled cleanly. All player data saved and arenas restored.");
	}
}
