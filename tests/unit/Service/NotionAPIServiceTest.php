<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notion\Tests;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Notion\AppInfo\Application;
use OCA\Notion\Service\NotionAPIService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;

class NotionAPIServiceTest extends TestCase {

	/** @var list<string> */
	private array $warnings = [];

	/** @var list<array{string, string, bool}> method, URL and whether the json option was used */
	private array $calls = [];

	/** @var list<string> the Authorization header of each API request */
	private array $authorizations = [];

	/** @var list<?int> after how many seconds each API request gives up on a connection */
	private array $connectTimeouts = [];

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
				$this->connectTimeouts[] = $options['connect_timeout'] ?? null;
				return $response;
			});
		}
		return $this->serviceUsing($client);
	}

	/**
	 * Every request fails with $exception.
	 */
	private function serviceFailingWith(ClientExceptionInterface $exception): NotionAPIService {
		$client = $this->createMock(IClient::class);
		foreach (['get', 'post'] as $method) {
			$client->method($method)->willThrowException($exception);
		}
		return $this->serviceUsing($client);
	}

	private function serviceUsing(IClient $client): NotionAPIService {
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
		$this->assertSame([10], $this->connectTimeouts);
	}

	/**
	 * @return array<string, ClientExceptionInterface>
	 */
	private static function failures(): array {
		$request = new Request('GET', Application::NOTION_API_BASE_URL);
		return [
			'no such page' => new ClientException('404 Not Found', $request, new Response(404)),
			'an outage of Notion' => new ServerException('503 Service Unavailable', $request, new Response(503)),
			'no connection' => new ConnectException('Connection timed out', $request),
			// the server throws this itself, before it sends the request
			'no DNS record' => new LocalServerException('No DNS record found for api.notion.com'),
		];
	}

	public static function provideFailingRequests(): array {
		$cases = [];
		foreach (self::requests() as $requestName => [$request]) {
			foreach (self::failures() as $failureName => $exception) {
				$cases[$requestName . ', ' . $failureName] = [$request, $exception];
			}
		}
		return $cases;
	}

	#[DataProvider('provideFailingRequests')]
	public function testAFailingRequestIsAnError(\Closure $request, ClientExceptionInterface $exception): void {
		$this->assertSame(['error' => $exception->getMessage()], $request($this->serviceFailingWith($exception)));
	}

	public static function provideEditedObjects(): array {
		return [
			'a page, edited by somebody else' => ['page', 'v1/pages/object1', 'bob', ['jane', 'bob']],
			'a page, edited by its creator' => ['page', 'v1/pages/object1', 'jane', ['jane']],
			'a database, edited by somebody else' => ['database', 'v1/databases/object1', 'bob', ['jane', 'bob']],
			'a database, edited by its creator' => ['database', 'v1/databases/object1', 'jane', ['jane']],
		];
	}

	/**
	 * Jane created the object. The link preview shows her name and the one of the last editor.
	 *
	 * @param list<string> $requestedUsers
	 */
	#[DataProvider('provideEditedObjects')]
	public function testTheObjectInfoNamesTheCreatorAndTheLastEditor(string $objectType, string $endPoint, string $editor, array $requestedUsers): void {
		$object = ['object' => $objectType, 'created_by' => ['id' => 'jane'], 'last_edited_by' => ['id' => $editor]];
		$answers = [
			$endPoint => $object,
			'v1/users/jane' => ['id' => 'jane', 'name' => 'Jane Doe'],
			'v1/users/bob' => ['id' => 'bob', 'name' => 'Bob'],
		];
		$requests = [];
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri) use ($answers, &$requests): IResponse {
			$requests[] = substr($uri, strlen(Application::NOTION_API_BASE_URL . '/'));
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(json_encode($answers[end($requests)]));
			return $response;
		});

		$result = $this->serviceUsing($client)->getObjectInfo('alice', 'object1', $objectType);

		$this->assertSame([$object, $answers['v1/users/jane'], $answers['v1/users/' . $editor]], $result);
		$this->assertSame([$endPoint, ...array_map(fn (string $user): string => 'v1/users/' . $user, $requestedUsers)], $requests);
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
