<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Trashbin;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use OCA\DAV\CalDAV\Calendar;
use OCA\DAV\CalDAV\RetentionService;
use OCA\DAV\CalDAV\Schedule\Plugin as SchedulePlugin;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Plugin as CalDAVPlugin;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\Uri;
use Sabre\VObject\Document;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;
use function array_slice;
use function implode;

class Plugin extends ServerPlugin {
	public const PROPERTY_DELETED_AT = '{http://nextcloud.com/ns}deleted-at';
	public const PROPERTY_CALENDAR_URI = '{http://nextcloud.com/ns}calendar-uri';
	public const PROPERTY_SOURCE_CALENDAR_URI = '{http://nextcloud.com/ns}source-calendar-uri';
	public const PROPERTY_CALENDAR_OWNER_PRINCIPAL_URI = '{http://nextcloud.com/ns}calendar-owner-principal-uri';
	public const PROPERTY_RETENTION_DURATION = '{http://nextcloud.com/ns}trash-bin-retention-duration';
	public const PROPERTY_DELEGATOR = '{http://nextcloud.com/ns}delegator';

	/** @var bool */
	private $disableTrashbin;

	/** @var Server */
	private $server;

	private ?DeletedCalendarObject $restoredObject = null;

	public function __construct(
		IRequest $request,
		private RetentionService $retentionService,
		private LoggerInterface $logger,
	) {
		$this->disableTrashbin = $request->getHeader('X-NC-CalDAV-No-Trashbin') === '1';
	}

	#[\Override]
	public function initialize(Server $server): void {
		$this->server = $server;
		$server->on('beforeMethod:*', [$this, 'beforeMethod']);
		$server->on('propFind', Closure::fromCallable([$this, 'propFind']));
		$server->on('beforeMove', [$this, 'beforeMove']);
		$server->on('afterMove', [$this, 'afterMove']);
	}

	public function beforeMethod(RequestInterface $request, ResponseInterface $response): void {
		if (!$this->disableTrashbin) {
			return;
		}

		$path = $request->getPath();
		$pathParts = explode('/', ltrim($path, '/'));
		if (\count($pathParts) < 3) {
			// We are looking for a path like calendars/username/calendarname
			return;
		}

		// $calendarPath will look like calendars/username/calendarname
		$calendarPath = implode(
			'/',
			array_slice($pathParts, 0, 3)
		);
		try {
			$calendar = $this->server->tree->getNodeForPath($calendarPath);
			if (!($calendar instanceof Calendar)) {
				// This is odd
				return;
			}

			/** @var Calendar $calendar */
			$calendar->disableTrashbin();
		} catch (NotFound $ex) {
			return;
		}
	}

	/**
	 * A trashbin restore is a MOVE into the virtual 'restore' collection.
	 * Remember the source object so scheduling messages can be sent once the
	 * move completed. The object is only looked up here because it is gone
	 * from its source path by the time afterMove fires.
	 */
	public function beforeMove(string $sourcePath, string $destinationPath): void {
		$this->restoredObject = null;
		try {
			[$destinationDir] = Uri\split($destinationPath);
			$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
			if (!$destinationParent instanceof RestoreTarget) {
				return;
			}
			$sourceNode = $this->server->tree->getNodeForPath($sourcePath);
			if ($sourceNode instanceof DeletedCalendarObject) {
				$this->restoredObject = $sourceNode;
				try {
					$restoredData = $this->bumpSchedulingRevision($sourceNode);
					if ($restoredData !== null) {
						// The MOVE-into-restore persists through this same
						// node instance: sabre's Tree caches nodes by path,
						// so moveInto resolves the object mutated here.
						$sourceNode->setRestoredData($restoredData);
					}
				} catch (\Throwable $e) {
					// preparing scheduling metadata must never break the
					// restore itself; the event goes back un-notified
					$this->logger->warning('Could not prepare scheduling data for restored calendar object: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
		} catch (NotFound) {
		}
	}

	/**
	 * Attendees were sent a CANCEL carrying this object's sequence when it
	 * was deleted; an invitation re-sent with the same sequence can be
	 * discarded as an already seen revision. When the restored copy belongs
	 * to the organizer, bump SEQUENCE and DTSTAMP so the restore is
	 * recognisably newer than the cancellation. An attendee's copy is left
	 * untouched: the sequence identifies the organizer's revision and only
	 * they may advance it.
	 */
	private function bumpSchedulingRevision(DeletedCalendarObject $node): ?string {
		if (!$this->isOrganizerRevision($node)) {
			return null;
		}
		try {
			$vCal = Reader::read($node->get());
		} catch (ParseException) {
			return null;
		}
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		// Every component of a series shares the organizer's revision:
		// recurrence exceptions without their own SEQUENCE must land on the
		// same value as the master, not restart at 1.
		$maxSequence = 0;
		$schedulingComponents = [];
		foreach ($vCal->getComponents() as $component) {
			if (!isset($component->ORGANIZER) && !isset($component->ATTENDEE)) {
				continue;
			}
			$schedulingComponents[] = $component;
			$sequence = isset($component->SEQUENCE) ? (int)$component->SEQUENCE->getValue() : 0;
			$maxSequence = max($maxSequence, $sequence);
		}
		if ($schedulingComponents === []) {
			$vCal->destroy();
			return null;
		}
		// The deletion already notified attendees with a CANCEL carrying
		// the stored revision + 1: the restore must clear that sequence,
		// not just equal it, or clients comparing by sequence alone would
		// discard the re-invitation as an already seen revision.
		$targetSequence = $maxSequence + 2;
		foreach ($schedulingComponents as $component) {
			$component->{'SEQUENCE'} = $targetSequence;
			if (isset($component->DTSTAMP)) {
				$component->DTSTAMP->setDateTime($now);
			}
		}
		$this->normalizeCalAddresses($vCal);
		$data = $vCal->serialize();
		$vCal->destroy();
		return $data;
	}

	/**
	 * Sabre's scheduling broker reads organizer and attendee addresses
	 * through getNormalizedValue(), which only exists on CalAddress
	 * properties. An imported item can declare them with an explicit
	 * VALUE=URI, parsed as plain URI properties; convert those back to
	 * CalAddress so scheduling can process the object.
	 */
	private function normalizeCalAddresses(Document $vCal): void {
		foreach ($vCal->getComponents() as $component) {
			foreach (['ORGANIZER', 'ATTENDEE'] as $propName) {
				foreach ($component->select($propName) as $property) {
					if ($property instanceof \Sabre\VObject\Property\ICalendar\CalAddress) {
						continue;
					}
					$parameters = [];
					foreach ($property->parameters() as $name => $parameter) {
						// keep every parameter but VALUE: retaining VALUE=URI
						// would parse the property back as URI next time
						if (strtoupper((string)$name) !== 'VALUE') {
							$parameters[$name] = $parameter->getParts();
						}
					}
					$component->remove($property);
					$component->add($propName, $property->getValue(), $parameters);
				}
			}
		}
	}

	/**
	 * Whether the restored copy is the organizer's own: the object carries
	 * the revision the organizer issued, so only their copy may advance it.
	 */
	private function isOrganizerRevision(DeletedCalendarObject $node): bool {
		$principalUri = $node->getCalendarPrincipalUri();
		if ($principalUri === null) {
			return false;
		}
		try {
			$vCal = Reader::read($node->get());
		} catch (ParseException) {
			return false;
		}
		$organizer = null;
		foreach ($vCal->getComponents() as $component) {
			if (isset($component->ORGANIZER)) {
				// only CalAddress properties can be normalized; an imported
				// item may declare ORGANIZER with an explicit VALUE=URI
				$property = $component->ORGANIZER;
				$organizer = $property instanceof \Sabre\VObject\Property\ICalendar\CalAddress
					? $property->getNormalizedValue()
					: $property->getValue();
				break;
			}
		}
		$vCal->destroy();
		if ($organizer === null) {
			return false;
		}
		$schedulePlugin = $this->server->getPlugin('caldav-schedule');
		if (!$schedulePlugin instanceof SchedulePlugin) {
			return false;
		}
		return in_array($organizer, $schedulePlugin->getAddressesForPrincipal($principalUri), true);
	}

	/**
	 * Restoring an object bypasses the PUT pipeline, so the scheduling
	 * plugin would never see it and attendees would not be notified that
	 * the event exists again. Emit a calendarObjectChange as if the object
	 * had just been created.
	 */
	public function afterMove(string $sourcePath, string $destinationPath): void {
		$restoredObject = $this->restoredObject;
		$this->restoredObject = null;
		if ($restoredObject === null) {
			return;
		}

		try {
			$vCal = Reader::read($restoredObject->get());
			$this->normalizeCalAddresses($vCal);
			$principalUri = $restoredObject->getCalendarPrincipalUri();
			if ($principalUri !== null) {
				[, $principalName] = Uri\split($principalUri);
				// The trashbin carries a display alias for shared or delegated
				// calendars (e.g. team_shared_by_alice); scheduling resolves the
				// calendar by its real URI under the owner's home.
				$calendarPath = implode('/', [CalDAVPlugin::CALENDAR_ROOT, $principalName, $restoredObject->getSourceCalendarUri()]);

				// Unlike the PUT pipeline, $modified annotations written by
				// processICalendarChange (SCHEDULE-STATUS parameters) are not
				// re-persisted here: delivery status is transient and the
				// restored organizer copy intentionally mirrors a client PUT.
				$modified = false;
				$this->server->emit('calendarObjectChange', [
					$this->server->httpRequest,
					$this->server->httpResponse,
					$vCal,
					$calendarPath,
					&$modified,
					true,
				]);
			}
			$vCal->destroy();

			// calendarObjectChange may queue REPLY messages that are normally
			// flushed on afterWriteContent/afterCreateFile, which a MOVE never
			// triggers
			$schedulePlugin = $this->server->getPlugin('caldav-schedule');
			if ($schedulePlugin instanceof SchedulePlugin) {
				$schedulePlugin->dispatchSchedulingResponses($sourcePath);
			}
		} catch (ParseException $e) {
			$this->logger->warning('Could not parse restored calendar object for scheduling: ' . $e->getMessage(), ['exception' => $e]);
		} catch (\Throwable $e) {
			// The restore itself already succeeded, a scheduling failure must
			// not turn this MOVE into an error response
			$this->logger->warning('Could not send scheduling messages for restored calendar object: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	private function propFind(
		PropFind $propFind,
		INode $node): void {
		if ($node instanceof DeletedCalendarObject) {
			$propFind->handle(self::PROPERTY_DELETED_AT, function () use ($node) {
				$ts = $node->getDeletedAt();
				if ($ts === null) {
					return null;
				}

				return (new DateTimeImmutable())
					->setTimestamp($ts)
					->format(DateTimeInterface::ATOM);
			});
			$propFind->handle(self::PROPERTY_CALENDAR_URI, function () use ($node) {
				return $node->getCalendarUri();
			});
			// needed in case of delegated or shared calendars
			$propFind->handle(self::PROPERTY_SOURCE_CALENDAR_URI, function () use ($node) {
				return $node->getSourceCalendarUri();
			});
			$propFind->handle(self::PROPERTY_CALENDAR_OWNER_PRINCIPAL_URI, function () use ($node) {
				return $node->getCalendarPrincipalUri();
			});
			$propFind->handle(self::PROPERTY_DELEGATOR, function () use ($node) {
				return $node->getDelegator();
			});
		}
		if ($node instanceof TrashbinHome) {
			$propFind->handle(self::PROPERTY_RETENTION_DURATION, function () use ($node) {
				return $this->retentionService->getDuration();
			});
		}
	}

	#[\Override]
	public function getFeatures(): array {
		return ['nc-calendar-trashbin'];
	}

	#[\Override]
	public function getPluginName(): string {
		return 'nc-calendar-trashbin';
	}
}
