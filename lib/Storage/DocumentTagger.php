<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

use OCA\Epistola\Support\BusyDatabase;
use OCP\Files\File;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;

/**
 * Tags every generated document, so Nextcloud's own retention, access control
 * and approval act on them (ADR 0009): `epistola` on all, and
 * `epistola:<catalog>/<template>` naming where it came from.
 */
class DocumentTagger {
	public const TAG = 'epistola';

	public function __construct(
		private readonly ISystemTagManager $tags,
		private readonly ISystemTagObjectMapper $mapper,
		private readonly BusyDatabase $database,
	) {
	}

	public function tag(File $file, string $catalogKey, string $templateKey): void {
		$this->database->retry(function () use ($file, $catalogKey, $templateKey): void {
			$ids = [];
			foreach ([self::TAG, self::TAG . ':' . $catalogKey . '/' . $templateKey] as $name) {
				$ids[] = $this->tagId($name);
			}
			$this->mapper->assignTags((string)$file->getId(), 'files', $ids);
		});
	}

	/** Whether it has the tag every generated document gets. */
	public function isTagged(File $file): bool {
		try {
			return $this->mapper->haveTag((string)$file->getId(), 'files', $this->tags->getTag(self::TAG, true, true)->getId());
		} catch (TagNotFoundException) {
			return false;
		}
	}

	private function tagId(string $name): string {
		try {
			return $this->tags->getTag($name, true, true)->getId();
		} catch (TagNotFoundException) {
			try {
				return $this->tags->createTag($name, true, true)->getId();
			} catch (TagAlreadyExistsException) {
				// Another collector created it in between.
				return $this->tags->getTag($name, true, true)->getId();
			}
		}
	}
}
