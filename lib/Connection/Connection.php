<?php

declare(strict_types=1);

namespace OCA\Epistola\Connection;

/**
 * One Epistola application: where it lives, which tenant, its key, and the
 * environment its templates are selected in (ADR 0005).
 *
 * Everything the app does is keyed by [id]. The first release configures one
 * connection, but nothing may rely on that.
 */
final readonly class Connection {
	/** Short, because it travels in every sealed destination (ADR 0004). */
	public const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,15}$/';

	public function __construct(
		public string $id,
		public string $label,
		public string $baseUrl,
		public string $tenant,
		#[\SensitiveParameter]
		private string $apiKey,
		public ?string $environment,
		public OrganisationDetails $organisation,
		public bool $deleteAfterDownload = true,
		/** Show Epistola's form inside Nextcloud, where Epistola allows it; else send people to it (ADR 0007). */
		public bool $formInNextcloud = true,
	) {
		if (preg_match(self::ID_PATTERN, $id) !== 1) {
			throw new InvalidConnection('A connection id is 1 to 16 lowercase letters, digits and dashes.');
		}
		if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#', $baseUrl)) {
			throw new InvalidConnection('The Epistola URL must be an absolute http(s) URL.');
		}
		if ($tenant === '') {
			throw new InvalidConnection('The tenant is required.');
		}
	}

	/** The API's base address, without a trailing slash: `https://epistola.example/api`. */
	public function apiBase(): string {
		return rtrim($this->baseUrl, '/');
	}

	public function isComplete(): bool {
		return $this->apiKey !== '';
	}

	/** Not a public property: whatever dumps this object, such as a log, must not show it. */
	public function apiKey(): string {
		return $this->apiKey;
	}

	public function withApiKey(#[\SensitiveParameter] string $apiKey): self {
		return new self($this->id, $this->label, $this->baseUrl, $this->tenant, $apiKey, $this->environment, $this->organisation, $this->deleteAfterDownload, $this->formInNextcloud);
	}
}
