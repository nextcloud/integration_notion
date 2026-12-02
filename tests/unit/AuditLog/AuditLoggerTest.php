<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notion\Tests\AuditLog;

use OCA\Notion\AuditLog\AuditLogger;
use OCA\Notion\AuditLog\Operation;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {

	public static function operations(): array {
		return array_map(static fn (Operation $o) => [$o], Operation::cases());
	}

	public function testOperationsKeepTheirValues(): void {
		// log consumers match these values, see Operation
		$this->assertSame([
			'integration_notion.account.connected',
			'integration_notion.account.disconnected',
			'integration_notion.admin_config.updated',
		], array_map(static fn (Operation $o) => $o->value, Operation::cases()));
	}

	#[DataProvider('operations')]
	public function testOperationIsInTheFormTheServerAccepts(Operation $operation): void {
		// the pattern CriticalActionPerformedEvent checks on Nextcloud 36
		$this->assertMatchesRegularExpression('/^integration_notion\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
	}

	/**
	 * @param array<string, mixed> $parameters
	 */
	private function log(string $message, array $parameters, Operation $operation = Operation::AdminConfigUpdated): CriticalActionPerformedEvent {
		$events = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
			$events[] = $event;
		});

		(new AuditLogger($dispatcher))->log($operation, $message, $parameters);

		$this->assertCount(1, $events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $events[0]);
		return $events[0];
	}

	#[DataProvider('operations')]
	public function testDispatchesTheMessageAndParametersAndTheOperationWhereSupported(Operation $operation): void {
		$event = $this->log('Notion admin setting %s was changed', ['config_key' => 'client_id'], $operation);

		$this->assertSame('Notion admin setting client_id was changed', $event->getLogMessage());
		$this->assertSame(['config_key' => 'client_id'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		if (method_exists($event, 'getOperation')) {
			$this->assertSame($operation->value, $event->getOperation());
		}
	}

	public function testValuesDoNotChangeTheEntry(): void {
		$parameters = ['config_key' => '{operation}{params}', 'config_value' => '100%s'];

		$event = $this->log('Notion admin setting %s was changed to %s', $parameters);

		// the logger replaces {placeholders} in the message, and admin_audit runs vsprintf() on it with the parameters
		$this->assertSame('Notion admin setting (operation)(params) was changed to 100%%s', $event->getLogMessage());
		$this->assertSame('Notion admin setting (operation)(params) was changed to 100%s', vsprintf($event->getLogMessage(), array_values($parameters)));
		$this->assertSame($parameters, $event->getParameters());
	}
}
