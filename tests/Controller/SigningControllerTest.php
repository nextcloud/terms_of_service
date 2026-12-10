<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TermsOfService\Tests\Controller;

use OCA\TermsOfService\AuditLog\Operation;
use OCA\TermsOfService\Controller\SigningController;
use OCA\TermsOfService\Db\Mapper\SignatoryMapper;
use OCA\TermsOfService\Events\SignaturesResetEvent;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SigningControllerTest extends TestCase {
	private SignatoryMapper&MockObject $signatoryMapper;
	private IManager&MockObject $notificationsManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<object> */
	private array $events = [];

	protected function setUp(): void {
		$this->signatoryMapper = $this->createMock(SignatoryMapper::class);
		$this->notificationsManager = $this->createMock(IManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->events[] = $event;
			});
	}

	private function createController(): SigningController {
		return new SigningController(
			'terms_of_service',
			'alice',
			$this->createMock(IRequest::class),
			$this->signatoryMapper,
			$this->notificationsManager,
			$this->createMock(IAppConfig::class),
			$this->createMock(ISession::class),
			$this->eventDispatcher,
			$this->createMock(IJobList::class),
		);
	}

	public function testSignTermsLogsAuditEvent(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$this->notificationsManager->method('createNotification')->willReturn($notification);
		$this->signatoryMapper->expects($this->once())->method('insert');

		$this->createController()->signTerms(3);

		$this->assertCount(1, $this->events);
		$event = $this->events[0];
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
		$this->assertSame('Terms %s were signed by user %s', $event->getLogMessage());
		$this->assertSame(['termsId' => 3, 'userId' => 'alice'], $event->getParameters());
		$this->assertOperation(Operation::TermsSigned, $event);
	}

	public function testResetAllSignatoriesLogsAuditEvent(): void {
		$this->signatoryMapper->expects($this->once())->method('deleteAllSignatories');

		$this->createController()->resetAllSignatories();

		$this->assertCount(2, $this->events);
		$this->assertInstanceOf(SignaturesResetEvent::class, $this->events[0]);
		$event = $this->events[1];
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
		$this->assertSame('All terms of service signatures were reset', $event->getLogMessage());
		$this->assertSame([], $event->getParameters());
		$this->assertOperation(Operation::SignaturesReset, $event);
	}

	private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			$this->assertSame($operation->value, $event->getOperation());
		}
	}
}
