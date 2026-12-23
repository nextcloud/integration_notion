<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Notion\Tests\Reference;

use OC\Collaboration\Reference\LinkReferenceProvider;
use OC\Collaboration\Reference\ReferenceManager;
use OCA\Notion\Reference\NotionReferenceProvider;
use OCA\Notion\Service\NotionAPIService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Collaboration\Reference\IReference;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotionReferenceProviderTest extends TestCase {

	/**
	 * @return array<string, array{array<string, string>, bool}>
	 */
	public static function linkPreviewValues(): array {
		return [
			'link previews switched on' => [['link_preview_enabled' => '1'], true],
			'link previews switched off' => [['link_preview_enabled' => '0'], false],
			'link previews never set' => [[], true],
		];
	}

	/**
	 * @param array<string, string> $values
	 */
	#[DataProvider('linkPreviewValues')]
	public function testMatchReferenceReadsTheAdminLinkPreviewSwitchLazily(array $values, bool $matches): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('getAppValue');
		// the server only returns a lazy value to a lazy read, so a non-lazy read fails here
		$appConfig->expects($this->once())->method('getAppValueString')
			->willReturnCallback(function (string $key, string $default = '', bool $lazy = false) use ($values): string {
				$this->assertSame('link_preview_enabled', $key);
				$this->assertTrue($lazy, 'app config value "' . $key . '" is read lazily');
				return $values[$key] ?? $default;
			});
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method('getAppValue');
		$config->method('getUserValue')
			->willReturnCallback(fn (string $userId, string $appName, string $key, string $default = ''): string => '1');

		$provider = new NotionReferenceProvider(
			notionAPIService: $this->createMock(NotionAPIService::class),
			appConfig: $appConfig,
			config: $config,
			l10n: $this->createMock(IL10N::class),
			urlGenerator: $this->createMock(IURLGenerator::class),
			referenceManager: $this->createMock(ReferenceManager::class),
			linkReferenceProvider: $this->createMock(LinkReferenceProvider::class),
			userId: 'alice',
		);

		$this->assertSame($matches, $provider->matchReference('https://www.notion.so/workspace/Page-0123456789abcdef0123456789abcdef'));
	}

	private const ID = '0123456789abcdef0123456789abcdef';
	private const DASHED_ID = '01234567-89ab-cdef-0123-456789abcdef';

	/**
	 * @return array<string, array{string, bool, ?string}> link, whether it is a Notion link, ID of the page or database
	 */
	public static function links(): array {
		return [
			'notion.so with a title' => ['https://www.notion.so/My-Page-' . self::ID, true, self::ID],
			'notion.so with only the ID' => ['https://www.notion.so/' . self::ID, true, self::ID],
			'notion.so with a workspace' => ['https://www.notion.so/workspace/My-Page-' . self::ID, true, self::ID],
			'notion.so without a protocol' => ['notion.so/My-Page-' . self::ID, true, self::ID],
			'notion.so with a query' => ['https://www.notion.so/My-Page-' . self::ID . '?pvs=4', true, self::ID],
			'notion.so with a link to a block' => ['https://www.notion.so/My-Page-' . self::ID . '#fedcba9876543210fedcba9876543210', true, self::ID],
			'notion.so with an encoded title' => ['https://www.notion.so/%C3%9Cbersicht-' . self::ID, true, self::ID],
			'notion.so with an uppercase ID' => ['https://www.notion.so/My-Page-' . strtoupper(self::ID), true, strtoupper(self::ID)],
			'notion.site' => ['https://team.notion.site/My-Page-' . self::ID, true, self::ID],
			'app.notion.com with a title' => ['https://app.notion.com/p/My-Page-' . self::ID, true, self::ID],
			'app.notion.com with only the ID' => ['https://app.notion.com/p/' . self::ID, true, self::ID],
			'app.notion.com with dashes in the ID' => ['https://app.notion.com/p/' . self::DASHED_ID, true, self::DASHED_ID],
			'app.notion.com with a workspace' => ['https://app.notion.com/p/workspace/My-Page-' . self::ID, true, self::ID],
			'app.notion.com with a query and a block' => ['https://app.notion.com/p/My-Page-' . self::ID . '?source=copy_link#fedcba9876543210fedcba9876543210', true, self::ID],
			'notion.so without an ID' => ['https://www.notion.so/product', true, null],
			'app.notion.com without an ID' => ['https://app.notion.com/login', true, null],
			'app.notion.com with an ID only in the query' => ['https://app.notion.com/login?to=/p/' . self::ID, true, null],
			'website' => ['https://www.notion.com/blog/' . self::ID, false, null],
			'API' => ['https://api.notion.com/v1/pages/' . self::ID, false, null],
			'domain that ends like the app' => ['https://myapp.notion.com/p/' . self::ID, false, null],
			'domain with another character instead of the dot' => ['https://app-notion.com/p/' . self::ID, false, null],
			'domain that starts like the app' => ['https://app.notion.com.example.org/p/' . self::ID, false, null],
		];
	}

	#[DataProvider('links')]
	public function testOnlyNotionLinksMatch(string $link, bool $matches, ?string $objectId): void {
		$this->assertSame($matches, $this->getProvider('alice')->matchReference($link));
	}

	#[DataProvider('links')]
	public function testNotionLinksResolveToTheirPageOrToTheDefaultPreview(string $link, bool $matches, ?string $objectId): void {
		$pageInfo = ['object' => 'page', 'properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => 'My Page']]]]];
		$notionAPIService = $this->createMock(NotionAPIService::class);
		$notionAPIService->expects($this->exactly($objectId === null ? 0 : 1))->method('getObjectInfo')
			->with('alice', $objectId)
			->willReturn([$pageInfo, null, null]);
		$defaultPreview = $this->createMock(IReference::class);
		$linkReferenceProvider = $this->createMock(LinkReferenceProvider::class);
		$linkReferenceProvider->expects($this->exactly($matches && $objectId === null ? 1 : 0))->method('resolveReference')
			->with($link)
			->willReturn($defaultPreview);

		$reference = $this->getProvider('alice', $notionAPIService, $linkReferenceProvider)->resolveReference($link);

		if (!$matches) {
			$this->assertNull($reference);
		} elseif ($objectId === null) {
			$this->assertSame($defaultPreview, $reference);
		} else {
			$this->assertNotNull($reference);
			$this->assertSame('integration_notion_page_database', $reference->getRichObjectType());
			$this->assertSame($objectId, $reference->getRichObject()['id']);
			$this->assertSame('My Page', $reference->getRichObject()['title']);
			$this->assertSame($link, $reference->getRichObject()['url']);
		}
	}

	public function testNotionLinksGetTheDefaultPreviewWithoutAUser(): void {
		$link = 'https://app.notion.com/p/My-Page-' . self::ID;
		$notionAPIService = $this->createMock(NotionAPIService::class);
		$notionAPIService->expects($this->never())->method('getObjectInfo');
		$defaultPreview = $this->createMock(IReference::class);
		$linkReferenceProvider = $this->createMock(LinkReferenceProvider::class);
		$linkReferenceProvider->expects($this->once())->method('resolveReference')->with($link)->willReturn($defaultPreview);

		$this->assertSame($defaultPreview, $this->getProvider(null, $notionAPIService, $linkReferenceProvider)->resolveReference($link));
	}

	public function testNotionLinksGetTheDefaultPreviewWhenNotionDoesNotReturnThePage(): void {
		$link = 'https://app.notion.com/p/My-Page-' . self::ID;
		$notionAPIService = $this->createMock(NotionAPIService::class);
		$notionAPIService->expects($this->once())->method('getObjectInfo')->with('alice', self::ID)->willReturn(null);
		$defaultPreview = $this->createMock(IReference::class);
		$linkReferenceProvider = $this->createMock(LinkReferenceProvider::class);
		$linkReferenceProvider->expects($this->once())->method('resolveReference')->with($link)->willReturn($defaultPreview);

		$this->assertSame($defaultPreview, $this->getProvider('alice', $notionAPIService, $linkReferenceProvider)->resolveReference($link));
	}

	public function testLinksToDifferentPartsOfAPageAreCachedSeparately(): void {
		$link = 'https://app.notion.com/p/My-Page-' . self::ID;
		$links = [$link . '?v=1&p=row1', $link . '?v=1&p=row2', $link . '?pvs=4#block1', $link . '?pvs=4#block2'];

		$this->assertSame($links, array_map($this->getProvider('alice')->getCacheKey(...), $links));
	}

	private function getProvider(
		?string $userId,
		?NotionAPIService $notionAPIService = null,
		?LinkReferenceProvider $linkReferenceProvider = null,
	): NotionReferenceProvider {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturn('1');
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('1');
		return new NotionReferenceProvider(
			notionAPIService: $notionAPIService ?? $this->createMock(NotionAPIService::class),
			appConfig: $appConfig,
			config: $config,
			l10n: $this->createMock(IL10N::class),
			urlGenerator: $this->createMock(IURLGenerator::class),
			referenceManager: $this->createMock(ReferenceManager::class),
			linkReferenceProvider: $linkReferenceProvider ?? $this->createMock(LinkReferenceProvider::class),
			userId: $userId,
		);
	}
}
