<?php
declare(strict_types=1);

namespace HeliumPlus\player;

use function array_key_exists;
use function is_bool;

final class PlayerSettings{
	public const KEY_SCOREBOARD = "scoreboard-visibility";
	public const KEY_PLAYER_VISIBILITY = "player-visibility";
	public const KEY_DUEL_REQUESTS = "duel-requests";
	public const KEY_PARTY_INVITES = "party-invitations";
	public const KEY_PRIVATE_MESSAGES = "private-messages";
	public const KEY_KILL_MESSAGES = "kill-messages";
	public const KEY_MATCH_NOTIFICATIONS = "match-notifications";
	public const KEY_CPS_DISPLAY = "cps-display";
	public const KEY_COMBO_DISPLAY = "combo-display";
	public const KEY_SOUND_EFFECTS = "sound-effects";
	public const KEY_AUTO_REQUEUE = "auto-requeue";
	public const KEY_REMATCH_REQUESTS = "rematch-requests";

	/** @var list<string> */
	public const ALL_KEYS = [
		self::KEY_SCOREBOARD,
		self::KEY_PLAYER_VISIBILITY,
		self::KEY_DUEL_REQUESTS,
		self::KEY_PARTY_INVITES,
		self::KEY_PRIVATE_MESSAGES,
		self::KEY_KILL_MESSAGES,
		self::KEY_MATCH_NOTIFICATIONS,
		self::KEY_CPS_DISPLAY,
		self::KEY_COMBO_DISPLAY,
		self::KEY_SOUND_EFFECTS,
		self::KEY_AUTO_REQUEUE,
		self::KEY_REMATCH_REQUESTS,
	];

	/** @var array<string, bool> */
	private array $values;

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $defaults
	 */
	public function __construct(array $input = [], array $defaults = []){
		$this->values = [];
		foreach(self::ALL_KEYS as $key){
			$fallback = match ($key) {
				self::KEY_AUTO_REQUEUE => false,
				default => true,
			};
			if(array_key_exists($key, $defaults) && is_bool($defaults[$key])){
				$fallback = $defaults[$key];
			}
			$this->values[$key] = array_key_exists($key, $input) && is_bool($input[$key]) ? $input[$key] : $fallback;
		}
	}

	public function get(string $key) : bool{
		return $this->values[$key] ?? true;
	}

	public function set(string $key, bool $value) : void{
		if(in_array($key, self::ALL_KEYS, true)){
			$this->values[$key] = $value;
		}
	}

	public function isScoreboardVisible() : bool{ return $this->values[self::KEY_SCOREBOARD]; }
	public function isPlayerVisibilityEnabled() : bool{ return $this->values[self::KEY_PLAYER_VISIBILITY]; }
	public function isDuelRequestsEnabled() : bool{ return $this->values[self::KEY_DUEL_REQUESTS]; }
	public function isPartyInvitesEnabled() : bool{ return $this->values[self::KEY_PARTY_INVITES]; }
	public function isPrivateMessagesEnabled() : bool{ return $this->values[self::KEY_PRIVATE_MESSAGES]; }
	public function isKillMessagesEnabled() : bool{ return $this->values[self::KEY_KILL_MESSAGES]; }
	public function isMatchNotificationsEnabled() : bool{ return $this->values[self::KEY_MATCH_NOTIFICATIONS]; }
	public function isCpsDisplayEnabled() : bool{ return $this->values[self::KEY_CPS_DISPLAY]; }
	public function isComboDisplayEnabled() : bool{ return $this->values[self::KEY_COMBO_DISPLAY]; }
	public function isSoundEffects() : bool{ return $this->values[self::KEY_SOUND_EFFECTS]; }
	public function isAutoRequeueEnabled() : bool{ return $this->values[self::KEY_AUTO_REQUEUE]; }
	public function isRematchRequestsEnabled() : bool{ return $this->values[self::KEY_REMATCH_REQUESTS]; }

	/**
	 * @return array<string, bool>
	 */
	public function toArray() : array{
		return $this->values;
	}
}
