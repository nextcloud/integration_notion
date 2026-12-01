<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notion\AuditLog;

/**
 * Operations the Notion integration writes to the admin audit log, in the form `app.entity.action`
 *
 * The values are matched by log consumers (filters, alert rules, SIEM imports),
 * so changing one is a breaking change for them. Case names may be renamed.
 */
enum Operation: string {
	case AccountConnected = 'integration_notion.account.connected';
	case AccountDisconnected = 'integration_notion.account.disconnected';
	case AdminConfigUpdated = 'integration_notion.admin_config.updated';
}
