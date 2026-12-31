<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Trashbin;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\RetentionService;
use OCA\DAV\CalDAV\Schedule\Plugin as SchedulePlugin;
use OCA\DAV\CalDAV\Trashbin\DeletedCalendarObject;
use OCA\DAV\CalDAV\Trashbin\Plugin;
use OCA\DAV\CalDAV\Trashbin\RestoreTarget;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject\Component\VCalendar;
use Test\TestCase;

class PluginTest extends TestCase {
	private Plugin $plugin;
	private Server&MockObject $server;
	private Tree&MockObject $tree;
	private LoggerInterface&MockObject $logger;
	private SchedulePlugin&MockObject $schedulePlugin;

	private const SOURCE_PATH = 'calendars/user/trashbin/objects/42.ics';
	private const RESTORE_PATH = 'calendars/user/trashbin/restore/file';

	protected function setUp(): void {
		parent::setUp();

		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturn('');

		$this->tree = $this->createMock(Tree::class);
		$this->server = $this->createMock(Server::class);
		$this->server->tree = $this->tree;
		$this->server->httpRequest = new Request('MOVE', '/' . self::SOURCE_PATH);
		$this->server->httpResponse = new Response();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->schedulePlugin = $this->createMock(SchedulePlugin::class);
		$this->schedulePlugin->method('getAddressesForPrincipal')->willReturnMap([
			['principals/users/owner', ['mailto:owner@example.com']],
			['principals/users/attendee', ['mailto:attendee@example.com']],
		]);
		$this->server->method('getPlugin')->willReturnMap([
			['caldav-schedule', $this->schedulePlugin],
		]);

		$this->plugin = new Plugin(
			$request,
			$this->createMock(RetentionService::class),
			$this->logger,
		);
		$this->plugin->initialize($this->server);
	}

	private function getDeletedObject(string $principalUri = 'principals/users/owner'): DeletedCalendarObject {
		return new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Team meeting\r\nORGANIZER:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => $principalUri,
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
	}

	public function testRestoreEmitsCalendarObjectChangeAsNew(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $this->getDeletedObject()],
		]);

		$emitted = null;
		$emittedUid = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emitted, &$emittedUid): bool {
				$emitted = $args;
				// the plugin destroys the VCalendar afterwards like Sabre does
				$emittedUid = (string)$args[2]->VEVENT->UID;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertNotNull($emitted);
		$this->assertSame($this->server->httpRequest, $emitted[0]);
		$this->assertSame($this->server->httpResponse, $emitted[1]);
		$this->assertInstanceOf(VCalendar::class, $emitted[2]);
		$this->assertSame('calendars/owner/personal', $emitted[3]);
		$this->assertTrue($emitted[5]);
		$this->assertSame('event-1', $emittedUid);
	}

	public function testOrganizerRestoreBumpsSequence(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $this->getDeletedObject()],
		]);

		$emittedSequence = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emittedSequence): bool {
				$emittedSequence = (string)$args[2]->VEVENT->SEQUENCE;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertSame('6', $emittedSequence); // stored 4, CANCEL carried 5: the restore must clear it
	}

	public function testOrganizerRestoreBumpsEveryComponentToTheSeriesRevision(): void {
		// The master carries SEQUENCE:4 while a recurrence exception has no
		// SEQUENCE of its own: bumping each component independently would
		// stamp the exception 1, older than the CANCEL's 5. All components
		// share the series revision instead.
		$object = new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Team meeting\r\nORGANIZER:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:event-1\r\nRECURRENCE-ID:20260108T100000Z\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260108T140000Z\r\nDTEND:20260108T150000Z\r\nSUMMARY:Team meeting (moved)\r\nORGANIZER:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $object],
		]);

		$emittedSequences = [];
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emittedSequences): bool {
				foreach ($args[2]->select('VEVENT') as $component) {
					$emittedSequences[] = (string)$component->SEQUENCE;
				}
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertSame(['6', '6'], $emittedSequences);
	}

	public function testOrganizerRestoreBumpsSequenceWithUppercaseMailto(): void {
		$object = new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Team meeting\r\nORGANIZER:MAILTO:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $object],
		]);

		$emittedSequence = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emittedSequence): bool {
				$emittedSequence = (string)$args[2]->VEVENT->SEQUENCE;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertSame('6', $emittedSequence); // stored 4, CANCEL carried 5: the restore must clear it
	}

	public function testRestoreWithUriTypedOrganizerDoesNotFail(): void {
		$object = new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:task-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nSUMMARY:Task\r\nORGANIZER;VALUE=URI:mailto:owner@example.com\r\nATTENDEE:mailto:attendee@example.com\r\nEND:VTODO\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $object],
		]);

		$emittedSequence = null;
		$emittedOrganizer = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emittedSequence, &$emittedOrganizer): bool {
				$emittedSequence = (string)$args[2]->VTODO->SEQUENCE;
				$emittedOrganizer = $args[2]->VTODO->ORGANIZER;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertSame('6', $emittedSequence); // stored 4, CANCEL carried 5: the restore must clear it
		$this->assertInstanceOf(\Sabre\VObject\Property\ICalendar\CalAddress::class, $emittedOrganizer);
		$this->assertSame('mailto:owner@example.com', $emittedOrganizer->getNormalizedValue());
	}

	public function testRestorePreservesMultiValueAttendeeParameters(): void {
		$object = new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:task-1\r\nDTSTAMP:20260101T000000Z\r\nSEQUENCE:4\r\nSUMMARY:Task\r\nORGANIZER;VALUE=URI:mailto:owner@example.com\r\nATTENDEE;VALUE=URI;PARTSTAT=DELEGATED;DELEGATED-TO=\"mailto:alice@example.com\",\"mailto:bob@example.com\":mailto:chris@example.com\r\nEND:VTODO\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'personal',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $object],
		]);

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		// the persisted payload must reparse with both delegate addresses
		$vCal = \Sabre\VObject\Reader::read($object->get());
		$this->assertSame(
			['mailto:alice@example.com', 'mailto:bob@example.com'],
			$vCal->VTODO->ATTENDEE['DELEGATED-TO']->getParts(),
		);
		$this->assertInstanceOf(
			\Sabre\VObject\Property\ICalendar\CalAddress::class,
			$vCal->VTODO->ATTENDEE,
		);
		$vCal->destroy();
	}

	public function testAttendeeRestoreKeepsOrganizerSequence(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $this->getDeletedObject('principals/users/attendee')],
		]);

		$emittedSequence = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emittedSequence): bool {
				$emittedSequence = (string)$args[2]->VEVENT->SEQUENCE;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertSame('4', $emittedSequence);
	}

	public function testRestoreUsesSourceCalendarUriForSharedCalendar(): void {
		$object = new DeletedCalendarObject(
			'42.ics',
			[
				'id' => 42,
				'uri' => 'event-deleted.ics',
				'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Team meeting\r\nORGANIZER:mailto:owner@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
				'calendarid' => 7,
				'calendaruri' => 'team_shared_by_alice',
				'sourcecalendaruri' => 'team',
				'calendarprincipaluri' => 'principals/users/owner',
				'etag' => '"abc"',
				'size' => 200,
				'deleted_at' => 1700000000,
			],
			'principals/users/user',
			$this->createMock(CalDavBackend::class),
		);
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			[self::SOURCE_PATH, $object],
		]);

		$emitted = null;
		$this->server->expects($this->once())
			->method('emit')
			->with('calendarObjectChange')
			->willReturnCallback(function (string $event, array $args) use (&$emitted): bool {
				$emitted = $args;
				return true;
			});

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);

		$this->assertNotNull($emitted);
		$this->assertSame('calendars/owner/team', $emitted[3]);
	}

	public function testRestoreEmitsNothingForRegularMove(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/other', $this->createMock(INode::class)],
			[self::SOURCE_PATH, $this->getDeletedObject()],
		]);

		$this->server->expects($this->never())->method('emit');

		$this->plugin->beforeMove(self::SOURCE_PATH, 'calendars/user/other/event.ics');
		$this->plugin->afterMove(self::SOURCE_PATH, 'calendars/user/other/event.ics');
	}

	public function testRestoreEmitsNothingForNonTrashbinSource(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
			['calendars/user/personal/event.ics', $this->createMock(INode::class)],
		]);

		$this->server->expects($this->never())->method('emit');

		$this->plugin->beforeMove('calendars/user/personal/event.ics', self::RESTORE_PATH);
		$this->plugin->afterMove('calendars/user/personal/event.ics', self::RESTORE_PATH);
	}

	public function testAfterMoveWithoutBeforeMoveDoesNothing(): void {
		$this->server->expects($this->never())->method('emit');
		$this->tree->expects($this->never())->method('getNodeForPath');

		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);
	}

	public function testRestoreDoesNotBreakWhenSourceGone(): void {
		$this->tree->method('getNodeForPath')->willReturnMap([
			['calendars/user/trashbin/restore', new RestoreTarget()],
		]);

		$this->server->expects($this->never())->method('emit');

		$this->plugin->beforeMove(self::SOURCE_PATH, self::RESTORE_PATH);
		$this->plugin->afterMove(self::SOURCE_PATH, self::RESTORE_PATH);
	}
}
