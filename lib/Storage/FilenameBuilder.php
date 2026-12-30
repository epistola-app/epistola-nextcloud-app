<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

/**
 * Names generated documents.
 *
 * The name asked of Epistola at submission reads well: template, recipient, date.
 * The name written carries the end of Epistola's request id as well, so a result
 * delivered twice lands on the same file, and two documents that would read alike
 * are told apart (ADR 0003). The end, because the id is a UUIDv7: its first eight
 * characters are the clock, and the same for every document of about a minute.
 */
final class FilenameBuilder {
	private const MAX_BASENAME = 150;

	public static function forRequest(string $templateName, ?string $recipientName, \DateTimeInterface $date): string {
		$parts = array_filter([$templateName, $recipientName, $date->format('Y-m-d')], static fn (?string $p): bool => $p !== null && trim($p) !== '');
		return self::clean(implode(' - ', $parts)) . '.pdf';
	}

	public static function forResult(?string $requestedName, string $requestId, string $templateKey): string {
		$base = $requestedName !== null && $requestedName !== '' ? preg_replace('/\.pdf$/i', '', $requestedName) : $templateKey;
		return self::clean((string)$base) . self::ending($requestId);
	}

	/** How the name of the document of a request ends, whatever it starts with. */
	public static function ending(string $requestId): string {
		return ' (' . substr(str_replace('-', '', $requestId), -12) . ').pdf';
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
