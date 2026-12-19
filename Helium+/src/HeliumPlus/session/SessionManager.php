<?php
declare(strict_types=1);

namespace HeliumPlus\session;

use function count;
use function strtolower;

final class SessionManager{
	/** @var array<string, PlayerSession> uuid => session */
	private array $sessions = [];

	/** @var array<string, list<SessionState>> allowed state transitions */
	private const ALLOWED_TRANSITIONS = [
		"lobby" => [SessionState::LOBBY, SessionState::QUEUED, SessionState::DUEL, SessionState::FFA, SessionState::SPECTATING],
		"queued" => [SessionState::LOBBY, SessionState::DUEL],
		"duel" => [SessionState::LOBBY, SessionState::SPECTATING],
		"ffa" => [SessionState::LOBBY],
		"spectating" => [SessionState::LOBBY, SessionState::SPECTATING],
	];

	public function create(string $uuid, string $playerName) : PlayerSession{
		$key = strtolower($uuid);
		$session = new PlayerSession($key, $playerName);
		$this->sessions[$key] = $session;
		return $session;
	}

	public function get(string $uuid) : ?PlayerSession{
		return $this->sessions[strtolower($uuid)] ?? null;
	}

	public function remove(string $uuid) : ?PlayerSession{
		$key = strtolower($uuid);
		$session = $this->sessions[$key] ?? null;
		unset($this->sessions[$key]);
		return $session;
	}

	public function canTransition(PlayerSession $session, SessionState $target) : bool{
		$allowed = self::ALLOWED_TRANSITIONS[$session->getState()->value] ?? [];
		return in_array($target, $allowed, true);
	}

	public function transition(PlayerSession $session, SessionState $target) : bool{
		if(!$this->canTransition($session, $target)){
			return false;
		}
		if($target === SessionState::LOBBY){
			$session->clearActivityBindings();
		}
		$session->setState($target);
		return true;
	}

	public function forceLobby(PlayerSession $session) : void{
		$session->clearActivityBindings();
		$session->setState(SessionState::LOBBY);
	}

	/**
	 * @return array<string, PlayerSession>
	 */
	public function all() : array{
		return $this->sessions;
	}

	public function countByState(SessionState $state) : int{
		$count = 0;
		foreach($this->sessions as $session){
			if($session->getState() === $state){
				$count++;
			}
		}
		return $count;
	}

	public function totalCount() : int{
		return count($this->sessions);
	}
}
