# Helium+ PvP Engine

![Version](https://img.shields.io/badge/Helium%2B-v1.0.3-1c1c1c?style=flat-square&labelColor=101010)
![UI Pack](https://img.shields.io/badge/HeliumPlusUI-v1.0.4-1c1c1c?style=flat-square&labelColor=101010)
![Platform](https://img.shields.io/badge/PocketMine--MP-5.x-1c1c1c?style=flat-square&labelColor=101010)
![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-1c1c1c?style=flat-square&labelColor=101010)
![Dependencies](https://img.shields.io/badge/Dependencies-None-1c1c1c?style=flat-square&labelColor=101010)

A modular, event-driven competitive PvP engine for **PocketMine-MP 5** inspired by classic competitive arena networks, featuring an original monochromatic design, built-in Bedrock forms, flicker-free scoreboards, Staff Mode, YAML storage, and zero external plugin dependencies.

> Verified on **Axolotl-PM 5.51.2** (Minecraft Bedrock **v26.60**, protocol **2225**, **PHP 8.4.28**).

---

## Contents

- [Preview](#preview)
- [Features](#features)
- [Repository Layout](#repository-layout)
- [Requirements](#requirements)
- [Installation](#installation)
- [Lobby & Staff Hotbars](#lobby--staff-hotbars)
- [Game Modes](#game-modes)
- [In-Game Admin UI & Arena Setup](#in-game-admin-ui--arena-setup)
- [Ranked System & Seasons](#ranked-system--seasons)
- [Commands](#commands)
- [Permissions](#permissions)
- [Configuration Files](#configuration-files)
- [Testing & Verification](#testing--verification)
- [Troubleshooting](#troubleshooting)

---

## Preview

Screenshots captured in Minecraft Bedrock using the companion **HeliumPlusUI (`v1.0.4`)** monochrome JSON UI resource pack:

| Unranked Duels | Player Statistics |
| :---: | :---: |
| ![Unranked Duels 3-column voxel mode selector](r/duels.jpg) | ![Player statistics summary and navigation menu](r/statistics.jpg) |
| **Settings** | **Helium+ Admin Panel** |
| ![Monochrome player settings toggles](r/settings.jpg) | ![Form-driven Helium+ administration menu](r/admin.jpg) |

---

## Features

- **Competitive Duel Engine** — Ranked & unranked queues, direct duel requests, private matches, expanding ELO matchmaking ranges, rematch offers, reconnect grace periods, draw detection, match history, and an enforced state machine (`WAITING` → `STARTING` → `PLAYING` → `ENDING` → `CLEANUP` → `CLOSED`).
- **12 Preconfigured Game Modes** — Independent inventories, armor, effects, knockback profiles, attack cooldowns, damage multipliers, regeneration, hunger, block rules, and win conditions.
- **Dedicated Free For All (FFA)** — Separate engine supporting multiple independent arenas, instant respawn, kit refill/heal on kill, spawn protection, combat tagging, combat-log penalties, killstreaks, rewards, and periodic entity/block cleanup.
- **Ranked ELO & Seasons** — Per-kit and global competitive ratings, placement matches, 8 divisions (**Iron** through **Helium**), duplicate-award protection per match ID, seasonal soft resets, and reward commands.
- **Form-Driven Administration & Staff Mode** — Configure arenas, kits, FFA, lobby, players, ELO, seasons, maintenance mode, and engine settings entirely in-game via `/helium`, plus `/staff` and `/freeze` with moderation tools.
- **Combat Engine & Telemetry** — Per-kit horizontal/vertical knockback, projectile knockback, attack cooldowns, damage multipliers, splash potion velocity tuning, custom `FishingHook` projectile, and approximate server-side CPS, combo, reach, and accuracy tracking.
- **Flicker-Free Scoreboards** — State-specific sidebars (**Lobby**, **Queue**, **Duel**, **Boxing**, **Bridge**, **FFA**, **Spectating**) using diff-only `SetScorePacket` updates and duplicate-line deduplication.
- **Social & Spectator Systems** — Parties (duels & FFA), player blocking, private messaging (`/msg`, `/reply`), invisible match spectating with teleport controls, and 12 persistent player preferences.
- **Safe YAML Persistence** — Per-player UUID files under `plugin_data/HeliumPlus/players/` with atomic writes, autosaving, data migration (`v1` → `v2`), name-change tracking, and corrupt-file backup/recovery.
- **Monochromatic Branding** — Consistent `§f` / `§7` / `§8` / `§0` palette (`§8[§l§fHelium§7+§r§8] §7`) across chat, items, forms, scoreboards, and leaderboards.

---

## Repository Layout

```text
HeliumRepo/
├── HeliumPlus.phar          # Prebuilt plugin PHAR (v1.0.3)
├── HeliumPlus/              # Full plugin source, resources, docs & tests
│   ├── plugin.yml
│   ├── composer.json
│   ├── README.md
│   ├── Release.md
│   ├── resources/           # Default YAML configs (7 files)
│   ├── src/HeliumPlus/      # Modular PHP source (89 files total w/ tests)
│   └── tests/               # pmmp_lint.php & run_tests.php
├── r/                       # Optimized UI preview screenshots (850px wide)
│   ├── duels.jpg
│   ├── statistics.jpg
│   ├── settings.jpg
│   └── admin.jpg
└── README.md
```

---

## Requirements

- **PocketMine-MP 5.x** (API `5.0.0`, tested on **Axolotl-PM 5.51.2**)
- **PHP >= 8.1** (tested on **PHP 8.4.28**)
- PHP extensions: `Core`, `yaml` (bundled with standard PocketMine-MP builds)
- No required external plugins

---

## Installation

### Plugin

1. Stop your PocketMine-MP server.
2. Copy `HeliumPlus.phar` into `plugins/`.
   - When using `DevTools.phar`, install **either** `HeliumPlus.phar` **or** the `HeliumPlus/` folder — never both at the same time.
3. Start the server once to generate `plugin_data/HeliumPlus/` (all 7 YAML files and `players/`).
4. Join as an operator and run `/helium` to configure your lobby spawn, arenas, FFA rules, and kits in-game.

### Companion Resource Pack (Optional)

To serve the custom monochromatic JSON UI shown in the screenshots above:

1. Place `HeliumPlusUI-v1.0.4.zip` inside `resource_packs/`.
2. Add it to `resource_packs/resource_packs.yml`:

```yaml
force_resources: true
resource_stack:
  - HeliumPlusUI-v1.0.4.zip
```

3. Restart the server and reconnect so Bedrock clients download the pack automatically.

Unmarked server forms from other plugins continue to use the standard vanilla Minecraft UI.

---

## Lobby & Staff Hotbars

All special items are matched by internal NBT tags rather than custom display names and work across mobile and desktop clients.

### Lobby Hotbar

| Slot | Item | Display Name | Action |
| :---: | :--- | :--- | :--- |
| `0` | Iron Sword | `§l§fUnranked Duels` | Open unranked queue selector |
| `1` | Golden Sword | `§l§fRanked Duels` | Open ranked queue selector |
| `4` | Diamond Sword | `§l§fFree For All` | Open active FFA arena selector |
| `7` | Paper | `§l§fStatistics` | Open player profile, kit stats, history & leaderboards |
| `8` | **Sugar Cane** | `§l§fSettings` | Open 12 persistent personal preference toggles |

### Staff Mode Hotbar (`/staff`)

| Slot | Item | Display Name | Action |
| :---: | :--- | :--- | :--- |
| `0` | Stick | `§fFreeze Stick` | Hit or interact with a player to freeze/unfreeze |
| `4` | Chest | `§fStaff Menu` | Open online players, frozen list, matches, arenas & vanish controls |
| `7` | Paper | `§fVanish: ON / OFF` | Toggle visibility to non-staff players |
| `8` | Compass | `§fPlayer Teleport` | Teleport directly to any online player |

Vanish and Staff Mode state are preserved across player visibility toggles, joins, `/spawn`, void rescue, and spectating.

---

## Game Modes

All 12 modes are preconfigured in `resources/kits.yml`:

| Kit ID | Name | Win Condition | Key Mechanics |
| :--- | :--- | :--- | :--- |
| `nodebuff` | NoDebuff | Elimination | Diamond PvP, Speed II, Fire Resistance, pearls, splash healing |
| `debuff` | Debuff | Elimination | NoDebuff loadout plus Poison and Slowness splash potions |
| `builduhc` | BuildUHC | Elimination | Blocks, water/lava buckets, rod, bow, golden apples, regen disabled |
| `gapple` | Gapple | Elimination | Protection IV, Sharpness V, 64 enchanted golden apples |
| `combo` | Combo | Elimination | Reduced attack cooldown (`3` ticks) and tuned vertical knockback |
| `boxing` | Boxing | `boxing_hits` | First to `100` clean hits wins (`0.0` damage multiplier) |
| `sumo` | Sumo | `sumo_out` | Knockback-focused ring/void elimination |
| `classic` | Classic | Elimination | Iron armor, sword, bow, and custom `FishingHook` rod |
| `archer` | Archer | Elimination | Power II / Infinity bow with tuned projectile knockback |
| `soup` | Soup | Elimination | Instant-healing mushroom stew (`7.0` HP) converting to bowls |
| `axe` | Axe | Elimination | Diamond axe, golden apples, heavier damage & knockback |
| `bridge` | Bridge | `bridge_score` | Team-colored leather armor/clay, goal scoring (default limit `5`) & respawn |

---

## In-Game Admin UI & Arena Setup

Running `/helium` as a player opens the full form-based administration hub covering:

- **Arena Manager** — Create, edit, teleport to, delete, set spawns/spectator point/bounds/goals, toggle flags, and assign kits or FFA kits.
- **Kit Manager** — Create kits from your inventory, capture items/armor, edit rules, knockback, cooldowns, damage, and allowed blocks/arenas.
- **FFA Manager** — Configure FFA arenas and global combat-tag, spawn-protection, refill, heal, and cleanup settings.
- **Lobby Settings** — Save spawn & rotation, void Y, protections, and double jump parameters.
- **Player Data & ELO Manager** — Online/offline lookup, stat inspection, manual save, reset, and ELO adjustments.
- **Season & Ranked** — Edit starting/min/max ELO, K-factors, placement count, global rating mode, and trigger season soft resets.
- **Engine Config, Debug Info, Maintenance & Reload** — Live tuning, TPS/session counts, maintenance toggle, and YAML reload.

<details>
<summary><strong>CLI Arena Setup Wizard (Console / Chat Alternative)</strong></summary>

World files are **never deleted or overwritten** during cleanup; destructible arenas restore only modified blocks via `BlockChangeTracker`.

**Standard Duel Arena:**
```text
/helium arena create oasis duel
/helium arena spawn1
/helium arena spawn2
/helium arena spectator
/helium arena pos1
/helium arena pos2
/helium arena miny 40
/helium arena save
```

**Sumo Arena:**
```text
/helium arena create sumo1 sumo
/helium arena spawn1
/helium arena spawn2
/helium arena pos1
/helium arena pos2
/helium arena miny 60
/helium arena save
```

**Bridge Arena:**
```text
/helium arena create bridge1 bridge
/helium arena spawn1          # Blue team spawn
/helium arena spawn2          # Red team spawn
/helium arena goal1           # Blue goal corner 1
/helium arena goal1 set       # Blue goal corner 2
/helium arena goal2           # Red goal corner 1
/helium arena goal2 set       # Red goal corner 2
/helium arena pos1
/helium arena pos2
/helium arena miny 45
/helium arena save
```

**FFA Arena:**
```text
/helium arena create nodebuff_ffa ffa
/helium arena spawn1
/helium arena pos1
/helium arena pos2
/helium arena miny 40
/helium arena kit nodebuff
/helium arena save
```

For BuildUHC FFA, also enable building before saving: `/helium arena blockplace true` and `/helium arena blockbreak true`.

</details>

---

## Ranked System & Seasons

Default configuration in `ranks.yml`:

- **Starting ELO:** `1000` (clamped `100`–`3500`)
- **K-Factors:** `32` default, `48` placement (first `5` matches), `20` high-ELO (`>= 1800`)
- **Global ELO Modes:** `average_played`, `average_all`, or `peak_weighted`
- **Default Divisions:** `Iron` · `Bronze` · `Silver` · `Gold` · `Platinum` · `Diamond` · `Master` · `Helium`
- **Integrity:** Match-ID deduplication prevents double ELO awards if a match terminates through multiple events; ranked and unranked stats remain separated.
- **Seasons:** Soft-reset all players toward starting ELO (default ratio `0.5`) and execute configured reward commands via `/helium` → **Season & Ranked** or `/helium season reset`.

---

## Commands

| Command | Aliases | Description | Permission |
| :--- | :--- | :--- | :--- |
| `/spawn` | `/hub`, `/lobby` | Return to lobby spawn | `heliumplus.command.spawn` |
| `/duel <player> [kit]` | — | Open kit picker or send duel request | `heliumplus.command.duel` |
| `/accept [player]` | — | Accept incoming duel request | `heliumplus.command.accept` |
| `/deny [player]` | — | Deny incoming duel request | `heliumplus.command.deny` |
| `/queue [kit] [ranked\|unranked]` | `/q` | Join matchmaking queue or open selector | `heliumplus.command.queue` |
| `/leave` | `/quit`, `/unqueue` | Leave queue, FFA, duel, or spectate | `heliumplus.command.leave` |
| `/ffa [arena\|leave]` | — | Open FFA selector, join arena, or leave | `heliumplus.command.ffa` |
| `/stats [player]` | `/profile` | Open player statistics menu | `heliumplus.command.stats` |
| `/settings` | `/prefs` | Open personal settings (12 toggles) | `heliumplus.command.settings` |
| `/leaderboard [category]` | `/lb`, `/top` | View server leaderboards | `heliumplus.command.leaderboard` |
| `/spectate [player]` | `/spec` | Spectate active duel matches | `heliumplus.command.spectate` |
| `/rematch` | — | Request a rematch with last opponent | `heliumplus.command.rematch` |
| `/party [subcommand]` | `/p` | Party management, duels & FFA | `heliumplus.command.party` |
| `/msg <player> <message>` | `/tell`, `/w`, `/whisper` | Send a private message | `heliumplus.command.msg` |
| `/reply <message>` | `/r` | Reply to last private message | `heliumplus.command.reply` |
| `/ping [player]` | — | Check player latency | `heliumplus.command.ping` |
| `/elo [player] [kit]` | `/rank`, `/rating` | View global or per-kit ELO & division | `heliumplus.command.elo` |
| `/block <player>` | `/ignore` | Block/unblock invites & messages | `heliumplus.command.block` |
| `/staff` | `/staffmode`, `/mod` | Toggle Staff Mode | `heliumplus.command.staff` |
| `/freeze <player>` | `/ss` | Freeze or unfreeze a player | `heliumplus.staff.freeze` |
| `/helium [subcommand]` | `/hp`, `/heliumplus` | Open admin UI or run admin CLI | `heliumplus.command.helium` |

---

## Permissions

`plugin.yml` defines flat PMMP 5 permission nodes (all admin nodes default to `op`). In code, holding `heliumplus.admin` grants access alongside each granular node:

- `heliumplus.admin` — Full administrative access
- `heliumplus.admin.arena` · `heliumplus.admin.kit` · `heliumplus.admin.ffa` · `heliumplus.admin.lobby`
- `heliumplus.admin.player` · `heliumplus.admin.elo` · `heliumplus.admin.season`
- `heliumplus.admin.reload` · `heliumplus.admin.debug` · `heliumplus.admin.maintenance`
- `heliumplus.maintenance.bypass`
- `heliumplus.command.staff` · `heliumplus.staff.freeze`

---

## Configuration Files

Generated under `plugin_data/HeliumPlus/`:

| File | Purpose |
| :--- | :--- |
| `config.yml` | Branding, lobby spawn/protections/double jump, maintenance, storage, matchmaking, duel, FFA, party, combat, chat, leaderboard |
| `messages.yml` | Monochrome message templates and placeholders |
| `kits.yml` | All game mode loadouts, knockback profiles, effects, and win conditions |
| `arenas.yml` | Arena spawns, spectator points, bounding boxes, Bridge goals, FFA kits & flags |
| `scoreboard.yml` | Dynamic scoreboard title, update interval, and per-state templates |
| `ranks.yml` | Starting/min/max ELO, K-factors, placements, divisions, and season config |
| `settings.yml` | Default values and labels for the 12 player preference toggles |
| `players/<uuid>.yml` | Per-player stats, kit ELOs, match history, blocked list, and preferences |

---

## Testing & Verification

Run the included lint and unit test suites with your server's PHP binary:

```powershell
bin\php\php.exe -c bin\php plugins\HeliumPlus\tests\pmmp_lint.php
bin\php\php.exe -c bin\php plugins\HeliumPlus\tests\run_tests.php
```

Last verified results on **Helium+ v1.0.3**:
- `pmmp_lint.php`: **19 passed, 0 failed** (PHP syntax lint across 89 files, YAML validation, class/kit loading, PMMP 5 event & packet roundtrips, zero `TODO`/`FIXME`, zero unsafe `]?->` array subscripting)
- `run_tests.php`: **71 passed, 0 failed** (ELO, duplicate-award guard, data repository migration/recovery, sessions, matchmaking, state machine, Bridge/Boxing, BlockChangeTracker, CombatTracker, numeric ID regressions, `CustomForm`)
- Isolated Axolotl-PM 5.51.2 startup test: **exit code `0`**

---

## Troubleshooting

- **"No compatible arena is currently available"** — Create and enable at least one arena of the matching type (`duel`, `sumo`, `bridge`, or `ffa`) with `spawn1` and `spawn2` (or `ffa-kit` assigned for FFA) via `/helium` → **Arena Manager**.
- **FFA arena rejects join with unknown kit `none`** — Open `/helium` → **Arena Manager** → select the arena → **Manage Kits** and assign a kit.
- **Custom UI not appearing or outdated** — Confirm `HeliumPlusUI-v1.0.4.zip` is listed in `resource_packs/resource_packs.yml`, restart the server, and reconnect so the client downloads the updated pack version.
- **Lobby or Sugar Cane settings item unresponsive** — Ensure the player is in `LOBBY` or `QUEUED` state and no external plugin overwrote their hotbar NBT tags.
- **Corrupted player YAML** — Unreadable files are automatically backed up to `<uuid>.yml.corrupt-<timestamp>`, logged as a warning, and safely regenerated.
- **Duplicate plugin error on startup** — Keep only `HeliumPlus.phar` **or** the `HeliumPlus/` folder in `plugins/` (never both with `DevTools.phar`).
- **World not found** — Confirm the referenced arena world folder exists under `worlds/` and can be loaded by PocketMine-MP.
