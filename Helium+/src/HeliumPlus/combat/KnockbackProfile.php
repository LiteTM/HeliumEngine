<?php
declare(strict_types=1);

namespace HeliumPlus\combat;

use function is_numeric;
use function max;

final readonly class KnockbackProfile{
	public function __construct(
		public float $horizontal = 0.4,
		public float $vertical = 0.395,
		public int $attackCooldown = 10,
		public float $damageMultiplier = 1.0,
		public float $projectileKnockback = 0.38,
		public float $potionSpeedMultiplier = 1.0,
	){
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data) : self{
		return new self(
			horizontal: isset($data["horizontal"]) && is_numeric($data["horizontal"]) ? max(0.0, (float) $data["horizontal"]) : 0.4,
			vertical: isset($data["vertical"]) && is_numeric($data["vertical"]) ? max(0.0, (float) $data["vertical"]) : 0.395,
			attackCooldown: isset($data["attack-cooldown"]) && is_numeric($data["attack-cooldown"]) ? max(0, (int) $data["attack-cooldown"]) : 10,
			damageMultiplier: isset($data["damage-multiplier"]) && is_numeric($data["damage-multiplier"]) ? max(0.0, (float) $data["damage-multiplier"]) : 1.0,
			projectileKnockback: isset($data["projectile-kb"]) && is_numeric($data["projectile-kb"]) ? max(0.0, (float) $data["projectile-kb"]) : 0.38,
			potionSpeedMultiplier: isset($data["potion-speed"]) && is_numeric($data["potion-speed"]) ? max(0.1, (float) $data["potion-speed"]) : 1.0,
		);
	}

	/**
	 * @return array<string, float|int>
	 */
	public function toArray() : array{
		return [
			"horizontal" => $this->horizontal,
			"vertical" => $this->vertical,
			"attack-cooldown" => $this->attackCooldown,
			"damage-multiplier" => $this->damageMultiplier,
			"projectile-kb" => $this->projectileKnockback,
			"potion-speed" => $this->potionSpeedMultiplier,
		];
	}
}
