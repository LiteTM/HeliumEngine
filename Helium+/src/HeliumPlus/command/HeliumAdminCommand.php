<?php
declare(strict_types=1);

namespace HeliumPlus\command;

use HeliumPlus\arena\Arena;
use HeliumPlus\arena\ArenaManager;
use HeliumPlus\arena\ArenaSetupWizard;
use HeliumPlus\arena\ArenaType;
use HeliumPlus\combat\KnockbackProfile;
use HeliumPlus\config\ConfigManager;
use HeliumPlus\config\MessageService;
use HeliumPlus\data\PlayerDataRepository;
use HeliumPlus\duel\DuelManager;
use HeliumPlus\ffa\FfaManager;
use HeliumPlus\form\FormFactory;
use HeliumPlus\kit\Kit;
use HeliumPlus\kit\KitManager;
use HeliumPlus\matchmaking\MatchmakingManager;
use HeliumPlus\player\LobbyService;
use HeliumPlus\ranking\LeaderboardService;
use HeliumPlus\ranking\RankingManager;
use HeliumPlus\ranking\SeasonManager;
use HeliumPlus\session\SessionManager;
use HeliumPlus\util\PositionSerializer;
use pocketmine\command\CommandSender;
use pocketmine\console\ConsoleCommandSender;
use pocketmine\player\Player;
use pocketmine\Server;
use function count;
use function in_array;
use function is_numeric;
use function str_replace;
use function strtolower;

final class HeliumAdminCommand extends BaseHeliumCommand{
	/** @var array<string, array{minX: float, minY: float, minZ: float}> temp pos1 selection per admin */
	private array $tempPos1 = [];
	/** @var array<string, array{minX: float, minY: float, minZ: float}> temp goal1 selection per admin */
	private array $tempGoal1 = [];
	/** @var array<string, array{minX: float, minY: float, minZ: float}> temp goal2 selection per admin */
	private array $tempGoal2 = [];

	public function __construct(
		MessageService $messages,
		private readonly Server $server,
		private readonly ConfigManager $configManager,
		private readonly ArenaManager $arenaManager,
		private readonly ArenaSetupWizard $wizard,
		private readonly KitManager $kitManager,
		private readonly LobbyService $lobbyService,
		private readonly PlayerDataRepository $dataRepository,
		private readonly RankingManager $rankingManager,
		private readonly SeasonManager $seasonManager,
		private readonly LeaderboardService $leaderboardService,
		private readonly MatchmakingManager $matchmakingManager,
		private readonly DuelManager $duelManager,
		private readonly FfaManager $ffaManager,
		private readonly SessionManager $sessionManager,
		private readonly FormFactory $formFactory,
	){
		parent::__construct("helium", "Helium+ administrative command", "/helium <arena|kit|ffa|lobby|player|elo|season|reload|debug|maintenance|ui|help>", "heliumplus.command.helium", $messages, ["hp", "heliumplus"]);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args) : bool{
		if(!$this->testPermission($sender)){
			return false;
		}
		if(empty($args)){
			if($sender instanceof Player){
				$this->formFactory->openAdminMenu($sender);
			}else{
				$this->sendHelp($sender);
			}
			return true;
		}

		$sub = strtolower($args[0]);
		if($sub === "ui"){
			if($sender instanceof Player){
				$this->formFactory->openAdminMenu($sender);
			}else{
				$this->sendHelp($sender);
			}
			return true;
		}
		if($sub === "help"){
			$this->sendHelp($sender);
			return true;
		}
		return match ($sub) {
			"arena" => $this->handleArena($sender, array_slice($args, 1)),
			"kit" => $this->handleKit($sender, array_slice($args, 1)),
			"ffa" => $this->handleFfa($sender, array_slice($args, 1)),
			"lobby" => $this->handleLobby($sender, array_slice($args, 1)),
			"player" => $this->handlePlayer($sender, array_slice($args, 1)),
			"elo" => $this->handleElo($sender, array_slice($args, 1)),
			"season" => $this->handleSeason($sender, array_slice($args, 1)),
			"reload" => $this->handleReload($sender),
			"debug" => $this->handleDebug($sender),
			"maintenance" => $this->handleMaintenance($sender, array_slice($args, 1)),
			default => $this->sendHelp($sender),
		};
	}

	private function checkPerm(CommandSender $sender, string $perm) : bool{
		if(!$sender->hasPermission($perm) && !$sender->hasPermission("heliumplus.admin")){
			$this->messages->send($sender, "general.no-permission");
			return false;
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleArena(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.arena")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openArenaListMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "list");
		if(($action === "menu" || $action === "gui" || $action === "ui") && $sender instanceof Player){
			$this->formFactory->openArenaListMenu($sender);
			return true;
		}
		if($action === "list"){
			$arenas = $this->arenaManager->getAll();
			$this->messages->sendRaw($sender, "§l§fARENAS §8(§f" . count($arenas) . "§8)");
			foreach($arenas as $arena){
				$status = $arena->isReady() ? "Ready" : "Incomplete";
				$reserved = $this->arenaManager->isReserved($arena->id) ? " [Reserved]" : "";
				$this->messages->sendRaw($sender, "§f{$arena->id} §8| §7{$arena->type->value} §8| §7World: §f{$arena->worldName} §8| §7{$status}{$reserved}", false);
			}
			return true;
		}

		if($action === "delete"){
			$id = $args[1] ?? "";
			if($id === "" || !$this->arenaManager->deleteArena($id)){
				$this->messages->sendRaw($sender, "Could not delete arena §f{$id}§7 (missing or currently reserved).");
				return true;
			}
			$this->messages->sendRaw($sender, "Deleted arena §f{$id}§7.");
			return true;
		}

		$player = $this->requirePlayer($sender);
		if($player === null){
			return true;
		}
		$uuid = strtolower($player->getUniqueId()->toString());

		if($action === "create"){
			$id = $args[1] ?? "";
			if($id === ""){
				$this->messages->sendRaw($player, "Usage: §f/helium arena create <id> [duel|ffa|sumo|bridge]");
				return true;
			}
			$type = ArenaType::fromString($args[2] ?? "duel");
			$this->wizard->start($uuid, $id, $player->getWorld()->getFolderName(), $type);
			$this->messages->send($player, "admin.wizard-started", ["arena" => $id]);
			return true;
		}

		if($action === "edit"){
			$id = $args[1] ?? "";
			$existing = $this->arenaManager->get($id);
			if($existing === null){
				$this->messages->send($player, "general.unknown-arena", ["arena" => $id]);
				return true;
			}
			$this->wizard->editExisting($uuid, $existing);
			$this->messages->send($player, "admin.wizard-started", ["arena" => $existing->id]);
			return true;
		}

		$draft = $this->wizard->get($uuid);
		if($draft === null){
			$this->messages->send($player, "admin.wizard-none");
			return true;
		}

		$pos = $player->getPosition();
		$loc = $player->getLocation();
		switch($action){
			case "spawn1":
				$draft->spawn1 = PositionSerializer::serializeLocation($loc);
				$draft->worldName = $loc->getWorld()->getFolderName();
				$this->messages->send($player, "admin.wizard-step", ["field" => "spawn1", "arena" => $draft->id]);
				break;
			case "spawn2":
				$draft->spawn2 = PositionSerializer::serializeLocation($loc);
				$this->messages->send($player, "admin.wizard-step", ["field" => "spawn2", "arena" => $draft->id]);
				break;
			case "spectator":
				$draft->spectatorSpawn = PositionSerializer::serializeLocation($loc);
				$this->messages->send($player, "admin.wizard-step", ["field" => "spectator", "arena" => $draft->id]);
				break;
			case "pos1":
				$this->tempPos1[$uuid] = ["minX" => $pos->x, "minY" => $pos->y, "minZ" => $pos->z];
				$this->messages->send($player, "admin.wizard-step", ["field" => "pos1", "arena" => $draft->id]);
				break;
			case "pos2":
				if(!isset($this->tempPos1[$uuid])){
					$this->messages->sendRaw($player, "Set §fpos1 §7first.");
					return true;
				}
				$p1 = $this->tempPos1[$uuid];
				$draft->bounds = Arena::makeBox($p1["minX"], $p1["minY"], $p1["minZ"], $pos->x, $pos->y, $pos->z);
				$this->messages->send($player, "admin.wizard-step", ["field" => "bounds", "arena" => $draft->id]);
				break;
			case "goal1":
				if(($args[1] ?? "") === "set" && isset($this->tempGoal1[$uuid])){
					$g1 = $this->tempGoal1[$uuid];
					$draft->goal1 = Arena::makeBox($g1["minX"], $g1["minY"], $g1["minZ"], $pos->x, $pos->y, $pos->z);
					$this->messages->send($player, "admin.wizard-step", ["field" => "goal1", "arena" => $draft->id]);
				}else{
					$this->tempGoal1[$uuid] = ["minX" => $pos->x, "minY" => $pos->y, "minZ" => $pos->z];
					$this->messages->sendRaw($player, "Saved §fgoal1 §7corner 1. Stand at opposite corner and run §f/helium arena goal1 set§7.");
				}
				break;
			case "goal2":
				if(($args[1] ?? "") === "set" && isset($this->tempGoal2[$uuid])){
					$g2 = $this->tempGoal2[$uuid];
					$draft->goal2 = Arena::makeBox($g2["minX"], $g2["minY"], $g2["minZ"], $pos->x, $pos->y, $pos->z);
					$this->messages->send($player, "admin.wizard-step", ["field" => "goal2", "arena" => $draft->id]);
				}else{
					$this->tempGoal2[$uuid] = ["minX" => $pos->x, "minY" => $pos->y, "minZ" => $pos->z];
					$this->messages->sendRaw($player, "Saved §fgoal2 §7corner 1. Stand at opposite corner and run §f/helium arena goal2 set§7.");
				}
				break;
			case "miny":
				$draft->minY = isset($args[1]) && is_numeric($args[1]) ? (float) $args[1] : $pos->y;
				$this->messages->send($player, "admin.wizard-step", ["field" => "min-y ({$draft->minY})", "arena" => $draft->id]);
				break;
			case "type":
				$draft->type = ArenaType::fromString($args[1] ?? "duel");
				$this->messages->send($player, "admin.wizard-step", ["field" => "type ({$draft->type->value})", "arena" => $draft->id]);
				break;
			case "kit":
				$kitId = strtolower($args[1] ?? "");
				if($kitId === "" || $this->kitManager->get($kitId) === null){
					$this->messages->send($player, "general.unknown-kit", ["kit" => $kitId]);
					return true;
				}
				if($draft->type === ArenaType::FFA){
					$draft->ffaKitId = $kitId;
				}elseif(!in_array($kitId, $draft->compatibleKits, true)){
					$draft->compatibleKits[] = $kitId;
				}
				$this->messages->send($player, "admin.wizard-step", ["field" => "kit ({$kitId})", "arena" => $draft->id]);
				break;
			case "blockplace":
				$draft->allowBlockPlace = strtolower($args[1] ?? "true") === "true";
				$this->messages->send($player, "admin.wizard-step", ["field" => "allow-block-place", "arena" => $draft->id]);
				break;
			case "blockbreak":
				$draft->allowBlockBreak = strtolower($args[1] ?? "true") === "true";
				$this->messages->send($player, "admin.wizard-step", ["field" => "allow-block-break", "arena" => $draft->id]);
				break;
			case "concurrent":
				$draft->allowConcurrentMatches = strtolower($args[1] ?? "false") === "true";
				$this->messages->send($player, "admin.wizard-step", ["field" => "allow-concurrent-matches", "arena" => $draft->id]);
				break;
			case "enable":
				$draft->enabled = true;
				$this->messages->send($player, "admin.wizard-step", ["field" => "enabled=true", "arena" => $draft->id]);
				break;
			case "disable":
				$draft->enabled = false;
				$this->messages->send($player, "admin.wizard-step", ["field" => "enabled=false", "arena" => $draft->id]);
				break;
			case "save":
				$this->arenaManager->saveArena($draft);
				$this->wizard->clear($uuid);
				unset($this->tempPos1[$uuid], $this->tempGoal1[$uuid], $this->tempGoal2[$uuid]);
				$this->messages->send($player, "admin.wizard-saved", ["arena" => $draft->id]);
				if(!$draft->isReady()){
					$this->messages->sendRaw($player, "Note: Arena §f{$draft->id} §7is saved but incomplete (check spawn1/spawn2 or ffa-kit).");
				}
				break;
			case "cancel":
				$this->wizard->clear($uuid);
				unset($this->tempPos1[$uuid], $this->tempGoal1[$uuid], $this->tempGoal2[$uuid]);
				$this->messages->send($player, "admin.wizard-cancelled");
				break;
			default:
				$this->messages->sendRaw($player, "Wizard fields: §fspawn1, spawn2, spectator, pos1, pos2, goal1, goal2, miny, type, kit, blockplace, blockbreak, concurrent, enable, disable, save, cancel");
				break;
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleKit(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.kit")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openKitListMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "list");
		if($action === "list"){
			$kits = $this->kitManager->getAll();
			$this->messages->sendRaw($sender, "§l§fKITS §8(§f" . count($kits) . "§8)");
			foreach($kits as $kit){
				$this->messages->sendRaw($sender, "§f{$kit->id} §8| §7{$kit->displayName} §8| §7Win: §f{$kit->winCondition->value} §8| §7KB: §f{$kit->knockback->horizontal}/{$kit->knockback->vertical}", false);
			}
			return true;
		}
		$kitId = strtolower($args[1] ?? "");
		if($kitId === ""){
			$this->messages->sendRaw($sender, "Usage: §f/helium kit <create|capture|ranked|ffa|duration|kb|cooldown|regen|hunger|boxinghits|bridgelimit> <kit> [value]");
			return true;
		}
		if($action === "create"){
			$player = $this->requirePlayer($sender);
			if($player === null){
				return true;
			}
			$kit = new Kit(id: $kitId, displayName: $args[2] ?? ucfirst($kitId));
			$this->kitManager->captureFromPlayer($player, $kit);
			$this->messages->sendRaw($player, "Created kit §f{$kit->id} §7from your inventory.");
			return true;
		}
		$kit = $this->kitManager->get($kitId);
		if($kit === null){
			$this->messages->send($sender, "general.unknown-kit", ["kit" => $kitId]);
			return true;
		}
		switch($action){
			case "capture":
				$player = $this->requirePlayer($sender);
				if($player === null){
					return true;
				}
				$this->kitManager->captureFromPlayer($player, $kit);
				$this->messages->sendRaw($player, "Updated items and armor for kit §f{$kit->id}§7.");
				break;
			case "ranked":
				$kit->rankedEnabled = strtolower($args[2] ?? "true") === "true";
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7ranked=" . ($kit->rankedEnabled ? "true" : "false"));
				break;
			case "ffa":
				$kit->ffaEnabled = strtolower($args[2] ?? "true") === "true";
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7ffa=" . ($kit->ffaEnabled ? "true" : "false"));
				break;
			case "duration":
				$kit->durationSeconds = max(30, (int) ($args[2] ?? 300));
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7duration=§f{$kit->durationSeconds}s");
				break;
			case "kb":
				$h = isset($args[2]) && is_numeric($args[2]) ? (float) $args[2] : $kit->knockback->horizontal;
				$v = isset($args[3]) && is_numeric($args[3]) ? (float) $args[3] : $kit->knockback->vertical;
				$cd = isset($args[4]) && is_numeric($args[4]) ? (int) $args[4] : $kit->knockback->attackCooldown;
				$kit->knockback = new KnockbackProfile($h, $v, $cd, $kit->knockback->damageMultiplier, $kit->knockback->projectileKnockback, $kit->knockback->potionSpeedMultiplier);
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Updated §f{$kit->id} §7KB=§f{$h}/{$v} §7cooldown=§f{$cd}");
				break;
			case "regen":
				$kit->naturalRegen = strtolower($args[2] ?? "true") === "true";
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7natural-regen=" . ($kit->naturalRegen ? "true" : "false"));
				break;
			case "hunger":
				$kit->hungerEnabled = strtolower($args[2] ?? "true") === "true";
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7hunger=" . ($kit->hungerEnabled ? "true" : "false"));
				break;
			case "boxinghits":
				$kit->boxingHits = max(1, (int) ($args[2] ?? 100));
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7boxing-hits=§f{$kit->boxingHits}");
				break;
			case "bridgelimit":
				$kit->bridgeScoreLimit = max(1, (int) ($args[2] ?? 5));
				$this->kitManager->saveKit($kit);
				$this->messages->sendRaw($sender, "Set §f{$kit->id} §7bridge-score-limit=§f{$kit->bridgeScoreLimit}");
				break;
			default:
				$this->messages->sendRaw($sender, "Unknown kit action: §f{$action}");
				break;
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleFfa(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.ffa")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openFfaAdminMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "list");
		if($action === "list"){
			foreach($this->ffaManager->getAvailableArenas() as $arena){
				$kitLabel = $arena->ffaKitId ?? "none";
				$this->messages->sendRaw($sender, "§f{$arena->id} §8| §7Kit: §f{$kitLabel} §8| §7Players: §f{$this->ffaManager->getPlayerCount($arena->id)}");
			}
			return true;
		}
		$arena = $this->arenaManager->get($args[1] ?? "");
		if($arena === null || $arena->type !== ArenaType::FFA){
			$this->messages->send($sender, "general.unknown-arena", ["arena" => $args[1] ?? ""]);
			return true;
		}
		if($action === "setkit"){
			$kit = $this->kitManager->get($args[2] ?? "");
			if($kit === null){
				$this->messages->send($sender, "general.unknown-kit", ["kit" => $args[2] ?? ""]);
				return true;
			}
			$arena->ffaKitId = $kit->id;
			$this->arenaManager->saveArena($arena);
			$this->messages->sendRaw($sender, "Set FFA arena §f{$arena->id} §7kit to §f{$kit->id}§7.");
		}elseif($action === "spawnprot"){
			$arena->ffaSpawnProtectionSeconds = max(0, (int) ($args[2] ?? 3));
			$this->arenaManager->saveArena($arena);
			$this->messages->sendRaw($sender, "Set FFA spawn protection for §f{$arena->id} §7to §f{$arena->ffaSpawnProtectionSeconds}s§7.");
		}elseif($action === "enable" || $action === "disable"){
			$arena->enabled = $action === "enable";
			$this->arenaManager->saveArena($arena);
			$this->messages->sendRaw($sender, "FFA arena §f{$arena->id} §7enabled=" . ($arena->enabled ? "true" : "false"));
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleLobby(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.lobby")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openLobbyAdminMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "setspawn");
		if($action === "setspawn"){
			$player = $this->requirePlayer($sender);
			if($player === null){
				return true;
			}
			$this->lobbyService->setLobbySpawn($player->getLocation());
			$this->messages->sendRaw($player, "Lobby spawn saved at your current location.");
		}elseif($action === "voidy" && isset($args[1]) && is_numeric($args[1])){
			$this->configManager->setConfigValue("lobby.void-y", (float) $args[1]);
			$this->messages->sendRaw($sender, "Lobby void-y set to §f{$args[1]}§7.");
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handlePlayer(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.player")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openPlayerAdminSearchMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "");
		$name = $args[1] ?? "";
		if($action === "" || $name === ""){
			$this->messages->sendRaw($sender, "Usage: §f/helium player <info|reset|save> <player>");
			return true;
		}
		$online = $this->server->getPlayerByPrefix($name);
		$data = $online !== null
			? $this->dataRepository->getLoaded($online->getUniqueId()->toString())
			: $this->dataRepository->loadOfflineByName($name);
		if($data === null){
			$this->messages->send($sender, "general.data-not-found", ["player" => $name]);
			return true;
		}
		if($action === "info"){
			$this->messages->sendRaw($sender, "§f{$data->name} §8(§7{$data->uuid}§8) §8| §7ELO: §f{$data->globalElo} §8| §7Matches: §f{$data->getTotalMatchesPlayed()} §8| §7FFA: §f{$data->ffaKills}K/{$data->ffaDeaths}D");
		}elseif($action === "reset"){
			$data->resetStats($this->rankingManager->getStartingElo());
			$this->dataRepository->save($data, true);
			$this->leaderboardService->invalidate();
			$this->messages->sendRaw($sender, "Reset statistics for §f{$data->name}§7.");
		}elseif($action === "save"){
			$this->dataRepository->save($data, true);
			$this->messages->sendRaw($sender, "Saved player file for §f{$data->name}§7.");
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleElo(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.elo")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openEloAdminForm($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "");
		$name = $args[1] ?? "";
		$kitId = strtolower($args[2] ?? "");
		$amount = $args[3] ?? null;
		if($action === "" || $name === "" || $kitId === ""){
			$this->messages->sendRaw($sender, "Usage: §f/helium elo <get|set|add> <player> <kit> [value]");
			return true;
		}
		$online = $this->server->getPlayerByPrefix($name);
		$data = $online !== null
			? $this->dataRepository->getLoaded($online->getUniqueId()->toString())
			: $this->dataRepository->loadOfflineByName($name);
		if($data === null){
			$this->messages->send($sender, "general.data-not-found", ["player" => $name]);
			return true;
		}
		$kitStats = $data->getKitStats($kitId, $this->rankingManager->getStartingElo());
		if($action === "get"){
			$this->messages->sendRaw($sender, "§f{$data->name} §7{$kitId} ELO: §f{$kitStats->elo}");
		}elseif($action === "set" && $amount !== null && is_numeric($amount)){
			$this->rankingManager->setPlayerElo($data, $kitId, (int) $amount, $this->kitManager->getAllIds());
			$this->dataRepository->save($data, true);
			$this->leaderboardService->invalidate();
			$this->messages->sendRaw($sender, "Set §f{$data->name} §7{$kitId} ELO to §f{$kitStats->elo}§7.");
		}elseif($action === "add" && $amount !== null && is_numeric($amount)){
			$this->rankingManager->setPlayerElo($data, $kitId, $kitStats->elo + (int) $amount, $this->kitManager->getAllIds());
			$this->dataRepository->save($data, true);
			$this->leaderboardService->invalidate();
			$this->messages->sendRaw($sender, "Updated §f{$data->name} §7{$kitId} ELO to §f{$kitStats->elo}§7.");
		}
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleSeason(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.season")){
			return true;
		}
		if(empty($args) && $sender instanceof Player){
			$this->formFactory->openSeasonAdminMenu($sender);
			return true;
		}
		$action = strtolower($args[0] ?? "info");
		if($action === "info"){
			$this->messages->sendRaw($sender, "Season §f{$this->seasonManager->getCurrentSeason()} §8| §7Started: §f{$this->seasonManager->getStartedAt()} §8| §7Soft reset ratio: §f{$this->seasonManager->getSoftResetRatio()}");
		}elseif($action === "reset"){
			$summary = $this->seasonManager->resetSeason($this->rankingManager);
			foreach($summary["rewards"] as $reward){
				foreach($reward["commands"] as $cmd){
					$formatted = str_replace(["{player}", "{division}"], [$reward["name"], $reward["division"]], $cmd);
					$this->server->dispatchCommand(new ConsoleCommandSender($this->server, $this->server->getLanguage()), $formatted);
				}
			}
			$this->leaderboardService->invalidate();
			$this->messages->send($sender, "admin.season-reset", ["season" => $summary["new_season"]]);
			$this->messages->sendRaw($sender, "Players soft-reset: §f{$summary["players_reset"]}");
		}
		return true;
	}

	private function handleReload(CommandSender $sender) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.reload")){
			return true;
		}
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
		$this->leaderboardService->invalidate();
		$this->messages->send($sender, "general.reloaded");
		return true;
	}

	private function handleDebug(CommandSender $sender) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.debug")){
			return true;
		}
		if($sender instanceof Player){
			$this->formFactory->openDebugMenu($sender);
			return true;
		}
		$this->messages->sendRaw($sender, "§l§fHELIUM+ DEBUG");
		$this->messages->sendRaw($sender, "§7Sessions: §f{$this->sessionManager->totalCount()} §8| §7Cached Data: §f{$this->dataRepository->getLoadedCount()}", false);
		$this->messages->sendRaw($sender, "§7Queued: §f{$this->matchmakingManager->getTotalQueued()} §8| §7Active Matches: §f{$this->duelManager->getActiveMatchCount()} §8| §7FFA Players: §f{$this->ffaManager->getTotalPlayersInFfa()}", false);
		$this->messages->sendRaw($sender, "§7Arenas: §f" . count($this->arenaManager->getAll()) . " §8(§7Reserved: §f{$this->arenaManager->getReservedCount()}§8) §8| §7Kits: §f" . count($this->kitManager->getAll()), false);
		$this->messages->sendRaw($sender, "§7Server TPS: §f" . number_format($this->server->getTicksPerSecond(), 2), false);
		return true;
	}

	/**
	 * @param list<string> $args
	 */
	private function handleMaintenance(CommandSender $sender, array $args) : bool{
		if(!$this->checkPerm($sender, "heliumplus.admin.maintenance")){
			return true;
		}
		$arg = strtolower($args[0] ?? "toggle");
		$current = $this->configManager->getBool("maintenance.enabled", false);
		$next = match ($arg) {
			"on", "true", "enable" => true,
			"off", "false", "disable" => false,
			default => !$current,
		};
		$this->configManager->setConfigValue("maintenance.enabled", $next);
		$this->messages->send($sender, "admin.maintenance-set", ["state" => $next ? "ON" : "OFF"]);
		return true;
	}

	private function sendHelp(CommandSender $sender) : bool{
		$this->messages->sendRaw($sender, "§l§fHELIUM+ ADMIN COMMANDS");
		$lines = [
			"§f/helium arena <create|edit|delete|list|spawn1|spawn2|spectator|pos1|pos2|goal1|goal2|miny|type|kit|save|cancel>",
			"§f/helium kit <list|create|capture|ranked|ffa|duration|kb|regen|hunger|boxinghits|bridgelimit>",
			"§f/helium ffa <list|setkit|spawnprot|enable|disable>",
			"§f/helium lobby <setspawn|voidy>",
			"§f/helium player <info|reset|save> <player>",
			"§f/helium elo <get|set|add> <player> <kit> [value]",
			"§f/helium season <info|reset>",
			"§f/helium reload §7| §fdebug §7| §fmaintenance [on|off] §7| §fui",
		];
		foreach($lines as $line){
			$sender->sendMessage($line);
		}
		return true;
	}
}
