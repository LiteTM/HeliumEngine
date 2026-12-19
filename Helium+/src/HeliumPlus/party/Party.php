<?php
declare(strict_types=1);

namespace HeliumPlus\party;

use function array_keys;
use function count;
use function strtolower;
use function time;

final class Party{
	/** @var array<string, string> uuid => playerName */
	private array $members = [];
	/** @var array<string, int> invitedUuid => expireTimestamp */
	private array $invites = [];

	public function __construct(
		public readonly string $id,
		private string $leaderUuid,
		string $leaderName,
	){
		$key = strtolower($leaderUuid);
		$this->leaderUuid = $key;
		$this->members[$key] = $leaderName;
	}

	public function getLeaderUuid() : string{
		return $this->leaderUuid;
	}

	public function isLeader(string $uuid) : bool{
		return $this->leaderUuid === strtolower($uuid);
	}

	public function addMember(string $uuid, string $name) : void{
		$key = strtolower($uuid);
		$this->members[$key] = $name;
		unset($this->invites[$key]);
	}

	public function removeMember(string $uuid) : void{
		$key = strtolower($uuid);
		unset($this->members[$key]);
		if($this->leaderUuid === $key && !empty($this->members)){
			$this->leaderUuid = (string) array_key_first($this->members);
		}
	}

	public function hasMember(string $uuid) : bool{
		return isset($this->members[strtolower($uuid)]);
	}

	/**
	 * @return list<string>
	 */
	public function getMemberUuids() : array{
		return array_keys($this->members);
	}

	/**
	 * @return array<string, string>
	 */
	public function getMembers() : array{
		return $this->members;
	}

	public function getSize() : int{
		return count($this->members);
	}

	public function addInvite(string $uuid, int $ttlSeconds = 60, ?int $now = null) : void{
		$this->invites[strtolower($uuid)] = ($now ?? time()) + $ttlSeconds;
	}

	public function hasInvite(string $uuid, ?int $now = null) : bool{
		$key = strtolower($uuid);
		if(!isset($this->invites[$key])){
			return false;
		}
		if(($now ?? time()) > $this->invites[$key]){
			unset($this->invites[$key]);
			return false;
		}
		return true;
	}

	public function removeInvite(string $uuid) : void{
		unset($this->invites[strtolower($uuid)]);
	}

	public function pruneExpiredInvites(?int $now = null) : void{
		$current = $now ?? time();
		foreach($this->invites as $uuid => $expiry){
			if($current > $expiry){
				unset($this->invites[$uuid]);
			}
		}
	}
}
