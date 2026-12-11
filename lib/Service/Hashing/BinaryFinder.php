<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

class BinaryFinder {
	/**
	 * Find an executable either from the configured path or from PATH.
	 */
	public function find(string $name, string $configured = ''): ?string {
		$configured = trim($configured);
		if ($configured !== '' && @is_executable($configured)) {
			return $configured;
		}

		$path = getenv('PATH');
		$dirs = $path !== false ? explode(PATH_SEPARATOR, $path) : [];
		$dirs = array_merge($dirs, ['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin']);

		foreach (array_unique($dirs) as $dir) {
			$dir = rtrim($dir, DIRECTORY_SEPARATOR);
			if ($dir === '') {
				continue;
			}
			$candidate = $dir . DIRECTORY_SEPARATOR . $name;
			if (@is_executable($candidate)) {
				return $candidate;
			}
		}

		return null;
	}
}
