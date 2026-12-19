<?php
declare(strict_types=1);

namespace HeliumPlus\combat;

use HeliumPlus\kit\Kit;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\player\Player;

/**
 * Applies per-kit knockback, attack cooldown, and damage tuning directly via PocketMine's event hooks.
 * Never duplicates knockback or damage calls.
 */
final class CombatEngine{
	public function __construct(
		private readonly CombatTracker $tracker,
		private float $maxReasonableReach = 6.0,
	){
	}

	public function setMaxReasonableReach(float $reach) : void{
		$this->maxReasonableReach = $reach;
	}

	public function getTracker() : CombatTracker{
		return $this->tracker;
	}

	public function applyKitCombatModifiers(EntityDamageByEntityEvent $event, Kit $kit, Player $attacker, Player $victim) : void{
		$kb = $kit->knockback;
		$event->setAttackCooldown($kb->attackCooldown);

		if($event instanceof EntityDamageByChildEntityEvent){
			$event->setKnockBack($kb->projectileKnockback);
			$event->setVerticalKnockBackLimit($kb->vertical);
		}else{
			$event->setKnockBack($kb->horizontal);
			$event->setVerticalKnockBackLimit($kb->vertical);
		}

		if($kb->damageMultiplier <= 0.0){
			// Boxing / Sumo still trigger hit events and knockback while preventing lethal damage.
			$event->setBaseDamage(0.0);
			foreach($event->getModifiers() as $type => $value){
				$event->setModifier(0.0, $type);
			}
		}elseif($kb->damageMultiplier !== 1.0){
			$event->setBaseDamage($event->getBaseDamage() * $kb->damageMultiplier);
		}
	}

	public function recordPostHit(Player $attacker, Player $victim, EntityDamageByEntityEvent $event) : void{
		if($event->isCancelled()){
			return;
		}
		if($event->getCause() === EntityDamageEvent::CAUSE_ENTITY_ATTACK){
			$distance = $attacker->getEyePos()->distance($victim->getPosition()->add(0, $victim->getEyeHeight() * 0.5, 0));
			if($distance <= $this->maxReasonableReach * 2.0){
				$this->tracker->recordSuccessfulHit($attacker->getUniqueId()->toString(), $victim->getUniqueId()->toString(), $distance);
			}
		}
	}
}
