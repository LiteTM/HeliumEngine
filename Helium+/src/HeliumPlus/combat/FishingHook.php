<?php
declare(strict_types=1);

namespace HeliumPlus\combat;

use pocketmine\block\Block;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Throwable;
use pocketmine\math\RayTraceResult;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;

/**
 * Lightweight Fishing Hook projectile for Classic and BuildUHC rod PvP.
 */
final class FishingHook extends Throwable{
	private int $lifeTicks = 0;
	private const MAX_LIFE_TICKS = 100;

	public function __construct(Location $location, ?Entity $shootingEntity, ?CompoundTag $nbt = null){
		parent::__construct($location, $shootingEntity, $nbt);
	}

	public static function getNetworkTypeId() : string{
		return EntityIds::FISHING_HOOK;
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(0.25, 0.25);
	}

	protected function getInitialDragMultiplier() : float{
		return 0.04;
	}

	protected function getInitialGravity() : float{
		return 0.04;
	}

	public function getResultDamage() : int{
		return 0;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		$this->lifeTicks += $tickDiff;
		$owner = $this->getOwningEntity();
		if($this->lifeTicks >= self::MAX_LIFE_TICKS || $owner === null || !$owner->isAlive() || $owner->isClosed() || $owner->getWorld() !== $this->getWorld() || $owner->getPosition()->distanceSquared($this->getPosition()) > 1024){
			$this->flagForDespawn();
			return true;
		}
		return $hasUpdate;
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		if($entityHit instanceof Player){
			parent::onHitEntity($entityHit, $hitResult);
		}
		$this->flagForDespawn();
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		parent::onHitBlock($blockHit, $hitResult);
		$this->flagForDespawn();
	}
}
