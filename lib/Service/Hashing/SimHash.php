<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

/**
 * 64 bit SimHash over token shingles. The hash is stable for the same text and
 * small edits flip only a few bits, which makes near-identical revisions easy
 * to find with a Hamming distance threshold.
 */
final class SimHash {
	public static function hash(string $text, int $shingleSize = 3, int $maxShingles = 20000): string {
		$tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($tokens) || $tokens === []) {
			return '';
		}
		if (count($tokens) > 200000) {
			$tokens = array_slice($tokens, 0, 200000);
		}

		$shingleSize = max(1, $shingleSize);
		$count = count($tokens);
		if ($count <= $shingleSize) {
			$shingles = $tokens;
		} else {
			$shingles = [];
			$last = $count - $shingleSize;
			for ($i = 0; $i <= $last; $i++) {
				$shingles[] = implode(' ', array_slice($tokens, $i, $shingleSize));
			}
		}

		$shingleCount = count($shingles);
		$stride = max(1, (int)ceil($shingleCount / max(1, $maxShingles)));
		$vector = array_fill(0, 64, 0);
		for ($i = 0; $i < $shingleCount; $i += $stride) {
			$parts = unpack('N2', substr(md5($shingles[$i], true), 0, 8));
			$high = (int)($parts[1] ?? 0);
			$low = (int)($parts[2] ?? 0);
			for ($bit = 0; $bit < 32; $bit++) {
				$vector[$bit] += (($high >> $bit) & 1) === 1 ? 1 : -1;
				$vector[32 + $bit] += (($low >> $bit) & 1) === 1 ? 1 : -1;
			}
		}

		$high = 0;
		$low = 0;
		for ($bit = 0; $bit < 32; $bit++) {
			if ($vector[$bit] >= 0) {
				$high |= (1 << $bit);
			}
			if ($vector[32 + $bit] >= 0) {
				$low |= (1 << $bit);
			}
		}
		return HashMath::bitsToHex($high, $low);
	}
}
