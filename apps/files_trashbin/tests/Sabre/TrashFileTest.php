<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\Sabre;

use OCA\Files_Trashbin\Sabre\TrashFile;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Files\ForbiddenException;
use OCP\Files\Storage\IStorage;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Test\TestCase;

class TrashFileTest extends TestCase {
	private const DELETED_TIME = 1730000000;

	private function buildFile(string $internalPath, IStorage $storage): TrashFile {
		$item = $this->createMock(ITrashItem::class);
		$item->method('getInternalPath')
			->willReturn($internalPath);
		$item->method('getDeletedTime')
			->willReturn(self::DELETED_TIME);
		$item->method('getStorage')
			->willReturn($storage);

		return new TrashFile(
			$this->createMock(ITrashManager::class),
			$item,
		);
	}

	public function testGetOpensStoredFile(): void {
		$internalPath = 'files_trashbin/files/some file.txt';
		$stream = fopen('php://memory', 'rb');

		$storage = $this->createMock(IStorage::class);
		$storage->expects($this->once())
			->method('fopen')
			->with($internalPath . '.d' . self::DELETED_TIME, 'rb')
			->willReturn($stream);

		$this->assertSame($stream, $this->buildFile($internalPath, $storage)->get());
	}

	public function testGetOpensLongFilenameWithoutRetruncatingPath(): void {
		// >250 bytes once the `files_trashbin/files/` prefix and the `.d<ts>`
		// suffix are appended — the multibyte-heavy case from #68185
		$internalPath = 'files_trashbin/files/' . str_repeat('д', 120);
		$stream = fopen('php://memory', 'rb');

		$storage = $this->createMock(IStorage::class);
		$storage->expects($this->once())
			->method('fopen')
			->with($internalPath . '.d' . self::DELETED_TIME, 'rb')
			->willReturn($stream);

		$this->assertSame($stream, $this->buildFile($internalPath, $storage)->get());
	}

	public function testGetThrowsNotFoundWhenFileIsMissing(): void {
		$internalPath = 'files_trashbin/files/gone.txt';

		$storage = $this->createMock(IStorage::class);
		$storage->method('fopen')
			->willReturn(false);

		$this->expectException(NotFound::class);
		$this->buildFile($internalPath, $storage)->get();
	}

	public function testGetThrowsForbiddenOnForbiddenException(): void {
		$internalPath = 'files_trashbin/files/secret.txt';

		$storage = $this->createMock(IStorage::class);
		$storage->method('fopen')
			->willThrowException(new ForbiddenException('', false));

		$this->expectException(Forbidden::class);
		$this->buildFile($internalPath, $storage)->get();
	}
}
