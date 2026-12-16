<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

/**
 * Names generated documents.
 *
 * The name asked of Epistola at submission reads well: template, recipient, date.
 * The name written carries the start of Epistola's request id as well, so a
 * result delivered twice lands on the same file, and two documents that would
 * read alike never overwrite each other (ADR 0003).
 */
final class FilenameBuilder {
	private const MAX_BASENAME = 150;

	public static function forRequest(string $templateName, ?string $recipientName, \DateTimeInterface $date): string {
		$parts = array_filter([$templateName, $recipientName, $date->format('Y-m-d')], static fn (?string $p): bool => $p !== null && trim($p) !== '');
		return self::clean(implode(' - ', $parts)) . '.pdf';
	}

	public static function forResult(?string $requestedName, string $requestId, string $templateKey): string {
		$base = $requestedName !== null && $requestedName !== '' ? preg_replace('/\.pdf$/i', '', $requestedName) : $templateKey;
		$suffix = ' (' . substr(str_replace('-', '', $requestId), 0, 8) . ')';
		return self::clean((string)$base) . $suffix . '.pdf';
	}

	private static function clean(string $name): string {
		// Characters Nextcloud or common file systems refuse, and control characters.
		$name = (string)preg_replace('#[\\\\/:*?"<>|\x00-\x1F\x7F]+#u', ' ', $name);
		$name = trim((string)preg_replace('/\s+/u', ' ', $name), " .\t\n\r");
		if ($name === '') {
			$name = 'document';
		}
		return mb_substr($name, 0, self::MAX_BASENAME);
	}
}
