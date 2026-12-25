<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Trashbin;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Trashbin\DeletedCalendarObject;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DeletedCalendarObjectTest extends TestCase {
	private CalDavBackend&MockObject $calDavBackend;

	private const DATA = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Team meeting\r\nORGANIZER:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

	private const BUMPED_DATA = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTAMP:20261222T000000Z\r\nSEQUENCE:5\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Team meeting\r\nORGANIZER:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

	protected function setUp(): void {
		parent::setUp();
		$this->calDavBackend = $this->createMock(CalDavBackend::class);
	}

	private function getDeletedObject(): DeletedCalendarObject {
		return new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => self::DATA,
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/owner',
			$this->calDavBackend,
		);
	}

	public function testRestoreWithoutRestoredDataPassesNull(): void {
		$object = $this->getDeletedObject();

		$this->calDavBackend->expects($this->once())
			->method('restoreCalendarObject')
			->willReturnCallback(function (array $objectData, ?string $calendarData): void {
				$this->assertNull($calendarData);
			});

		$object->restore();
	}

	public function testRestoreWritesRestoredData(): void {
		$object = $this->getDeletedObject();
		$object->setRestoredData(self::BUMPED_DATA);

		$this->calDavBackend->expects($this->once())
			->method('restoreCalendarObject')
			->willReturnCallback(function (array $objectData, ?string $calendarData): void {
				$this->assertSame(self::BUMPED_DATA, $calendarData);
				$this->assertSame(self::BUMPED_DATA, $objectData['calendardata']);
			});

		$object->restore();
		$this->assertSame(self::BUMPED_DATA, $object->get());
	}
}
