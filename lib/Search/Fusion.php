<?php

declare(strict_types=1);

namespace OCA\Tidings\Search;

/**
 * Reciprocal rank fusion, the same as the app's search box
 * (src/search/merge.ts): several ranked lists of ids become one ranking.
 * Each list adds weight / (k + rank) for every id it holds, so an id found
 * by several lists (words in the subject, words anywhere, meaning) rises
 * above one found by a single list. Only ranks are used, so lists whose
 * scores are on unrelated scales (date order, vector similarity) combine
 * without tuning.
 */
final class Fusion {
	/**
	 * @param list<array{ids:list<string>, source:'text'|'meaning', weight?:float}> $lists
	 * @return list<array{id:string, text:bool, meaning:bool, score:float}>
	 */
	public static function fuse(array $lists, int $k = 60): array {
		$byId = [];
		$order = 0;
		foreach ($lists as $list) {
			$seen = [];
			foreach (array_values($list['ids']) as $rank => $id) {
				if (isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				$byId[$id] ??= ['id' => $id, 'text' => false, 'meaning' => false, 'score' => 0.0, 'order' => $order++];
				$byId[$id][$list['source']] = true;
				$byId[$id]['score'] += ($list['weight'] ?? 1.0) / ($k + $rank + 1);
			}
		}
		$out = array_values($byId);
		// Equal scores keep the order of first appearance.
		usort($out, static fn (array $a, array $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);
		return array_map(static fn (array $e) => ['id' => $e['id'], 'text' => $e['text'], 'meaning' => $e['meaning'], 'score' => $e['score']], $out);
	}

	/**
	 * Drop the weak tail of meaning hits: vector search always fills its
	 * limit, however unrelated the last hits are. Keeps hits within $margin
	 * of the best one, and at least $min.
	 *
	 * @template T of array{score:float}
	 * @param list<T> $hits best first
	 * @return list<T>
	 */
	public static function strongHits(array $hits, float $margin = 0.07, int $min = 3): array {
		if ($hits === []) {
			return [];
		}
		$best = max(array_column($hits, 'score'));
		$out = [];
		foreach ($hits as $i => $h) {
			if ($i < $min || $h['score'] >= $best - $margin) {
				$out[] = $h;
			}
		}
		return $out;
	}
}
