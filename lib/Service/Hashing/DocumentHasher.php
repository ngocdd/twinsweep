<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

use OCA\DupFinderPlus\Service\SettingsService;

/**
 * Near-duplicate detection for documents: extract text, then build a 64 bit
 * SimHash over token shingles. Near-identical revisions land within a small
 * Hamming distance even when the file has different formatting or metadata.
 */
class DocumentHasher {
	private const TEXT_CAP_BYTES = 2097152;
	private const ZIP_CAP_BYTES = 16777216;
	private const MIN_TEXT_LENGTH = 40;

	public function __construct(
		private SettingsService $settings,
		private BinaryFinder $binaryFinder,
	) {
	}

	public function supports(string $name, string $mime): bool {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$extensions = [
			'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
			'odt', 'ods', 'odp', 'rtf', 'txt', 'md', 'markdown', 'csv',
			'html', 'htm', 'json', 'xml', 'yaml', 'yml', 'tex', 'epub', 'log', 'rst', 'org',
		];
		if (in_array($extension, $extensions, true)) {
			return true;
		}
		if (str_starts_with($mime, 'text/')) {
			return true;
		}
		return in_array($mime, [
			'application/pdf',
			'application/msword',
			'application/vnd.ms-excel',
			'application/vnd.ms-powerpoint',
			'application/rtf',
			'application/json',
			'application/xml',
		], true)
			|| str_contains($mime, 'wordprocessingml')
			|| str_contains($mime, 'spreadsheetml')
			|| str_contains($mime, 'presentationml')
			|| str_contains($mime, 'opendocument')
			|| $mime === 'application/epub+zip';
	}

	/**
	 * @return array{hash: string, chars: int}|null
	 */
	public function hashFile(string $path, string $name, string $mime): ?array {
		try {
			$text = $this->extractText($path, $name, $mime);
		} catch (\Throwable) {
			return null;
		}
		if ($text === null) {
			return null;
		}
		$text = trim($text);
		$chars = mb_strlen($text);
		if ($chars < self::MIN_TEXT_LENGTH) {
			return null;
		}
		if ($chars > 1000000) {
			$text = mb_substr($text, 0, 1000000);
		}
		$hash = $this->simhash($text);
		if ($hash === '') {
			return null;
		}
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return ['hash' => $hash, 'chars' => $chars, 'kind' => $this->kindFor($extension, $mime)];
	}

	private function extractText(string $path, string $name, string $mime): ?string {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

		if ($extension === 'pdf' || $mime === 'application/pdf') {
			$text = $this->pdfToText($path);
			if ($text !== null) {
				return $text;
			}
			return $this->naivePdfText($path);
		}

		if (in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub'], true)
			|| str_contains($mime, 'wordprocessingml')
			|| str_contains($mime, 'spreadsheetml')
			|| str_contains($mime, 'presentationml')
			|| str_contains($mime, 'opendocument')
			|| $mime === 'application/epub+zip') {
			return $this->zipText($path, $extension);
		}

		if (in_array($extension, ['doc', 'xls', 'ppt'], true)) {
			return $this->legacyOfficeText($path);
		}

		if ($extension === 'rtf' || $mime === 'application/rtf') {
			return $this->rtfText($path);
		}

		return $this->plainText($path, $extension, $mime);
	}

	private function pdfToText(string $path): ?string {
		$binary = $this->binaryFinder->find('pdftotext', $this->settings->getString('pdftotext_path'));
		if ($binary === null) {
			return null;
		}

		// pdftotext can emit tens of megabytes on big manuals. Writing stdout to
		// a temp file (instead of reading a pipe only partially) avoids a pipe
		// deadlock that would otherwise stall a cron run forever.
		$outFile = @tempnam(sys_get_temp_dir(), 'df-pdf');
		$errFile = $outFile !== false ? @tempnam(sys_get_temp_dir(), 'df-pdf-err') : false;
		if ($outFile === false || $errFile === false) {
			if (is_string($outFile)) {
				@unlink($outFile);
			}
			if (is_string($errFile)) {
				@unlink($errFile);
			}
			return null;
		}

		$command = [$binary, '-q', '-l', '40', '-enc', 'UTF-8', $path, '-'];
		$timeout = $this->binaryFinder->find('timeout');
		if ($timeout !== null) {
			array_unshift($command, $timeout, '30');
		}

		try {
			$process = @proc_open($command, [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes);
			if (!is_resource($process)) {
				return null;
			}
			$exitCode = proc_close($process);
			if ($exitCode !== 0) {
				return null;
			}
			$out = @file_get_contents($outFile, false, null, 0, 8388608);
			return is_string($out) && trim($out) !== '' ? $out : null;
		} finally {
			@unlink($outFile);
			@unlink($errFile);
		}
	}

	/**
	 * Best effort PDF text extraction for installations without pdftotext:
	 * inflate content streams and collect string operands of Tj / TJ.
	 */
	private function naivePdfText(string $path): ?string {
		$data = @file_get_contents($path, false, null, 0, 20971520);
		if (!is_string($data) || $data === '') {
			return null;
		}
		$text = [];
		if (preg_match_all('/stream\r?\n(.*?)endstream/s', $data, $matches)) {
			foreach ($matches[1] as $chunk) {
				$chunk = ltrim($chunk, "\r\n");
				$decoded = @gzuncompress($chunk);
				if ($decoded === false) {
					$decoded = @gzinflate($chunk);
				}
				if (!is_string($decoded)) {
					$decoded = $chunk;
				}
				if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|TJ|\'|")/s', $decoded, $strings)) {
					foreach ($strings[1] as $value) {
						$text[] = $this->unescapePdfString($value);
					}
				}
			}
		}
		$result = trim(implode(' ', $text));
		return $result !== '' ? $result : null;
	}

	private function unescapePdfString(string $value): string {
		return preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3})/', static function (array $m): string {
			$code = $m[1];
			return match ($code) {
				'n' => "\n",
				'r' => "\r",
				't' => "\t",
				'b' => '',
				'f' => '',
				'(', ')' => $code,
				'\\' => '\\',
				default => chr(octdec($code) & 0xFF),
			};
		}, $value) ?? $value;
	}

	private function zipText(string $path, string $extension): ?string {
		if (!class_exists(\ZipArchive::class)) {
			return null;
		}
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true) {
			return null;
		}

		$patterns = match ($extension) {
			'docx' => ['#^word/(document|footnotes|endnotes|header\d*|footer\d*)\.xml$#'],
			'xlsx' => ['#^xl/(sharedStrings|worksheets/sheet\d*)\.xml$#'],
			'pptx' => ['#^ppt/(slides/slide\d*|notesSlides/notesSlide\d*)\.xml$#'],
			'odt', 'ods', 'odp' => ['#^content\.xml$#'],
			'epub' => ['#\.(xhtml|html|htm)$#i'],
			default => ['#^word/document\.xml$#', '#^content\.xml$#', '#^xl/sharedStrings\.xml$#'],
		};

		$text = '';
		$read = 0;
		for ($i = 0; $i < $zip->numFiles && $read < self::ZIP_CAP_BYTES; $i++) {
			$stat = $zip->statIndex($i);
			if (!is_array($stat)) {
				continue;
			}
			$entryName = (string)$stat['name'];
			$matched = false;
			foreach ($patterns as $pattern) {
				if (preg_match($pattern, $entryName) === 1) {
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				continue;
			}
			$remaining = self::ZIP_CAP_BYTES - $read;
			$content = $zip->getFromIndex($i, min($remaining, 4194304));
			if (!is_string($content) || $content === '') {
				continue;
			}
			$read += strlen($content);
			$text .= ' ' . html_entity_decode(
				preg_replace('#<[^>]+>#', ' ', $content) ?? $content,
				ENT_QUOTES | ENT_XML1,
				'UTF-8'
			);
		}
		$zip->close();
		return $text !== '' ? $text : null;
	}

	private function legacyOfficeText(string $path): ?string {
		$data = @file_get_contents($path, false, null, 0, 16777216);
		if (!is_string($data) || $data === '') {
			return null;
		}
		$text = [];
		if (preg_match_all('/[\x20-\x7E\r\n\t]{8,}/', $data, $matches)) {
			$text[] = implode(' ', $matches[0]);
		}
		if (preg_match_all('/(?:[\x20-\x7E]\x00){6,}/', $data, $matches)) {
			foreach ($matches[0] as $chunk) {
				$text[] = str_replace("\x00", '', $chunk);
			}
		}
		$result = trim(implode(' ', $text));
		return $result !== '' ? $result : null;
	}

	private function rtfText(string $path): ?string {
		$data = $this->read($path, 4194304);
		if ($data === null) {
			return null;
		}
		$data = preg_replace('/\\\\[a-z]+-?\d* ?/i', ' ', $data) ?? $data;
		$data = str_replace(['{', '}'], ' ', $data);
		return trim($data) !== '' ? $data : null;
	}

	private function plainText(string $path, string $extension, string $mime): ?string {
		$data = $this->read($path, self::TEXT_CAP_BYTES);
		if ($data === null) {
			return null;
		}
		if ($extension === 'html' || $extension === 'htm' || $mime === 'text/html' || $extension === 'xml' || $mime === 'application/xml') {
			$data = preg_replace('#<script\b[^>]*>.*?</script>#is', ' ', $data) ?? $data;
			$data = preg_replace('#<style\b[^>]*>.*?</style>#is', ' ', $data) ?? $data;
			$data = html_entity_decode(preg_replace('#<[^>]+>#', ' ', $data) ?? $data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		return trim($data) !== '' ? $data : null;
	}

	private function read(string $path, int $maxBytes): ?string {
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return null;
		}
		$data = stream_get_contents($handle, $maxBytes);
		fclose($handle);
		return is_string($data) && $data !== '' ? $data : null;
	}


	private function kindFor(string $extension, string $mime): string {
		if (in_array($extension, ['xls', 'xlsx', 'ods', 'csv'], true) || str_contains($mime, 'spreadsheet') || str_contains($mime, 'ms-excel')) {
			return 'sheet';
		}
		if (in_array($extension, ['ppt', 'pptx', 'odp'], true) || str_contains($mime, 'presentation')) {
			return 'slides';
		}
		return 'text';
	}

	public function simhash(string $text): string {
		return SimHash::hash($text);
	}
}
