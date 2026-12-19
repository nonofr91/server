<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Blurhash\Listener;

use OC\Blurhash\Listener\GenerateBlurhashMetadata;
use OC\Files\Node\File;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\FilesMetadata\Event\MetadataBackgroundEvent;
use OCP\FilesMetadata\Model\IFilesMetadata;
use OCP\IPreview;
use Test\TestCase;

class GenerateBlurhashMetadataTest extends TestCase {
	private IPreview $preview;
	private GenerateBlurhashMetadata $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->preview = $this->createMock(IPreview::class);
		$this->listener = new GenerateBlurhashMetadata($this->preview);
	}

	private function imageFile(string $etag = 'etag-1'): File {
		$file = $this->createMock(File::class);
		$file->method('getEtag')->willReturn($etag);
		$file->method('getMimetype')->willReturn('image/jpeg');
		return $file;
	}

	private function eventFor(File $file, ?IFilesMetadata $metadata = null): MetadataBackgroundEvent {
		$metadata ??= $this->createMock(IFilesMetadata::class);
		$metadata->method('getEtag')->willReturn('old-etag');
		return new MetadataBackgroundEvent($file, $metadata);
	}

	public function testSkipsFileWhenNoPreviewProviderHandlesIt(): void {
		$file = $this->imageFile();
		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('getEtag')->willReturn('old-etag');
		// a corrupt or unreadable image reaches the metadata refresh like any
		// other file; getPreview() throws NotFoundException for it
		$metadata->expects($this->never())->method('setString');

		$this->preview->method('isAvailable')->willReturn(true);
		$this->preview->method('getPreview')
			->willThrowException(new NotFoundException('No provider successfully handled the preview generation'));

		$this->listener->handle($this->eventFor($file, $metadata));
	}

	public function testGeneratesBlurhashFromPreview(): void {
		// 2x2 opaque PNG
		$png = base64_decode(
			'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACAQMAAABIeJ9nAAAAA1BMVEX/AAAZ4gk3AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC'
		);
		$previewFile = $this->createMock(ISimpleFile::class);
		$previewFile->method('getContent')->willReturn($png);

		$file = $this->imageFile();
		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('getEtag')->willReturn('old-etag');
		$metadata->expects($this->once())->method('setString')
			->with('blurhash', $this->isType('string'))
			->willReturnSelf();
		$metadata->expects($this->once())->method('setEtag')
			->with('blurhash', 'etag-1')
			->willReturnSelf();

		$this->preview->method('isAvailable')->willReturn(true);
		$this->preview->method('getPreview')->willReturn($previewFile);

		$this->listener->handle($this->eventFor($file, $metadata));
	}

	public function testSkipsNonImageFiles(): void {
		$file = $this->createMock(File::class);
		$file->method('getEtag')->willReturn('etag-1');
		$file->method('getMimetype')->willReturn('text/plain');

		$this->preview->expects($this->never())->method('getPreview');

		$this->listener->handle($this->eventFor($file));
	}
}
