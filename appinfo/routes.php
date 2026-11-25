<?php

declare(strict_types=1);

/**
 * All HTTP routes of the app in one place.
 *
 * The browser talks to the JMAP servers of OAuth accounts directly for mail
 * itself (listing, reading, sending, push). These routes cover what needs
 * Nextcloud: the OAuth hand-shake and token custody, the account list, the
 * JMAP proxy for password and token accounts, Contacts, Files, the
 * search-by-meaning proxy, and the two endpoints the indexing service calls.
 */
return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

		// OAuth with the mail servers. client.json is the OAuth "client ID
		// metadata document": its URL *is* the client_id, so no client has to
		// be registered on the mail server by hand.
		['name' => 'oauth#clientMetadata', 'url' => '/oauth/client.json', 'verb' => 'GET'],
		['name' => 'oauth#connect', 'url' => '/oauth/connect', 'verb' => 'GET'],
		['name' => 'oauth#callback', 'url' => '/oauth/callback', 'verb' => 'GET'],
		['name' => 'oauth#token', 'url' => '/api/token', 'verb' => 'GET'],

		['name' => 'accounts#index', 'url' => '/api/accounts', 'verb' => 'GET'],
		['name' => 'accounts#probe', 'url' => '/api/accounts/probe', 'verb' => 'GET'],
		['name' => 'accounts#create', 'url' => '/api/accounts', 'verb' => 'POST'],
		['name' => 'accounts#destroy', 'url' => '/api/accounts/{accountId}', 'verb' => 'DELETE'],
		['name' => 'accounts#setView', 'url' => '/api/view', 'verb' => 'PUT'],

		// JMAP for password and token accounts (see JmapProxy).
		['name' => 'proxy#api', 'url' => '/api/accounts/{accountId}/jmap', 'verb' => 'POST'],
		['name' => 'proxy#upload', 'url' => '/api/accounts/{accountId}/upload', 'verb' => 'POST'],
		['name' => 'proxy#download', 'url' => '/api/accounts/{accountId}/download', 'verb' => 'GET'],

		['name' => 'contacts#search', 'url' => '/api/contacts', 'verb' => 'GET'],
		['name' => 'contacts#lookup', 'url' => '/api/contacts/lookup', 'verb' => 'GET'],
		['name' => 'contacts#create', 'url' => '/api/contacts', 'verb' => 'POST'],
		['name' => 'contacts#upsert', 'url' => '/api/contacts/card', 'verb' => 'PUT'],

		['name' => 'files#attach', 'url' => '/api/attachments/from-files', 'verb' => 'POST'],
		['name' => 'files#shareLink', 'url' => '/api/share-links', 'verb' => 'POST'],
		['name' => 'files#uploadTarget', 'url' => '/api/upload-target', 'verb' => 'POST'],

		['name' => 'calendar#calendars', 'url' => '/api/calendar/calendars', 'verb' => 'GET'],
		['name' => 'calendar#inspect', 'url' => '/api/calendar/inspect', 'verb' => 'POST'],
		['name' => 'calendar#respond', 'url' => '/api/calendar/respond', 'verb' => 'POST'],
		['name' => 'calendar#cancel', 'url' => '/api/calendar/cancel', 'verb' => 'POST'],
		['name' => 'calendar#applyReply', 'url' => '/api/calendar/apply-reply', 'verb' => 'POST'],
		['name' => 'calendar#createEvent', 'url' => '/api/calendar/events', 'verb' => 'POST'],

		// Jobs the server finishes later: snooze, reminders, scheduled mail.
		['name' => 'jobs#index', 'url' => '/api/jobs', 'verb' => 'GET'],
		['name' => 'jobs#snooze', 'url' => '/api/jobs/snooze', 'verb' => 'POST'],
		['name' => 'jobs#remind', 'url' => '/api/jobs/remind', 'verb' => 'POST'],
		['name' => 'jobs#scheduled', 'url' => '/api/jobs/scheduled', 'verb' => 'POST'],
		['name' => 'jobs#destroy', 'url' => '/api/jobs/{id}', 'verb' => 'DELETE'],
		['name' => 'jobs#run', 'url' => '/api/jobs/{id}/run', 'verb' => 'POST'],

		['name' => 'unsubscribe#oneClick', 'url' => '/api/unsubscribe', 'verb' => 'POST'],

		['name' => 'semantic#status', 'url' => '/api/semantic', 'verb' => 'GET'],
		['name' => 'semantic#setEnabled', 'url' => '/api/semantic', 'verb' => 'PUT'],
		['name' => 'semantic#search', 'url' => '/api/semantic/search', 'verb' => 'GET'],
		['name' => 'semantic#similar', 'url' => '/api/semantic/similar', 'verb' => 'GET'],

		// Called by the indexing service, authenticated with the shared secret.
		['name' => 'indexer#mailboxes', 'url' => '/api/indexer/mailboxes', 'verb' => 'GET'],
		['name' => 'indexer#token', 'url' => '/api/indexer/token', 'verb' => 'POST'],

		['name' => 'admin#save', 'url' => '/api/admin/settings', 'verb' => 'PUT'],
	],
];
