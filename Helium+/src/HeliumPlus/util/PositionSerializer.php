<?php
declare(strict_types=1);

namespace HeliumPlus\util;

use pocketmine\entity\Location;
use pocketmine\math\Vector3;
use pocketmine\world\Position;
use pocketmine\world\World;
use function is_array;
use function is_numeric;

final class PositionSerializer{
	private function __construct(){
	}

	/**
	 * @return array{x: float, y: float, z: float, yaw: float, pitch: float}
	 */
	public static function serializeLocation(Location $location) : array{
		return [
			"x" => round($location->x, 3),
			"y" => round($location->y, 3),
			"z" => round($location->z, 3),
			"yaw" => round($location->yaw, 2),
			"pitch" => round($location->pitch, 2),
		];
	}

	/**
	 * @return array{x: float, y: float, z: float}
	 */
	public static function serializeVector(Vector3 $vector) : array{
		return [
			"x" => round($vector->x, 3),
			"y" => round($vector->y, 3),
			"z" => round($vector->z, 3),
		];
	}

	/**
	 * @param mixed $data
	 */
	public static function deserializeLocation(mixed $data, World $world) : ?Location{
		if(!is_array($data)){
			return null;
		}
		if(!isset($data["x"], $data["y"], $data["z"]) || !is_numeric($data["x"]) || !is_numeric($data["y"]) || !is_numeric($data["z"])){
			return null;
		}
		$yaw = isset($data["yaw"]) && is_numeric($data["yaw"]) ? (float) $data["yaw"] : 0.0;
		$pitch = isset($data["pitch"]) && is_numeric($data["pitch"]) ? (float) $data["pitch"] : 0.0;
		return new Location((float) $data["x"], (float) $data["y"], (float) $data["z"], $world, $yaw, $pitch);
	}

	/**
	 * @param mixed $data
	 */
	public static function deserializeVector(mixed $data) : ?Vector3{
		if(!is_array($data)){
			return null;
		}
		if(!isset($data["x"], $data["y"], $data["z"]) || !is_numeric($data["x"]) || !is_numeric($data["y"]) || !is_numeric($data["z"])){
			return null;
		}
		return new Vector3((float) $data["x"], (float) $data["y"], (float) $data["z"]);
	}

	/**
	 * @param mixed $data
	 */
	public static function deserializePosition(mixed $data, World $world) : ?Position{
		$vec = self::deserializeVector($data);
		if($vec === null){
			return null;
		}
		return Position::fromObject($vec, $world);
	}
}
