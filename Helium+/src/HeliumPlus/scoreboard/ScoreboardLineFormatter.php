<?php
declare(strict_types=1);

namespace HeliumPlus\scoreboard;

use function str_replace;

/**
 * Resolves scoreboard placeholders and guarantees unique line strings so Bedrock clients
 * never collapse duplicate blank or repeated lines.
 */
final class ScoreboardLineFormatter{
	/** @var list<string> invisible color-code suffixes used to make identical lines unique */
	private const UNIQUE_SUFFIXES = [
		"§0§r", "§1§r", "§2§r", "§3§r", "§4§r", "§5§r", "§6§r", "§7§r",
		"§8§r", "§9§r", "§a§r", "§b§r", "§c§r", "§d§r", "§e§r", "§f§r",
	];

	private function __construct(){
	}

	/**
	 * @param list<string> $templateLines
	 * @param array<string, string|int|float> $placeholders
	 * @return array<int, string> score (1..15, top-to-bottom descending) => unique formatted text
	 */
	public static function formatLines(array $templateLines, array $placeholders) : array{
		$lines = [];
		$used = [];
		$maxLines = count($templateLines);
		if($maxLines > 15){
			$maxLines = 15;
		}
		for($i = 0; $i < $maxLines; $i++){
			$text = $templateLines[$i];
			foreach($placeholders as $key => $value){
				$text = str_replace("{" . $key . "}", (string) $value, $text);
			}
			if($text === "" || isset($used[$text])){
				$suffixIdx = $i % count(self::UNIQUE_SUFFIXES);
				$candidate = $text . self::UNIQUE_SUFFIXES[$suffixIdx];
				$attempt = 0;
				while(isset($used[$candidate]) && $attempt < 16){
					$attempt++;
					$candidate = $text . self::UNIQUE_SUFFIXES[($suffixIdx + $attempt) % count(self::UNIQUE_SUFFIXES)] . str_repeat(" ", $attempt);
				}
				$text = $candidate;
			}
			$used[$text] = true;
			// Bedrock sidebar sorts ascending by score if configured ascending (top line = score 1).
			$lines[$i + 1] = $text;
		}
		return $lines;
	}
}
