<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notion\Tests;

use OCA\Notion\AppInfo\Application;
use OCA\Notion\Service\NotionAPIService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NotionAPIServiceTest extends TestCase {

	/** @var list<string> */
	private array $warnings = [];

	/** @var list<array{string, string, bool}> method, URL and whether the json option was used */
	private array $calls = [];

	/** @var list<string> the Authorization header of each API request */
	private array $authorizations = [];

	public function testDummy() {
		$app = new Application();
		$this->assertEquals('integration_notion', $app::APP_ID);
	}

	/**
	 * Notion, or a proxy in front of it, answers every request with $body and status 200.
	 */
	private function serviceAnswering(string $body): NotionAPIService {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		foreach (['get', 'post'] as $method) {
			$client->method($method)->willReturnCallback(function (string $uri, array $options) use ($method, $response): IResponse {
				$this->calls[] = [strtoupper($method), $uri, isset($options['json'])];
				$this->authorizations[] = $options['headers']['Authorization'] ?? '';
				return $response;
			});
		}
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});
		// only alice is connected
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $userId, string $app, string $key, $default = '') => $userId === 'alice' && $key === 'token' ? 'encrypted:alices-token' : $default
		);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(fn (string $value): string => substr($value, strlen('encrypted:')));
		return new NotionAPIService($logger, $l10n, $config, $crypto, $clientService);
	}

	/**
	 * @return array<string, array{\Closure(NotionAPIService): ?array, string, string}> request, endpoint, HTTP method
	 */
	private static function requests(): array {
		return [
			'getUserDatabases' => [fn (NotionAPIService $service) => $service->getUserDatabases('alice'), 'v1/search/', 'POST'],
			'getUserDatabase' => [fn (NotionAPIService $service) => $service->getUserDatabase('alice', 'db1'), 'v1/databases/db1', 'GET'],
			'getUserPages' => [fn (NotionAPIService $service) => $service->getUserPages('alice'), 'v1/search/', 'POST'],
			'getUserPage' => [fn (NotionAPIService $service) => $service->getUserPage('alice', 'page1'), 'v1/pages/page1', 'GET'],
			'searchPages' => [fn (NotionAPIService $service) => $service->searchPages('alice', 'term'), 'v1/search', 'POST'],
			'searchDatabases' => [fn (NotionAPIService $service) => $service->searchDatabases('alice', 'term'), 'v1/search', 'POST'],
			'getUserInfo' => [fn (NotionAPIService $service) => $service->getUserInfo('alice', 'user1'), 'v1/users/user1', 'GET'],
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function answersThatAreNoJsonObject(): array {
		return [
			'an HTML page' => '<!DOCTYPE html><html><body>Request blocked</body></html>',
			'a JSON string' => '"maintenance"',
			'a JSON number' => '42',
			'nothing' => '',
		];
	}

	public static function provideRequestsAnsweredWithoutAJsonObject(): array {
		$cases = [];
		foreach (self::requests() as $requestName => [$request, $endPoint]) {
			foreach (self::answersThatAreNoJsonObject() as $answerName => $body) {
				$cases[$requestName . ', ' . $answerName] = [$request, $endPoint, $body];
			}
		}
		return $cases;
	}

	/**
	 * A successful answer that is not a JSON object or array is no answer from Notion, and the
	 * callers expect an array.
	 */
	#[DataProvider('provideRequestsAnsweredWithoutAJsonObject')]
	public function testARequestAnsweredWithoutAJsonObjectIsAnError(\Closure $request, string $endPoint, string $body): void {
		$result = $request($this->serviceAnswering($body));

		$this->assertSame(['error' => 'Unexpected answer from Notion'], $result);
		$this->assertSame(['Unexpected answer from Notion to ' . $endPoint], $this->warnings);
	}

	public static function provideRequests(): array {
		return self::requests();
	}

	#[DataProvider('provideRequests')]
	public function testARequestAnsweredWithAJsonObjectReturnsIt(\Closure $request, string $endPoint, string $method): void {
		$result = $request($this->serviceAnswering('{"object":"list","results":[]}'));

		$this->assertSame(['object' => 'list', 'results' => []], $result);
		$this->assertSame([], $this->warnings);
		// the search requests send a JSON body, the others send none
		$this->assertSame([[$method, Application::NOTION_API_BASE_URL . '/' . $endPoint, $method === 'POST']], $this->calls);
		$this->assertSame(['Bearer alices-token'], $this->authorizations);
	}

	public static function provideObjectTypes(): array {
		return ['a page' => ['page'], 'a database' => ['database'], 'either' => ['']];
	}

	/**
	 * A thumbnail of a page or database that cannot be looked up is no thumbnail; the controller
	 * answers that with its 400.
	 */
	#[DataProvider('provideObjectTypes')]
	public function testTheThumbnailOfAnObjectThatCannotBeLookedUpIsNone(string $objectType): void {
		$result = $this->serviceAnswering('<!DOCTYPE html><html><body>Request blocked</body></html>')->getThumbnail('alice', 'object1', $objectType);

		$this->assertNull($result);
	}

	public static function provideAnswersThatAreNoJsonObject(): array {
		return array_map(fn (string $body) => [$body], self::answersThatAreNoJsonObject());
	}

	/**
	 * The same for the token request of the Connect flow, whose caller expects an array too.
	 */
	#[DataProvider('provideAnswersThatAreNoJsonObject')]
	public function testAnOAuthTokenRequestAnsweredWithoutAJsonObjectIsAnError(string $body): void {
		$result = $this->serviceAnswering($body)->requestOAuthAccessToken(['client_id' => 'id', 'client_secret' => 'secret', 'code' => 'code']);

		$this->assertSame(['error' => 'Unexpected answer from Notion'], $result);
		$this->assertSame(['Unexpected answer from Notion to v1/oauth/token'], $this->warnings);
	}

	public function testAnOAuthTokenRequestAnsweredWithAJsonObjectReturnsIt(): void {
		$result = $this->serviceAnswering('{"access_token":"a","bot_id":"b"}')->requestOAuthAccessToken(['client_id' => 'id', 'client_secret' => 'secret', 'code' => 'code']);

		$this->assertSame(['access_token' => 'a', 'bot_id' => 'b'], $result);
		$this->assertSame([], $this->warnings);
		$this->assertSame([['POST', Application::NOTION_API_BASE_URL . '/v1/oauth/token', false]], $this->calls);
	}
}
