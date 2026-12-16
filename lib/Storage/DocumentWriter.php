<?php

declare(strict_types=1);

namespace OCA\Epistola\Storage;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IUser;

/** Writes a generated document into a user's files. */
class DocumentWriter {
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

	public function homeFolder(IUser $user): Folder {
		return $this->rootFolder->getUserFolder($user->getUID());
	}

	public function exists(Folder $folder, string $name): bool {
		return $folder->nodeExists($name);
	}

	/**
	 * @param resource $content
	 * @throws NotPermittedException
	 */
	public function write(Folder $folder, string $name, $content): File {
		return $folder->newFile($name, $content);
	}

	/** The path the user sees, relative to their home folder. */
	public function displayPath(IUser $user, Folder $folder): string {
		$relative = $this->rootFolder->getUserFolder($user->getUID())->getRelativePath($folder->getPath());
		return $relative === null || $relative === '' ? '/' : $relative;
	}
}
