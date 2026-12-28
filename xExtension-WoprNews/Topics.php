<?php
declare(strict_types=1);

/** Fasst Meldungen verschiedener Quellen zum selben Ereignis zusammen (TF-IDF, Kosinus-Ähnlichkeit). */
final class WoprNews_Topics {
	private const THRESHOLD = 0.34;
	/** Für Rubriken mit wenigen, verschieden schreibenden Quellen (Technik, Lokales). An einer Woche echter Meldungen
	 * geprüft: bei 0,2 landen schon zwei verschiedene Unfälle in einem Thema. */
	public const LOOSE = 0.26;
	private const STOP = 'aber alle allem allen als also am an auch auf aus bei beim bis da damit dann das dass dem den denn der des die dies diese dieser doch dort durch ein eine einem einen einer eines er es etwa fuer für gegen hat hatte haben ich ihr ihre im in ist kann kein keine können mehr mit nach neue neuen neuer nicht noch nun nur ob oder ohne sagt sehr sein seine sich sie sind so soll sollen über um und uns unter vom von vor war was weil weiter wenn wer werden wie wieder will wir wird wo zu zum zur zwei jahr jahre jahren uhr heute '
		. 'the a an and are as at be been but by for from had has have he her his how in into is it its new not of on or over said says she than that their they this to was were what when who why will with after about more out up you your could would us';

	/** @return array<string,int> */
	public static function tokens(string $text): array {
		static $stop = null;
		$stop ??= array_flip(explode(' ', self::STOP));
		$text = mb_strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		preg_match_all('/[\p{L}\p{N}]{3,}/u', $text, $m);
		$out = [];
		foreach ($m[0] as $w) {
			if (isset($stop[$w])) {
				continue;
			}
			// Grobe Stammform: gängige Endungen abschneiden.
			if (mb_strlen($w) > 5) {
				$w = preg_replace('/(ungen|ens|ern|en|er|es|em|e|s|n)$/u', '', $w) ?? $w;
			}
			$out[$w] = ($out[$w] ?? 0) + 1;
		}
		return $out;
	}

	/**
	 * @param list<array{title:string,text:string,site:string,date:int}> $articles neueste zuerst
	 * @return list<list<int>> Themen als Listen von Indizes, mindestens zwei Quellen, wichtigste zuerst
	 */
	public static function cluster(array $articles, int $now, float $threshold = self::THRESHOLD): array {
		$n = count($articles);
		$tf = $df = [];
		foreach ($articles as $i => $a) {
			$t = [];
			foreach (self::tokens($a['title']) as $w => $c) {
				$t[$w] = 3 * $c; // die Überschrift zählt am meisten
			}
			foreach (self::tokens(mb_substr($a['text'], 0, 300)) as $w => $c) {
				$t[$w] = ($t[$w] ?? 0) + $c;
			}
			$tf[$i] = $t;
			foreach ($t as $w => $_) {
				$df[$w] = ($df[$w] ?? 0) + 1;
			}
		}
		$vec = $index = [];
		foreach ($tf as $i => $t) {
			$norm = 0.0;
			foreach ($t as $w => $c) {
				$t[$w] = (1 + log($c)) * log(1 + $n / $df[$w]);
				$norm += $t[$w] ** 2;
			}
			$norm = sqrt($norm) ?: 1.0;
			foreach ($t as $w => $v) {
				$vec[$i][$w] = $v / $norm;
			}
			$vec[$i] ??= [];
		}

		$clusters = [];
		$of = [];
		foreach ($vec as $i => $v) {
			$sim = [];
			foreach ($v as $w => $x) {
				foreach ($index[$w] ?? [] as $j => $y) {
					$sim[$j] = ($sim[$j] ?? 0) + $x * $y;
				}
			}
			// Mittlere Ähnlichkeit zum ganzen Thema: verhindert Ketten aus nur lose Verwandtem.
			$sum = [];
			foreach ($sim as $j => $s) {
				$sum[$of[$j]] = ($sum[$of[$j]] ?? 0) + $s;
			}
			$best = null;
			$score = $threshold;
			foreach ($sum as $c => $s) {
				$avg = $s / count($clusters[$c]);
				if ($avg >= $score) {
					$score = $avg;
					$best = $c;
				}
			}
			if ($best === null) {
				$clusters[] = [];
				$best = count($clusters) - 1;
			}
			$clusters[$best][] = $i;
			$of[$i] = $best;
			foreach ($v as $w => $x) {
				if ($df[$w] < max(20, $n / 8)) { // Allerweltswörter bringen nichts außer Rechenzeit
					$index[$w][$i] = $x;
				}
			}
		}

		$ranked = [];
		foreach ($clusters as $c) {
			$sources = count(array_unique(array_map(fn(int $i) => $articles[$i]['site'], $c)));
			if ($sources >= 2) {
				$age = max(0, $now - $articles[$c[0]]['date']) / 3600;
				$ranked[] = [($sources + 0.2 * count($c)) / (1 + $age / 12), $c];
			}
		}
		usort($ranked, fn($a, $b) => $b[0] <=> $a[0]);
		return array_column($ranked, 1);
	}
}
