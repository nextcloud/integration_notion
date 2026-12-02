<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notion\Tests\Controller;

use OCA\Notion\AppInfo\Application;
use OCA\Notion\AuditLog\AuditLogger;
use OCA\Notion\AuditLog\Operation;
use OCA\Notion\Controller\ConfigController;
use OCA\Notion\Service\NotionAPIService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * Drives ConfigController with the requests the settings pages send and checks
 * every entry it writes to the audit log.
 */
class ConfigControllerAuditLogTest extends TestCase {
	private const OAUTH_TOKEN = 'oauth-access-token';
	private const API_TOKEN = 'ntn_api_token';
	private const CLIENT_ID = 'the-client-id';
	private const CLIENT_SECRET = 'the-client-secret';

	/** @var array<string, string> */
	private array $userValues = [];
	/** @var array<string, string> */
	private array $appValues = [];
	/** @var list<array{Operation, string, array<string, mixed>, string, array<string, string>, array<string, string>}> operation, message, parameters, the message as admin_audit writes it, the user values and the app values at that moment */
	private array $entries = [];
	/** @var array<string, mixed> Notion's answer to the OAuth token request */
	private array $tokenResponse = [
		'access_token' => self::OAUTH_TOKEN,
		'token_type' => 'bearer',
		'bot_id' => 'bot-1',
		'workspace_name' => 'Test space',
		'workspace_id' => 'ws-1',
		'owner' => ['type' => 'user', 'user' => ['id' => 'notion-user-1', 'name' => 'Ziza Warenko']],
	];

	private function createController(): ConfigController {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($u, $a, $k, $d = '') => $this->userValues[$k] ?? $d);
		$config->method('setUserValue')->willReturnCallback(function ($u, $a, $k, $v): void {
			$this->userValues[$k] = (string)$v;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($u, $a, $k): void {
			unset($this->userValues[$k]);
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(fn ($k, $d = '', $lazy = false) => $this->appValues[$k] ?? $d);
		$appConfig->method('setAppValueString')->willReturnCallback(function ($k, $v, $lazy = false, $sensitive = false): bool {
			$changed = ($this->appValues[$k] ?? '') !== $v;
			$this->appValues[$k] = $v;
			return $changed;
		});

		// ICrypto::encrypt() uses a random IV, so the same value never encrypts to the same string twice
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . bin2hex(random_bytes(4)) . ':' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(function (string $v): string {
			if (!str_starts_with($v, 'enc:')) {
				throw new \Exception('HMAC does not match.');
			}
			return base64_decode(explode(':', $v, 3)[2]);
		});

		$notionAPIService = $this->createMock(NotionAPIService::class);
		$notionAPIService->method('requestOAuthAccessToken')->willReturnCallback(fn () => $this->tokenResponse);

		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			// the real AuditLogger formats the message, and admin_audit runs vsprintf() on it with the parameters
			$events = [];
			$dispatcher = $this->createMock(IEventDispatcher::class);
			$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});
			(new AuditLogger($dispatcher))->log($operation, $message, $parameters);
			$written = vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters()));
			$this->entries[] = [$operation, $message, $parameters, $written, $this->userValues, $this->appValues];
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/route');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ConfigController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$appConfig,
			$config,
			$urlGenerator,
			$l10n,
			$this->createMock(IInitialState::class),
			$crypto,
			$notionAPIService,
			$auditLogger,
			'alice',
		);
	}

	/** @return list<array{Operation, array<string, mixed>}> */
	private function operationsAndParameters(): array {
		return array_map(static fn (array $entry) => [$entry[0], $entry[2]], $this->entries);
	}

	private function storeSecret(string $key, string $value): void {
		$this->appValues[$key] = 'enc:0:' . base64_encode($value);
	}

	private function connectWithOauth(): void {
		$this->storeSecret('client_id', self::CLIENT_ID);
		$this->storeSecret('client_secret', self::CLIENT_SECRET);
		// utils.js oauthConnect(), then Notion redirects back
		$this->createController()->setConfig(['oauth_state' => 'state', 'redirect_uri' => 'https://cloud.example/apps/integration_notion/oauth-redirect', 'oauth_origin' => 'settings']);
		$this->createController()->oauthRedirect('code', 'state');
	}

	public function testOauthConnectWritesOneConnectedEntry(): void {
		$this->connectWithOauth();

		$this->assertSame([[Operation::AccountConnected, ['notion_user' => 'Ziza Warenko', 'notion_user_id' => 'notion-user-1', 'method' => 'oauth']]], $this->operationsAndParameters());
		$this->assertSame('User connected the Notion account Ziza Warenko with OAuth', $this->entries[0][3]);
		// written after the connection is stored
		$this->assertSame('Ziza Warenko', $this->entries[0][4]['user_name'] ?? null);
	}

	public function testOauthConnectWithoutAnAccountNameWritesNoEntry(): void {
		$this->tokenResponse['owner'] = ['type' => 'workspace', 'workspace' => true];

		$this->connectWithOauth();

		$this->assertSame([], $this->entries);
	}

	public function testOauthRedirectWithAWrongStateWritesNoEntry(): void {
		$this->storeSecret('client_id', self::CLIENT_ID);
		$this->storeSecret('client_secret', self::CLIENT_SECRET);
		$this->userValues['oauth_state'] = 'state';

		$this->createController()->oauthRedirect('code', 'forged');

		$this->assertSame([], $this->entries);
	}

	public function testTokenConnectWritesOneConnectedEntry(): void {
		$this->createController()->setConfig(['token' => self::API_TOKEN, 'token_type' => 'bearer', 'user_id' => 'bot-2', 'user_name' => 'Test space']);

		$this->assertSame([[Operation::AccountConnected, ['notion_user' => 'Test space', 'notion_user_id' => 'bot-2', 'method' => 'token']]], $this->operationsAndParameters());
		$this->assertSame('User connected the Notion account Test space with a token', $this->entries[0][3]);
	}

	public function testTokenWithoutAnAccountNameWritesNoEntry(): void {
		$this->createController()->setConfig(['token' => self::API_TOKEN, 'user_id' => 'bot-2', 'user_name' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testDisconnectWritesOneDisconnectedEntry(): void {
		$this->connectWithOauth();
		$this->entries = [];

		// PersonalSettings.vue onLogoutClick()
		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['notion_user' => 'Ziza Warenko', 'notion_user_id' => 'notion-user-1']]], $this->operationsAndParameters());
		$this->assertSame('User disconnected the Notion account Ziza Warenko', $this->entries[0][3]);
		// written after the connection is removed
		$this->assertArrayNotHasKey('user_name', $this->entries[0][4]);
	}

	public function testDisconnectWhileNotConnectedWritesNoEntry(): void {
		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testUserPreferencesWriteNoEntry(): void {
		// the page shows these switches only to connected users
		$this->connectWithOauth();
		$this->entries = [];

		$this->createController()->setConfig(['search_pages_enabled' => '1', 'link_preview_enabled' => '0']);

		$this->assertSame([], $this->entries);
	}

	public function testAdminSwitchWritesOneEntryWithItsValue(): void {
		// AdminSettings.vue onUsePopupChanged()
		$this->createController()->setAdminConfig(['use_popup' => '1']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'use_popup', 'config_value' => '1']]], $this->operationsAndParameters());
		$this->assertSame('Notion admin setting use_popup was changed to 1', $this->entries[0][3]);
	}

	public function testAdminSwitchThatDidNotChangeWritesNoEntry(): void {
		$this->appValues['use_popup'] = '1';

		$this->createController()->setAdminConfig(['use_popup' => '1']);

		$this->assertSame([], $this->entries);
	}

	public function testSensitiveAdminConfigWritesAnEntryOnlyForTheValuesThatChanged(): void {
		$this->storeSecret('client_id', self::CLIENT_ID);
		$this->storeSecret('client_secret', self::CLIENT_SECRET);

		// AdminSettings.vue onInput() always sends the client ID, and the secret once it was typed
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => 'the-new-secret']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertSame('Notion admin setting client_secret was changed', $this->entries[0][3]);
		// written after the new secret is stored
		$this->assertStringEndsWith(':' . base64_encode('the-new-secret'), $this->entries[0][5]['client_secret'] ?? '');
	}

	public function testSensitiveAdminConfigOnAFreshInstallWritesOnlyTheTypedValue(): void {
		// on a fresh install the empty secret is sent along with the client ID
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_id']]], $this->operationsAndParameters());
	}

	public function testClearingASecretWritesOneEntry(): void {
		$this->storeSecret('client_secret', self::CLIENT_SECRET);

		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertSame('', $this->appValues['client_secret']);
	}

	public function testASecretThatCannotBeDecryptedCanStillBeReplaced(): void {
		$this->appValues['client_secret'] = 'not-a-ciphertext';

		$this->createController()->setSensitiveAdminConfig(['client_secret' => 'the-new-secret']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertStringStartsWith('enc:', $this->appValues['client_secret']);
	}

	public function testNoSecretReachesTheAuditLog(): void {
		$this->connectWithOauth();
		$this->createController()->setConfig(['token' => '']);
		$this->createController()->setConfig(['token' => self::API_TOKEN, 'user_id' => 'bot-2', 'user_name' => 'Test space']);
		$this->createController()->setSensitiveAdminConfig(['client_id' => 'another-client-id', 'client_secret' => 'another-secret']);

		$this->assertNotEmpty($this->entries);
		$written = json_encode(array_map(static fn (array $e) => [$e[2], $e[3]], $this->entries));
		// the client ID is not a secret, but the README says that only the name of that setting is written
		foreach ([self::OAUTH_TOKEN, self::API_TOKEN, self::CLIENT_ID, self::CLIENT_SECRET, 'another-client-id', 'another-secret'] as $secret) {
			$this->assertStringNotContainsString($secret, $written);
		}
	}
}
