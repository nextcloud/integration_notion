<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: CC0-1.0
-->
# Nextcloud Notion integration

📝 Integrate [Notion](https://www.notion.so) into your cloud!

This app adds:

* An ability to search on Notion from Nextcloud search bar
* Rendering of Notion links in Talk and Text

## 🔧 Configuration

### Admin settings

Visit "Connected accounts" **admin** settings section and fill `Application ID` and `Application secret` fields.
On this page you can find a link to the Notion developer page on how to get them.

### User settings

The account configuration happens in the "Connected accounts" user settings section.

A link to the "Connected accounts" user settings section will be displayed in the widget for users.

### Audit log

When the **admin_audit** app is enabled, the app writes these actions to the audit log. On Nextcloud 36 and later, the operation is in the `data.operation` field of the entry.

| Operation | Written when |
|---|---|
| `integration_notion.account.connected` | A user connected a Notion account, with the "Connect to Notion" button (OAuth) or with a token sent to the app's settings endpoint together with a `user_id` and a non-empty `user_name`. |
| `integration_notion.account.disconnected` | A user disconnected their Notion account. |
| `integration_notion.admin_config.updated` | An admin changed a setting in the "Connected accounts" admin section. The value is written for the switches. For the application ID and the application secret, only the name of the setting is written. |

Tokens and secrets are never written to the audit log.

## 🛠️ State of maintenance

While there are some things that could be done to further improve this app, the app is currently maintained with **limited effort**. This means:

* The main functionality works for the majority of the use cases
* We will ensure that the app will continue to work like this for future releases and we will fix bugs that we classify as 'critical'
* We will not invest further development resources ourselves in advancing the app with new features
* We do review and enthusiastically welcome community PR's

We would be more than excited if you would like to collaborate with us. We will merge pull requests for new features and fixes. We also would love to welcome co-maintainers.

If you are a customer of Nextcloud and you have a strong business case for any development of this app, we will consider your wishes for our roadmap. Please contact your account manager to talk about the possibilities.
