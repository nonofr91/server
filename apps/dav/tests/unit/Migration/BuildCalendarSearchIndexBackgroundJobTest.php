<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\DAV\Migration;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Migration\BuildCalendarSearchIndexBackgroundJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class BuildCalendarSearchIndexBackgroundJobTest extends TestCase {
	private IDBConnection&MockObject $db;
	private CalDavBackend&MockObject $calDavBackend;
	private LoggerInterface&MockObject $logger;
	private IJobList&MockObject $jobList;
	private ITimeFactory&MockObject $timeFactory;
	private BuildCalendarSearchIndexBackgroundJob $job;

	protected function setUp(): void {
		parent::setUp();

		$this->db = $this->createMock(IDBConnection::class);
		$this->calDavBackend = $this->createMock(CalDavBackend::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);

		$this->job = new BuildCalendarSearchIndexBackgroundJob(
			$this->db,
			$this->calDavBackend,
			$this->logger,
			$this->jobList,
			$this->timeFactory,
		);
	}

	private function mockQuery(IResult ...$results): void {
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$expressionBuilder = $this->createMock(IExpressionBuilder::class);

		$expressionBuilder->method('lte')->willReturn('lte');
		$expressionBuilder->method('gt')->willReturn('gt');
		$queryBuilder->method('expr')->willReturn($expressionBuilder);
		$queryBuilder->method('createNamedParameter')->willReturn('param');
		foreach (['select', 'from', 'where', 'andWhere', 'orderBy', 'setMaxResults'] as $method) {
			$queryBuilder->method($method)->willReturn($queryBuilder);
		}
		$queryBuilder->method('executeQuery')
			->willReturnOnConsecutiveCalls(...$results);

		$this->db->method('getQueryBuilder')->willReturn($queryBuilder);
	}

	private function emptyResult(): IResult {
		$result = $this->createMock(IResult::class);
		$result->method('fetchAssociative')->willReturn(false);
		return $result;
	}

	public function testEmptyRangeFinishesWithoutRequeue(): void {
		$this->timeFactory->method('getTime')
			->willReturnOnConsecutiveCalls(1000, 1001);
		$this->mockQuery($this->emptyResult());

		$this->calDavBackend->expects($this->never())
			->method('updateProperties');
		$this->jobList->expects($this->never())
			->method('add');

		$this->job->run(['offset' => 0, 'stopAt' => 20]);
	}

	public function testIndexesRowsThenFinishesOnEmptyRange(): void {
		$rowsResult = $this->createMock(IResult::class);
		$rowsResult->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['id' => 10, 'calendarid' => 3, 'uri' => 'event.ics', 'calendardata' => 'DATA'],
				false,
			);
		$this->timeFactory->method('getTime')
			->willReturnOnConsecutiveCalls(1000, 1001, 1002);
		$this->mockQuery($rowsResult, $this->emptyResult());

		$this->calDavBackend->expects($this->once())
			->method('updateProperties')
			->with(3, 'event.ics', 'DATA');
		$this->jobList->expects($this->never())
			->method('add');

		$this->job->run(['offset' => 0, 'stopAt' => 20]);
	}

	public function testRequeuesWhenTimeBudgetExpires(): void {
		$rowsResult = $this->createMock(IResult::class);
		$rowsResult->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['id' => 10, 'calendarid' => 3, 'uri' => 'event.ics', 'calendardata' => 'DATA'],
				false,
			);
		$this->timeFactory->method('getTime')
			->willReturnOnConsecutiveCalls(1000, 1001, 1020);
		$this->mockQuery($rowsResult);

		$this->jobList->expects($this->once())
			->method('add')
			->with(BuildCalendarSearchIndexBackgroundJob::class, [
				'offset' => 10,
				'stopAt' => 20,
			]);

		$this->job->run(['offset' => 0, 'stopAt' => 20]);
	}
}
