<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Storage;

use OCA\Epistola\Storage\DocumentWriter;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use PHPUnit\Framework\TestCase;

final class DocumentWriterTest extends TestCase {
	private const PDF = '%PDF-1.7 the whole letter';

	/** @var array<string, string> */
	private array $files = [];

	/** A folder that, as Nextcloud does, keeps the first [keeps] bytes and calls it a success. */
	private function folder(int $free, ?int $keeps = null, ?\Exception $failure = null): Folder {
		$folder = $this->createStub(Folder::class);
		$folder->method('getFreeSpace')->willReturn($free);
		$folder->method('nodeExists')->willReturnCallback(fn (string $name): bool => isset($this->files[$name]));
		$node = function (string $name): File {
			$file = $this->createStub(File::class);
			$file->method('getSize')->willReturnCallback(fn (): int => strlen($this->files[$name]));
			$file->method('delete')->willReturnCallback(function () use ($name): void {
				unset($this->files[$name]);
			});
			return $file;
		};
		$folder->method('get')->willReturnCallback($node);
		$folder->method('newFile')->willReturnCallback(function (string $name, $content) use ($node, $keeps, $failure): File {
			$this->files[$name] = (string)stream_get_contents($content, $keeps ?? -1);
			fclose($content);
			if ($failure !== null) {
				throw $failure;
			}
			return $node($name);
		});
		return $folder;
	}

	private function write(Folder $folder): void {
		$stream = fopen('php://temp', 'r+b');
		fwrite($stream, self::PDF);
		rewind($stream);
		(new DocumentWriter($this->createStub(IRootFolder::class)))->write($folder, 'letter.pdf', $stream);
	}

	public function testAWholeDocumentIsWritten(): void {
		foreach ([\OCP\Files\FileInfo::SPACE_UNLIMITED, strlen(self::PDF)] as $free) {
			$this->write($this->folder($free));
			$this->assertSame(['letter.pdf' => self::PDF], $this->files);
		}
	}

	public function testADocumentThatDoesNotFitIsNotStarted(): void {
		try {
			$this->write($this->folder(strlen(self::PDF) - 1));
			$this->fail('It was written');
		} catch (NotEnoughSpaceException) {
			$this->assertSame([], $this->files);
		}
	}

	public function testADocumentTheStorageKeptInPartIsRemovedAgain(): void {
		try {
			$this->write($this->folder(-2, keeps: 10));
			$this->fail('A part passed for the whole');
		} catch (\RuntimeException) {
			$this->assertSame([], $this->files);
		}
	}

	public function testAWriteThatFailsHalfwayLeavesNothing(): void {
		try {
			$this->write($this->folder(-2, keeps: 10, failure: new \LogicException('disk full')));
			$this->fail('No failure');
		} catch (\LogicException) {
			$this->assertSame([], $this->files);
		}
	}

	public function testAFolderIsFullWhenLessThanAMegabyteIsLeft(): void {
		$writer = new DocumentWriter($this->createStub(IRootFolder::class));
		foreach ([-3 => false, 0 => true, 1024 * 1024 - 1 => true, 1024 * 1024 => false] as $free => $full) {
			$this->assertSame($full, $writer->isFull($this->folder($free)), (string)$free);
		}
	}
}
