<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

use OCA\DupFinderPlus\Service\SettingsService;

/**
 * Audio / video signature built with ffprobe. Re-encoded files keep the same
 * duration, container, codecs and resolution, so this finds them without
 * decoding the whole stream.
 */
class MediaHasher {
	public function __construct(
		private SettingsService $settings,
		private BinaryFinder $binaryFinder,
	) {
	}

	public function supports(string $mime): bool {
		return str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/');
	}

	/**
	 * @return array{hash: string, meta: array<string, mixed>}|null
	 */
	public function hashFile(string $path): ?array {
		$binary = $this->binaryFinder->find('ffprobe', $this->settings->getString('ffprobe_path'));
		if ($binary === null) {
			return null;
		}
		$command = [
			$binary,
			'-v', 'error',
			'-print_format', 'json',
			'-show_format',
			'-show_streams',
			$path,
		];
		$timeout = $this->binaryFinder->find('timeout');
		if ($timeout !== null) {
			array_unshift($command, $timeout, '30');
		}
		$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		$process = @proc_open($command, $descriptors, $pipes);
		if (!is_resource($process)) {
			return null;
		}
		$output = stream_get_contents($pipes[1], 4194304);
		fclose($pipes[1]);
		stream_get_contents($pipes[2], 65536);
		fclose($pipes[2]);
		proc_close($process);
		if (!is_string($output) || $output === '') {
			return null;
		}
		$data = json_decode($output, true);
		if (!is_array($data)) {
			return null;
		}

		$duration = (float)($data['format']['duration'] ?? 0);
		$format = (string)($data['format']['format_name'] ?? '');
		$videoCodec = '';
		$audioCodec = '';
		$width = 0;
		$height = 0;
		$sampleRate = 0;
		$channels = 0;
		foreach (($data['streams'] ?? []) as $stream) {
			if (!is_array($stream)) {
				continue;
			}
			$type = (string)($stream['codec_type'] ?? '');
			if ($type === 'video' && $videoCodec === '') {
				$videoCodec = (string)($stream['codec_name'] ?? '');
				$width = (int)($stream['width'] ?? 0);
				$height = (int)($stream['height'] ?? 0);
			} elseif ($type === 'audio' && $audioCodec === '') {
				$audioCodec = (string)($stream['codec_name'] ?? '');
				$sampleRate = (int)($stream['sample_rate'] ?? 0);
				$channels = (int)($stream['channels'] ?? 0);
			}
		}
		if ($duration <= 0 && $videoCodec === '' && $audioCodec === '') {
			return null;
		}

		$roundedDuration = round($duration, 1);
		$signature = sprintf(
			'%.1f|%s|%s|%dx%d|%s|%d|%d',
			$roundedDuration,
			$format,
			$videoCodec,
			$width,
			$height,
			$audioCodec,
			$sampleRate,
			$channels
		);

		return [
			'hash' => sha1($signature),
			'meta' => [
				'duration' => (int)round($duration),
				'width' => $width,
				'height' => $height,
				'codec' => $videoCodec !== '' ? $videoCodec : $audioCodec,
			],
		];
	}
}
