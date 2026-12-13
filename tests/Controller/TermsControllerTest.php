<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TermsOfService\Tests\Controller;

use OCA\TermsOfService\AuditLog\Operation;
use OCA\TermsOfService\Checker;
use OCA\TermsOfService\Controller\TermsController;
use OCA\TermsOfService\CountryDetector;
use OCA\TermsOfService\Db\Entities\Terms;
use OCA\TermsOfService\Db\Mapper\CountryMapper;
use OCA\TermsOfService\Db\Mapper\LanguageMapper;
use OCA\TermsOfService\Db\Mapper\SignatoryMapper;
use OCA\TermsOfService\Db\Mapper\TermsMapper;
use OCA\TermsOfService\Events\TermsCreatedEvent;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TermsControllerTest extends TestCase {
	private TermsMapper&MockObject $termsMapper;
	private CountryMapper&MockObject $countryMapper;
	private LanguageMapper&MockObject $languageMapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<object> */
	private array $events = [];

	protected function setUp(): void {
		$this->termsMapper = $this->createMock(TermsMapper::class);
		$this->countryMapper = $this->createMock(CountryMapper::class);
		$this->languageMapper = $this->createMock(LanguageMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->events[] = $event;
			});
	}

	private function createController(): TermsController {
		return new TermsController(
			'terms_of_service',
			$this->createMock(IRequest::class),
			$this->termsMapper,
			$this->createMock(SignatoryMapper::class),
			$this->countryMapper,
			$this->languageMapper,
			$this->createMock(CountryDetector::class),
			$this->createMock(Checker::class),
			$this->createMock(IAppConfig::class),
			$this->eventDispatcher,
			$this->createMock(IJobList::class),
		);
	}

	public function testDestroyLogsAuditEvent(): void {
		$this->termsMapper->expects($this->once())->method('delete');

		$this->createController()->destroy(5);

		$this->assertCount(1, $this->events);
		$event = $this->events[0];
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
		$this->assertSame('Terms %s were deleted', $event->getLogMessage());
		$this->assertSame(['termsId' => 5], $event->getParameters());
		$this->assertOperation(Operation::TermsDeleted, $event);
	}

	public function testCreateLogsAuditEvent(): void {
		$terms = new Terms();
		$terms->setId(7);
		$this->termsMapper->method('getTermsForCountryCodeAndLanguageCode')->willReturn($terms);
		$this->countryMapper->method('isValidCountry')->willReturn(true);
		$this->languageMapper->method('isValidLanguage')->willReturn(true);
		$this->termsMapper->expects($this->once())->method('update')->with($terms);

		$this->createController()->create('de', 'en', 'Terms body');

		$this->assertCount(2, $this->events);
		$this->assertInstanceOf(TermsCreatedEvent::class, $this->events[0]);
		$event = $this->events[1];
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
		$this->assertSame('Terms %s for country %s and language %s were saved', $event->getLogMessage());
		$this->assertSame(['termsId' => 7, 'countryCode' => 'de', 'languageCode' => 'en'], $event->getParameters());
		$this->assertOperation(Operation::TermsUpdated, $event);
	}

	public function testCreateWithInvalidCountryLogsNothing(): void {
		$this->termsMapper->method('getTermsForCountryCodeAndLanguageCode')->willReturn(new Terms());
		$this->countryMapper->method('isValidCountry')->willReturn(false);

		$response = $this->createController()->create('xx', 'en', 'Terms body');

		$this->assertSame(Http::STATUS_EXPECTATION_FAILED, $response->getStatus());
		$this->assertSame([], $this->events);
	}

	private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			$this->assertSame($operation->value, $event->getOperation());
		}
	}
}
