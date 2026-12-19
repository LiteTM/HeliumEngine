<?php
declare(strict_types=1);

namespace HeliumPlus\util;

use function intdiv;
use function max;
use function sprintf;

final class TimeFormatter{
	private function __construct(){
	}

	public static function formatClock(int $seconds) : string{
		$seconds = max(0, $seconds);
		$hours = intdiv($seconds, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		$secs = $seconds % 60;
		if($hours > 0){
			return sprintf("%02d:%02d:%02d", $hours, $minutes, $secs);
		}
		return sprintf("%02d:%02d", $minutes, $secs);
	}

	public static function formatPlaytime(int $seconds) : string{
		$seconds = max(0, $seconds);
		$days = intdiv($seconds, 86400);
		$hours = intdiv($seconds % 86400, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		if($days > 0){
			return sprintf("%dd %dh %dm", $days, $hours, $minutes);
		}
		if($hours > 0){
			return sprintf("%dh %dm", $hours, $minutes);
		}
		if($minutes > 0){
			return sprintf("%dm %ds", $minutes, $seconds % 60);
		}
		return sprintf("%ds", $seconds);
	}
}
