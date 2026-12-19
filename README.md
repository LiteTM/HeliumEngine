# Helium+ PvP Engine

A modular, event-driven competitive PvP engine built for **PocketMine-MP 5** (verified on **Axolotl-PM 5.51.2**, Minecraft Bedrock **v26.60**, protocol **2225**, **PHP 8.4.28**). Zero external plugin dependencies required.

---

## Visual Identity

Helium+ uses a clean monochromatic palette across forms, scoreboards, hotbar items, commands, notifications, and leaderboards:

- White: `§f`
- Gray: `§7`
- Dark Gray: `§8`
- Black: `§0`
- Prefix: `§8[§l§fHelium§7+§r§8] §7`

---

## Server Requirements

- PocketMine-MP **5.x** (API `5.0.0`, tested against **Axolotl-PM 5.51.2**)
- **PHP >= 8.1** (tested on **PHP 8.4.28**)
- PHP extensions: `Core`, `yaml` (bundled with official PMMP binaries)
- No required external plugins (internal Bedrock UI forms, scoreboard packets, and YAML storage are built in)

---

## Installation

1. Stop your server.
2. Copy `HeliumPlus.phar` into your server's `plugins/` folder (do **not** keep both the `HeliumPlus/` source folder and `HeliumPlus.phar` in `plugins/` at the same time when DevTools is enabled).
3. Start the server once to generate configuration files under `plugin_data/HeliumPlus/`:
   - `config.yml`
   - `messages.yml`
   - `kits.yml`
   - `arenas.yml`
   - `scoreboard.yml`
   - `ranks.yml`
   - `settings.yml`
   - `players/` (per-player UUID YAML files)
4. Configure your lobby spawn, arenas, and optional ranked settings.
5. Run `/helium reload` after editing YAML files directly.

---

## Lobby Setup

When players join, Helium+ teleports them to the configured lobby world, clears armor/effects, sets Adventure mode, prevents PvP/hunger/fall damage/item dropping/inventory edits/block breaking & placing, rescues players falling below `lobby.void-y`, and grants the hotbar:

| Slot | Item | Name |
| --- | --- | --- |
| `0` | Iron Sword | `§l§fUnranked Duels` |
| `1` | Golden Sword | `§l§fRanked Duels` |
| `4` | Diamond Sword | `§l§fFree For All` |
| `7` | Paper | `§l§fStatistics` |
| `8` | **Sugar Cane** | `§l§fSettings` |

All hotbar items are identified by internal NBT tag (`helium_item`) and support both mobile and desktop interactions.

To set the lobby spawn at your current position and rotation:

```text
/helium lobby setspawn
/helium lobby voidy 0
```

Toggle or tune optional double jumping and lobby protection flags in `config.yml` under `lobby:`.

---

## Arena Creation (In-Game Setup Wizard)

Arena world files are **never deleted or overwritten** during cleanup. Destructible modes (`BuildUHC`, `Bridge`, or FFA arenas with building enabled) use `BlockChangeTracker` to restore only blocks modified during a match in reverse order.

### Standard Duel / Boxing / Archer / NoDebuff Arena

```text
/helium arena create oasis duel
/helium arena spawn1          # stand at player 1 spawn
/helium arena spawn2          # stand at player 2 spawn
/helium arena spectator       # stand at spectator viewpoint
/helium arena pos1            # corner 1 of arena bounding box
/helium arena pos2            # opposite corner
/helium arena miny 40         # void elimination Y threshold
/helium arena save
```

Optional kit restriction (omit to allow all compatible duel kits):

```text
/helium arena kit nodebuff
/helium arena kit boxing
```

### Sumo Arena

```text
/helium arena create sumo1 sumo
/helium arena spawn1
/helium arena spawn2
/helium arena pos1
/helium arena pos2
/helium arena miny 60         # fall-off elimination height
/helium arena save
```

### Bridge Arena

```text
/helium arena create bridge1 bridge
/helium arena spawn1          # Blue team spawn
/helium arena spawn2          # Red team spawn
/helium arena goal1           # stand at corner 1 of Blue goal box
/helium arena goal1 set       # stand at opposite corner of Blue goal box
/helium arena goal2           # stand at corner 1 of Red goal box
/helium arena goal2 set       # stand at opposite corner of Red goal box
/helium arena pos1
/helium arena pos2
/helium arena miny 45
/helium arena save
```

### Free For All (FFA) Arena

```text
/helium arena create nodebuff_ffa ffa
/helium arena spawn1          # FFA spawn point
/helium arena pos1
/helium arena pos2
/helium arena miny 40
/helium arena kit nodebuff    # assigns the FFA kit
/helium arena save
```

For BuildUHC FFA, also run `/helium arena blockplace true` and `/helium arena blockbreak true` before saving.

---

## Game Modes & Kit Configuration

All **12** game modes are preconfigured in `resources/kits.yml`:

1. `nodebuff` (NoDebuff) — Diamond PvP, Speed II, Fire Resistance, pearls, splash healing
2. `debuff` (Debuff) — NoDebuff plus Poison and Slowness splash potions
3. `builduhc` (BuildUHC) — Blocks, water/lava buckets, rod, bow, golden apples, natural regen off
4. `gapple` (Gapple) — Protection IV, Sharpness V, 64 enchanted golden apples
5. `combo` (Combo) — Low attack cooldown (`3` ticks), tuned vertical knockback
6. `boxing` (Boxing) — First to `100` clean hits wins (damage multiplied to `0.0`)
7. `sumo` (Sumo) — Knockback-focused platform elimination (`sumo_out`)
8. `classic` (Classic) — Iron armor, sword, bow, fishing rod (`FishingHook` projectile)
9. `archer` (Archer) — Bow-focused duels with Power II / Infinity and enhanced projectile knockback
10. `soup` (Soup) — Instant-healing mushroom stew (`7.0` HP) replacing with bowls
11. `axe` (Axe) — Diamond axe, golden apples, higher damage multiplier and heavier knockback
12. `bridge` (Bridge) — Team-colored leather armor & clay, scoring goals up to `5` points with respawn

Each kit supports independent configuration in `kits.yml` or via `/helium kit`:

- `knockback.horizontal`, `knockback.vertical`, `knockback.attack-cooldown`, `knockback.damage-multiplier`, `knockback.projectile-kb`, `knockback.potion-speed`
- `armor`, `items`, `effects`
- `hunger`, `natural-regen`, `block-place`, `block-break`, `allowed-blocks`, `drop-items`
- `pearl-cooldown`, `soup-heal`, `boxing-hits`, `bridge-score-limit`, `duration`, `win-condition`, `compatible-arenas`

Example live adjustments:

```text
/helium kit kb nodebuff 0.41 0.395 10
/helium kit capture nodebuff        # overwrite kit inventory/armor from your own
/helium kit boxinghits boxing 100
/helium kit bridgelimit bridge 5
```

---

## Ranked System Configuration

Configure ELO rules, divisions, placement matches, and seasons in `ranks.yml`:

- Starting ELO: `1000` (bounds `100`–`3500`)
- K-factors: default `32`, placement `48` (first `5` matches), high-ELO `20` (`>= 1800`)
- Global rating modes: `average_played`, `average_all`, or `peak_weighted`
- Default divisions: **Iron**, **Bronze**, **Silver**, **Gold**, **Platinum**, **Diamond**, **Master**, **Helium**
- Duplicate ELO award prevention per match ID
- Season soft reset and reward command hooks via `/helium season reset`

---

## Commands

| Command | Aliases | Description | Permission |
| --- | --- | --- | --- |
| `/spawn` | `/hub`, `/lobby` | Return to lobby spawn | `heliumplus.command.spawn` |
| `/duel <player> [kit]` | — | Open duel menu or challenge a player | `heliumplus.command.duel` |
| `/accept [player]` | — | Accept incoming duel request | `heliumplus.command.accept` |
| `/deny [player]` | — | Deny incoming duel request | `heliumplus.command.deny` |
| `/queue [kit] [ranked\|unranked]` | `/q` | Join matchmaking queue or open selector | `heliumplus.command.queue` |
| `/leave` | `/quit`, `/unqueue` | Leave queue, FFA, duel, or spectator | `heliumplus.command.leave` |
| `/ffa [arena\|leave]` | — | Open FFA menu, join an arena, or leave | `heliumplus.command.ffa` |
| `/stats [player]` | `/profile` | Open player statistics menu | `heliumplus.command.stats` |
| `/settings` | `/prefs` | Open personal settings (12 persistent toggles) | `heliumplus.command.settings` |
| `/leaderboard [category]` | `/lb`, `/top` | View leaderboards | `heliumplus.command.leaderboard` |
| `/spectate [player]` | `/spec` | Spectate active duel matches | `heliumplus.command.spectate` |
| `/rematch` | — | Request a rematch with your last opponent | `heliumplus.command.rematch` |
| `/party [subcommand]` | `/p` | Create, invite, accept, deny, kick, leave, disband, duel, ffa, info | `heliumplus.command.party` |
| `/msg <player> <message>` | `/tell`, `/w`, `/whisper` | Send a private message | `heliumplus.command.msg` |
| `/reply <message>` | `/r` | Reply to last private message | `heliumplus.command.reply` |
| `/ping [player]` | — | Check player latency | `heliumplus.command.ping` |
| `/elo [player] [kit]` | `/rank`, `/rating` | View global or per-kit ELO and division | `heliumplus.command.elo` |
| `/block <player>` | `/ignore` | Block/unblock invites & messages from a player | `heliumplus.command.block` |
| `/helium <subcommand>` | `/hp`, `/heliumplus` | Admin CLI & UI management | `heliumplus.command.helium` |

---

## Administrative Permissions

- `heliumplus.admin` (default `op`) — Grants all administrative child nodes below:
  - `heliumplus.admin.arena`
  - `heliumplus.admin.kit`
  - `heliumplus.admin.ffa`
  - `heliumplus.admin.lobby`
  - `heliumplus.admin.player`
  - `heliumplus.admin.elo`
  - `heliumplus.admin.season`
  - `heliumplus.admin.reload`
  - `heliumplus.admin.debug`
  - `heliumplus.admin.maintenance`
  - `heliumplus.maintenance.bypass`

---

## Verification & Tests

Run the included standalone verification suite with the server's PHP binary:

```powershell
bin\php\php.exe -c bin\php plugins\HeliumPlus\tests\pmmp_lint.php
bin\php\php.exe -c bin\php plugins\HeliumPlus\tests\run_tests.php
```

---

## Troubleshooting

- **"No compatible arena is currently available"**: Create and save at least one arena of the matching type (`duel`, `sumo`, `bridge`, or `ffa`) using `/helium arena create` and ensure both `spawn1` and `spawn2` (or `ffa-kit` for FFA) are configured.
- **Sugar Cane settings item or lobby items do nothing**: Confirm the player is in `LOBBY` or `QUEUED` state and has not replaced the hotbar via external creative/inventory plugins.
- **Corrupted player YAML**: Helium+ automatically backs up unreadable files to `<uuid>.yml.corrupt-<timestamp>`, logs a warning, and regenerates a valid record without crashing the server.
- **Duplicate plugin warning on startup**: Only install either `HeliumPlus.phar` **or** the `HeliumPlus/` source folder in `plugins/` (not both simultaneously when `DevTools.phar` is present).
- **World not found**: Ensure the arena world exists in `worlds/` and is generated/readable by PocketMine-MP before players queue into it.
