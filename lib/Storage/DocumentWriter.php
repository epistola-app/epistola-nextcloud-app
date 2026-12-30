<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IUser;

/** Writes a generated document into a user's files. */
class DocumentWriter {
	/** Less room than this counts as full: a document's size is not known until it exists. */
	private const MIN_FREE_BYTES = 1024 * 1024;

	public function __construct(
		private readonly IRootFolder $rootFolder,
	) {
	}

	/**
	 * The folder a document goes to: the one the user chose, or their home folder
	 * when that one is gone or no longer writable. A document is never dropped
	 * because a folder was moved or deleted.
	 */
	public function targetFolder(IUser $user, int $folderId): Folder {
		$home = $this->rootFolder->getUserFolder($user->getUID());
		$chosen = $home->getFirstNodeById($folderId);
		if ($chosen instanceof Folder && $chosen->isCreatable()) {
			return $chosen;
		}
		return $home;
	}

	/** A folder the user chose, if it is theirs to write in. */
	public function chosenFolder(IUser $user, int $folderId): ?Folder {
		$chosen = $this->rootFolder->getUserFolder($user->getUID())->getFirstNodeById($folderId);
		return $chosen instanceof Folder && $chosen->isCreatable() ? $chosen : null;
	}

	/** Whether the folder has no room for a new document. Negative free space is unlimited or unknown. */
	public function isFull(Folder $folder): bool {
		$free = $folder->getFreeSpace();
		return $free >= 0 && $free < self::MIN_FREE_BYTES;
	}

	public function homeFolder(IUser $user): Folder {
		return $this->rootFolder->getUserFolder($user->getUID());
	}

	public function find(Folder $folder, string $name): ?File {
		try {
			$node = $folder->get($name);
		} catch (NotFoundException) {
			return null;
		}
		return $node instanceof File ? $node : null;
	}

	/**
	 * Writes the whole document or leaves nothing. Nextcloud keeps what it managed
	 * to write when a quota or a disk fills up halfway, and calls that a success;
	 * the next run would then take the half document for a delivered one.
	 *
	 * @param resource $content a seekable stream
	 * @throws NotEnoughSpaceException
	 * @throws NotPermittedException
	 */
	public function write(Folder $folder, string $name, $content): File {
		$size = fstat($content)['size'] ?? 0;
		$free = $folder->getFreeSpace();
		// Negative means unlimited or unknown.
		if ($free >= 0 && $free < $size) {
			throw new NotEnoughSpaceException();
		}
		try {
			$file = $folder->newFile($name, $content);
			if ($file->getSize() < $size) {
				throw new \RuntimeException('The storage kept only part of a document');
			}
			return $file;
		} catch (\Throwable $e) {
			// The caller checked that no file had this name, so this one is ours.
			if ($folder->nodeExists($name)) {
				$folder->get($name)->delete();
			}
			throw $e;
		}
	}

	/**
	 * Makes a file that was perhaps written halfway whole.
	 *
	 * @param resource $content a seekable stream
	 */
	public function complete(File $file, $content): File {
		$size = fstat($content)['size'] ?? 0;
		if ($file->getSize() !== $size) {
			$file->putContent($content);
			if ($file->getSize() < $size) {
				throw new \RuntimeException('The storage kept only part of a document');
			}
		}
		return $file;
	}

	/** The path the user sees, relative to their home folder. */
	public function displayPath(IUser $user, Folder $folder): string {
		$relative = $this->rootFolder->getUserFolder($user->getUID())->getRelativePath($folder->getPath());
		return $relative === null || $relative === '' ? '/' : $relative;
	}
}
