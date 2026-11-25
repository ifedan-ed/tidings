# Tidings

A fast mail app for Nextcloud, for mailboxes on a JMAP server such as
Stalwart.

- Opens the inbox in one request to the mail server, without a sync into
  Nextcloud's database.
- New mail appears by itself: the list, the folder counts and the tab title
  update in place, through JMAP push.
- Several mailboxes per Nextcloud user, on one mail server or on several,
  with combined folders across all of them: All inboxes, All Sent, All
  Drafts, All Archive, All Junk and All Trash.
- Desktop notifications for new mail; clicking one opens the message.
- Meeting invitations as a card with time, place, people and clashes with
  your Nextcloud calendar; Accept, Maybe and Decline update the calendar and
  answer the organiser. Cancellations and replies update it too.
- "Add to calendar" for bookings, flights and appointments a message
  mentions, saved only after you check the details.
- Tidings can be the browser's handler for email (mailto:) links.
- Sign in with the mail server's own sign-in page (OAuth), or with a
  password or API token for servers without OAuth for apps.
- Conversations, folders, stars, archive, junk, move, and keyboard shortcuts
  (press `?` for the list).
- Drafts save themselves; Send can be undone for five seconds; replies come
  from the address the mail was sent to, with that identity's signature.
- Send later: the mail server holds the message until the chosen time, so it
  goes out with the browser closed.
- Snooze a conversation until a time; it comes back to the top of the Inbox,
  unread.
- "Remind me if no reply": a sent message comes back to the Inbox if nobody
  answered by the chosen time.
- Out of office replies, rules that sort new mail into folders, and blocked
  senders, all run by the mail server.
- Unsubscribe from mailing lists with one click, and print a message or a
  whole conversation.
- Recipients come from your Nextcloud Contacts, and a sender can be saved to
  Contacts with one click, with the phone, job title, company, address and
  website found in their signature after you check them.
- Attach a file from your Nextcloud (the Nextcloud button in the composer),
  or send a large file as a Nextcloud share link instead of an attachment.
- Optional search by meaning, per mailbox or across all of them, combined
  with the mail servers' full-text search into one ranking; "Similar
  messages" from any open message; mail in Nextcloud's own search bar.
- Follows Nextcloud's light, dark and high-contrast themes, and works at
  phone width.

Licence: AGPL-3.0-or-later.

## How it works

```
 browser ──── JMAP (HTTPS, CORS) ────────────▶ mail servers (OAuth accounts)
    │                                             ▲
    │ tokens, accounts, Contacts, Files,         │ JMAP + push
    │ search, JMAP proxy                         │
    ▼                                             │
 Nextcloud app (PHP) ──── JMAP (password and token accounts) ──▶ mail servers
    │        ▲
    │        └── mailboxes, access ──── indexer (Go) ──▶ LiteLLM (embeddings)
    │                                     │
    └──── search by meaning ─────────────▶└──▶ Qdrant (vectors)
```

- For OAuth accounts the browser talks JMAP to the mail server directly:
  listing, reading, flags, moves, drafts, sending, attachments and push (an
  EventSource stream read with `fetch`, because the browser's
  `EventSource` cannot send an `Authorization` header). The first screen is
  one request per account: mailboxes, the inbox query, its threads and their
  emails, chained with JMAP back-references; on a page load the server has
  already fetched it into the page (see Speed). The bodies of the top
  conversations are then fetched in the background, so opening one usually
  needs no network at all.
- Password and token accounts go through the app's JMAP proxy instead, so
  the secret never reaches the browser (see Signing in).
- The PHP app does only what needs Nextcloud: the OAuth hand-shakes and
  keeping each account's refresh token or password, the account list, the
  JMAP proxy, Contacts, Files and share links, and passing search-by-meaning
  queries to the indexer.
- The indexer is a separate Go service. For users who switch search by
  meaning on, it follows each of their mailboxes over JMAP push, embeds new
  mail through LiteLLM and stores the vectors in its own Qdrant. Deleted
  mail is deleted from Qdrant too.

### New mail

- Each account keeps a JMAP push stream open. A change (new mail, a flag
  set in another client, a move) triggers one `Email/changes` and
  `Mailbox/get` request; the visible list is re-queried in place, keeping
  the scroll position and the open conversation. New rows are highlighted
  for a moment, and the unread count of all inboxes shows in the tab title.
- Polling is only the fallback: an account checks every 30 seconds while
  its push stream cannot be opened (two failed attempts in a row), or when
  the server offers no push, as for accounts behind the proxy. Polling stops
  as soon as push works again. Settings shows which accounts are live.
- When the tab becomes visible again, or the network comes back, every
  account checks for changes at once, so nothing missed while the computer
  slept stays missing.

### Notifications

- A desktop notification for each new message; when more than three
  arrive at once, one notification for all of them. Clicking it brings the
  tab forward and opens the message (or the inbox, for several).
- None for mail already read elsewhere, drafts, mail sent from one of the
  user's own addresses, mail in Junk, Trash, Sent or Drafts, or mail in the
  folder on screen while the tab is in front.
- The app never asks for permission on page load. The first time new mail
  arrives while the page is open it offers a "Turn on" bar above the list;
  Settings has a switch as well. The switch and the permission are per
  browser.
- Each notification is tagged with its message, so two open tabs show it
  once.

### Meeting invitations

- A message with an iCalendar part (iTIP REQUEST, CANCEL or REPLY, RFC 5546)
  shows a card above the text: title, time in the viewer's time zone, how
  it repeats, place, the meeting link (Google Meet, Teams, Zoom and others),
  the organiser and the people invited, and the user's Nextcloud events it
  overlaps.
- Accept, Maybe and Decline write the event, with the answer, into the
  user's Nextcloud calendar (the default one, or one chosen on the card) and
  send the REPLY to the organiser from the address the invitation reached,
  as a proper iMIP message (text/calendar; method=REPLY).
- A cancellation's "Remove from calendar" deletes the event, or for one
  occurrence of a series excludes just that date. An attendee's reply to an
  event the user organised updates that attendee's answer. Nothing is
  written or sent without a button press.
- Series and single occurrences are kept apart: an update to one occurrence
  changes only that occurrence, and an invitation older than the copy in
  the calendar is not applied. Time zones are read from the invitation,
  including Outlook's Windows zone names.
- Events are written through Nextcloud's CalDAV backend, which stores them
  without Nextcloud sending mail of its own; a user without a calendar gets
  the usual "Personal" one.

### Add to calendar

A message that describes an event offers "Add to calendar" above its text,
with a pre-filled event to check and save; nothing is ever added by itself.

- schema.org markup (JSON-LD) that airlines, hotels, restaurants and ticket
  shops put in their HTML mail comes first: flights, hotel check-in and
  check-out, table and event reservations, car rental, trains and buses,
  with exact times and places.
- Otherwise the text, read strictly to keep false events away: a date and a
  clock time in the same sentence ("at 23:15 on 14 December", "Thursday at
  10:30", "2027-01-12 14:00"). A date without a time, a time without a
  date, ambiguous numeric dates (03/04), quoted replies and past dates give
  nothing.
- Times are wall times in the viewer's time zone and the event is stored
  with that zone.

### Contacts from signatures

When a sender's signature holds contact details (after the "-- " line or a
closing such as "Best regards"), the message offers "Contact details" (or
"Update contact" for someone already in Contacts). A dialog shows what was
found: name, phone, job title, company, address and website, all editable.
Save adds the contact to the default address book, or fills in the existing
card with that address: a new phone number is added next to the old ones.
Quoted signatures of other people and order numbers or dates are not read.

### Send later, snooze and reminders

- Send later offers tomorrow morning, tomorrow afternoon and Monday morning,
  or any date and time the server allows (30 days on inbuxa). The message is
  submitted with a hold (FUTURERELEASE, `HOLDUNTIL`) and waits in a Scheduled
  folder; "Cancel send" there puts it back into the composer. Once it has
  gone out, Nextcloud files it under Sent.
- Snooze (the alarm clock in the reader, or `b`) moves the conversation to a
  Snoozed folder until later today, tomorrow, the weekend, next week or a
  chosen time. "Unsnooze" brings it back at once.
- "Remind me if no reply" (the bell in the composer) is set before sending.
  At the chosen time, if nobody but you wrote in the conversation, the sent
  message comes back to the Inbox marked "No reply yet".
- Snoozes, reminders and the filing of scheduled mail are run by a Nextcloud
  background job, so they happen with every browser closed; with Nextcloud's
  system cron every five minutes they are at most five minutes late. A
  message that comes back is imported again from its own copy on the mail
  server with the current time, which puts it at the top of the Inbox
  without changing its conversation.
- The jobs are rows in the app's `tidings_jobs` table in the Nextcloud
  database; removing a mailbox removes its jobs.

### Out of office and rules

Settings has "Out of office" and "Rules" for every mailbox whose server
offers them (JMAP VacationResponse and Sieve, RFC 9661).

- Out of office: on or off, an optional first and last day, a subject and a
  message. The server answers each sender once.
- Rules: when From, To or Cc, Subject or the mailing list contains a text,
  move the mail to a folder, and optionally mark it read. The first matching
  rule wins. A new rule can also move matching mail already in the Inbox.
- Block sender (in a message's menu): their mail goes to Junk from then on,
  and what they already sent is moved there. Blocked senders are listed
  under Rules, with Unblock.
- All of it is one Sieve script named `tidings` on the mail server, with the
  rules kept as JSON in a comment at its top. A mail server runs one script
  at a time, and some (inbuxa, Stalwart) keep out of office as a script of
  its own; while rules exist, the `tidings` script includes the
  out-of-office script and any script of the user's own, so neither is
  switched off.

### Unsubscribe and print

- A message from a mailing list (List-Unsubscribe, RFC 2369) shows
  "Unsubscribe". One-click links (RFC 8058) are posted by Nextcloud, which
  refuses local and private addresses; otherwise a mailto: link sends the
  request from your mailbox, or the list's web page opens.
- Print (in a message's menu, or the printer in the reader for the whole
  conversation) prints a clean page: subject, sender, recipients, date,
  text and attachment names. Remote images are left out, as on screen.

### Email links

Settings > Email links > Use Tidings offers Tidings to the browser as the
handler for `mailto:` links (`navigator.registerProtocolHandler`, which
browsers confirm with the user). A link then opens Tidings with the
composer filled in from it: recipients, Cc, Bcc, subject and body
(RFC 6068). Browsers no longer let a page check whether it is the handler,
so Settings only shows that the browser was asked. Safari does not offer
this.

### Several accounts

- Each mailbox is an account of its own with its own sign-in, folders,
  identities and push stream. One account failing (a revoked sign-in, a
  server that is down) shows a "Signed out" or "Not reachable" line in the
  sidebar and leaves the others working.
- With two or more accounts the sidebar starts with the combined folders:
  All inboxes, and All Sent, All Drafts, All Archive, All Junk and All
  Trash for the roles at least one account has (JMAP mailbox roles). A
  combined folder loads each account's folder a page at a time and merges
  them by date; it only shows mail down to the point where every account is
  known to be complete, and scrolling loads the next page of exactly the
  accounts that hold the list back.
- Search covers the open account, or every account from All inboxes.
- New messages come from the account in view. Replies and forwards come
  from the account the mail arrived in, and from the identity it was
  addressed to. The From menu lists every identity of every account;
  changing it swaps the signature, and attachments of a forward are copied
  to the new account.

### Signing in to mailboxes

Each Nextcloud user adds their own mailboxes. Nextcloud never shows a
mailbox's secret to the browser, and never stores one in plain text.

- The main way is the mail server's own sign-in page (OAuth 2.0
  authorisation code with PKCE). Nextcloud never sees the mail password.
- For the admin's mail server the client ID is the URL of
  `/apps/tidings/oauth/client.json` on the Nextcloud instance (an OAuth
  client ID metadata document). The mail server reads the client's name and
  allowed redirect from it, so nothing has to be registered on the mail
  server. Stalwart supports this out of the box. Servers that only accept
  clients their admin registered (inbuxa) take the registered client ID in
  the `oauth_client_id` setting instead, with
  `https://<nextcloud>/apps/tidings/oauth/callback` as its redirect URI; it
  also covers other addresses of the same server. Other servers use the
  metadata document when their metadata says
  `client_id_metadata_document_supported`, or else dynamic client
  registration (RFC 7591), once per server.
- Adding a further mailbox on the same server asks the server for its
  sign-in form (`prompt=login`) even if the browser is still signed in
  there, so another login can be used. Signing in to a mailbox that is
  already connected renews it instead of listing it twice.
- Servers without OAuth for apps (Fastmail, Cyrus, Apache James) take a
  password, app password or API token. The address can be an email address
  (the server is found through its `_jmap._tcp` SRV record, RFC 8620) or
  the server's address. The secret is checked against the server before it
  is stored.
- Every secret (refresh token, password or token) is a separate entry in
  Nextcloud's credentials store, encrypted with the instance secret. The
  browser only receives OAuth access tokens, which expire within an hour,
  and asks Nextcloud for a new one when needed. A password or API token
  never reaches the browser: such accounts reach their server through the
  app's JMAP proxy, which adds the secret on the server and only ever
  forwards to the URLs of that account's own JMAP session.
- A refresh runs under a per-account lock, so the browser and the indexer
  never race each other with a rotating refresh token.
- Removing a mailbox revokes the grant at the mail server and deletes the
  mailbox's search vectors.
- Accounts of the first version (one mailbox per user) become the first
  account on the main server.

Why this and not the alternatives:

- Storing a mail or app password in Nextcloud for every account would put a
  long-lived secret either in the browser (for direct JMAP) or behind a PHP
  proxy for every request; OAuth avoids both where the server offers it.
- A PHP JMAP proxy for every account would put Nextcloud's request start-up
  (90 ms per request here, against 7 ms for the JMAP request itself, see
  Speed) on every mail action. Only password and token accounts pay it.
- Single sign-on from the Nextcloud login into the mail server would need
  the mail server to trust the same identity provider; this works with any
  mail server that speaks OAuth, with no change on either side.

Each mail server of an OAuth account must allow the Nextcloud origin in
CORS (for Stalwart, the permissive CORS setting; for inbuxa,
`INBUXA_CORS_EXTRA_ORIGINS`).

### Search by meaning

- Off by default for every user, with no question when a mailbox is
  connected; each user switches it on in the app's settings. Only then does
  the indexer read that user's mail, every mailbox of the user, each on its
  own.
- Each mail is cleaned (quoted replies dropped), split into up to six chunks
  of about 1,500 characters with the subject and correspondents repeated on
  each, and embedded. A search is embedded the same way and matched against
  the user's own vectors only.
- One ranking for words and meaning: the mail servers' full-text results,
  their subject matches and the meaning matches are fused by rank
  (reciprocal rank fusion). A mail found by several of them comes first, and
  a word in the subject outranks a newer passing mention. The weak tail of
  meaning matches is dropped; rows found by meaning alone carry a small
  marker. With search by meaning off, the same ranking runs on words alone.
- "Similar messages" (in a message's menu) lists mail like that message
  across every mailbox: by meaning, from the message's own vectors (all of
  its chunks, averaged), together with mail sharing words of its subject.
  Before the message is indexed, or with search by meaning off, the subject
  words alone are used.
- Nextcloud's search bar has a "Mail" section: the same words-and-meaning
  ranking over every connected mailbox (meaning only for users who switched
  it on), one row per conversation, Trash and Junk left out. A result opens
  the conversation in Tidings.
- Progress per mailbox shows in Settings (indexed, pending, last update) and
  as a small mark beside each account in the sidebar: pulsing while it
  indexes, red when it cannot (the reason is in its tooltip).
- One explicit model: the indexer checks at start-up that the configured
  model exists in LiteLLM with mode `embedding` and refuses to start
  otherwise. If the model or Qdrant is down, search says so above the
  full-text results; it never quietly switches to another model.
- The indexer has its own Qdrant on a private network: mail is private, so
  it shares neither a database nor an API key with other services, and its
  data can be dropped or backed up on its own. All users share one
  collection, split by a tenant field on every point, which is how Qdrant
  recommends serving many small tenants. Every point also carries its
  account, and every search and delete names the accounts as well; results
  are grouped by account and email id together, because two servers can use
  the same email ids.
- A search from All inboxes covers every mailbox; from a folder, only that
  mailbox.
- Removing a mailbox deletes its vectors; switching search by meaning off,
  or removing the user, deletes all of the user's vectors.

## Speed

Measured on the live server with the same Nextcloud user, the same test
mailbox (about 310 messages) and the same browser, warm cache, median of 7
page loads (`npx playwright test --project perf`, 2026-11-22, server load
average around 13 at the time):

| | Tidings | Nextcloud Mail |
|---|---|---|
| Inbox visible after opening the app | 1.21 s | 3.60 s |
| Open a recent message | 67 ms | 132 ms |
| Open a message further down | 64 ms | 103 ms |

Most of the remaining inbox time is Nextcloud itself: every Nextcloud page
loads and runs over a hundred scripts of other apps. The page therefore
arrives with the inbox already in it (the server fetches it over JMAP while
rendering the page, two requests of a few milliseconds each), so the list
is drawn as soon as the app's own script runs, without waiting for those
other scripts. Before this change the rows appeared at about 1.8 s.

With several accounts, the page carries the inbox of the view that was open
last: one account, or every account of All inboxes (up to four). Only
accounts on the admin's mail server are fetched while the page renders,
since another server could be slow and would hold up the whole page; the
browser loads those itself straight after.

For scale, from the same browser: one round trip to a Nextcloud PHP route
took 90 ms (median), while the whole first-screen JMAP request straight to
the mail server (mailboxes, inbox query, threads and their emails) took
7 ms. That gap is why mail actions go to the mail server directly and not
through PHP.

## Requirements

- Nextcloud 30 to 35, PHP 8.3 or later.
- A JMAP mail server with OAuth sign-in and CORS open to the Nextcloud
  origin, or any JMAP server with a password or API token (tested with
  Stalwart 1.0 and inbuxa). Features beyond plain JMAP mail appear only when
  the server offers them: Send later needs FUTURERELEASE, out of office
  VacationResponse, rules JMAP Sieve. A server that does not know the
  Snoozed or Scheduled folder roles gets plain folders of those names.
- The Contacts app, for autocomplete and saving contacts.
- Nextcloud background jobs on system cron, for snooze, reminders and filing
  scheduled mail.
- For Send later, out of office and rules: a mail server with FUTURERELEASE,
  JMAP VacationResponse and JMAP Sieve (inbuxa has all three).
- For search by meaning: Docker for the indexer and Qdrant, and a LiteLLM
  proxy with an embedding model.

## Install

Build and copy the app into Nextcloud:

```sh
./deploy.sh                       # builds the front end, installs or updates
ENABLE_GROUPS="admin" ./deploy.sh # first install for some groups only
```

Raise `<version>` in `appinfo/info.xml` with every front-end change:
Nextcloud's cache-busting value for `js/` and `css/` comes from the app
version, and a browser holding an older stylesheet next to a newer script
shows an unstyled page. `deploy.sh` refuses to install changed assets under
an unchanged version.

After installing, `deploy.sh` reads Nextcloud's public `status.php` and
runs `occ upgrade` again until it no longer reports "update needed":
Nextcloud can still hold the old app version in its cache during the first
upgrade, and would then answer every request with 503 until someone ran the
upgrade by hand.

`deploy.sh` targets the Nextcloud AIO container `nextcloud-aio-nextcloud`;
set `CONTAINER` for another one. On a non-AIO server, copy `appinfo`, `lib`,
`templates`, `img`, `js`, `css` and `LICENSE` into `custom_apps/tidings` and
run `occ app:enable tidings`.

Then, under Administration settings > Groupware, or with occ:

```sh
occ config:app:set tidings jmap_url --value=https://mail.example.com
occ config:app:set tidings oauth_client_id --value=...   # only for servers that need a registered client
occ config:app:set tidings link_threshold_mb --value=10 --type=integer
```

| Setting | Meaning |
|---|---|
| `jmap_url` | Mail server base URL. The JMAP session is `<url>/.well-known/jmap`, OAuth metadata `<url>/.well-known/oauth-authorization-server`. |
| `oauth_client_id` | The OAuth client registered for this Nextcloud on that server, for servers that only accept registered clients (inbuxa). Empty: the client ID metadata document (Stalwart). |
| `link_threshold_mb` | Files larger than this go out as share links (default 10). Files are also sent as links when attaching them would exceed the server's per-message limit. |
| `indexer_url` | The indexer, e.g. `http://tidings-indexer:8080`. Empty: search by meaning is not offered. |
| `indexer_secret` | Shared secret with the indexer (stored as a sensitive value). |

Large files sent as links are uploaded to a "Mail attachments" folder in the
sender's Nextcloud and shared read-only by public link.

The mail server's own limits come from its JMAP session and are checked
before anything is uploaded: `maxSizeUpload`, `maxSizeAttachmentsPerEmail`
and, when stated, the submission `SIZE`. The attach buttons show the limit.
A file that would break one is not uploaded; it waits in the composer with
the limit and a one-click "Send as link", and Send turns any such file into
a share link by itself, so a large file never blocks sending.

### The indexer

```sh
cd deploy
cp .env.example .env && chmod 600 .env   # fill in every value
install -d -o 65532 -g 65532 data/indexer
mkdir -p data/qdrant
docker compose up -d --build
```

Then set `indexer_url` and `indexer_secret` in Nextcloud (the secret is the
`INDEXER_SECRET` from `.env`):

```sh
occ config:app:set tidings indexer_url --value=http://tidings-indexer:8080
occ config:app:set tidings indexer_secret --value=... --sensitive --lazy
```

| Variable | Meaning |
|---|---|
| `NEXTCLOUD_URL` | Nextcloud base URL as the indexer reaches it. |
| `INDEXER_SECRET` | Shared secret, at least 32 characters. |
| `LITELLM_URL`, `LITELLM_KEY` | LiteLLM proxy and a virtual key for the indexer. |
| `EMBEDDING_MODEL` | LiteLLM model name; must have mode `embedding`. |
| `QDRANT_API_KEY`, `QDRANT_COLLECTION` | The bundled Qdrant's key and the collection name. |

Every variable is required; the indexer reports all missing ones at once and
does not start. The compose file puts the indexer on Nextcloud AIO's
`nextcloud-aio` network (so Nextcloud reaches it by name and it reaches
LiteLLM) and Qdrant on a private network only.

The indexer polls Nextcloud every minute for the mailboxes to index (each
account of each user who switched search by meaning on), asks Nextcloud for
short-lived access per mailbox, and keeps per-mailbox progress in
`data/indexer/state.db`. New mail is indexed within seconds through JMAP
push; a full resync runs every ten minutes.

## Keyboard

`c` new message, `/` search, `j` / `k` next and previous conversation,
`r` reply, `a` reply all, `f` forward, `e` archive, `#` delete, `!` junk,
`s` star, `u` mark unread, `Shift+I` mark read, `Esc` close,
`Ctrl+Enter` send, `?` all shortcuts.

## Development

```sh
npm ci
npx vite build          # js/ and css/
npm test                # front-end unit tests (Vitest)
npm run typecheck
composer install && vendor/bin/phpunit         # PHP unit tests
cd indexer && ./run-go.sh go test -race ./...  # Go tests
cd indexer && ./scripts/test-qdrant.sh         # Go tests against a real Qdrant
```

End-to-end tests run against a real Nextcloud with the app installed, a real
mail server and three test mailboxes. They seed the first and third
mailboxes (stored with JMAP `Email/set`), sign in, connect the first
mailbox through the OAuth pages, add the others (OAuth on the same server,
OAuth through a second address of that server, and a password through the
proxy), and send mail only between the three test mailboxes:

```sh
export NC_URL=https://cloud.example.com NC_USER=... NC_PASS=...
export MAIL_USER=test1@example.com MAIL_PASS=... MAIL_USER2=test2@example.com MAIL_PASS2=...
export MAIL_USER3=test3@example.com MAIL_PASS3=...
export JMAP_URL=https://mail.example.com
npx playwright test --project desktop --project phone
```

The multi-account test also adds a mailbox at `jmap.example.com`, a
second address of the test server; change it in `e2e/multi.spec.ts` for
another server.

Screenshots of every screen land in `e2e/screenshots/`.

Code layout:

- `lib/` PHP: `Controller/` thin HTTP layer, `Service/` OAuth, tokens,
  Contacts, Files, indexer client, `Http/` upstream HTTP helper.
- `src/` front end (Vue 3, TypeScript): `jmap/` the JMAP client and live
  updates, `mail/` state (`state.ts`), accounts and live updates
  (`accounts.ts`), lists and actions (`store.ts`), the unified inbox
  (`unified.ts`), drafts and sending (`outgoing.ts`, `compose.ts`) and HTML
  handling, `search/` result merging, `components/` the screens.
- `lib/` adds `Service/AccountStore` (accounts and their encrypted
  secrets), `Service/JmapProxy` (password and token accounts) and
  `Service/ServerDiscovery` (finding a server from an address).
- `indexer/` the Go service: `internal/mailbox` (one account of one user),
  `jmap`, `nextcloud`, `embed`, `qdrant`, `mailtext` (cleaning and
  chunking), `store`, `indexer` (workers), `api`.
- `deploy/` the indexer's compose file.

## Credits

The HTML sanitising approach (DOMPurify configuration and the guard on
`data:` URIs) follows Bulwark webmail's `lib/email-sanitization.ts`
(AGPL-3.0, https://github.com/bulwarkmail/webmail). Mail bodies are also
shown in a script-free sandboxed frame with its own Content-Security-Policy
that blocks remote content until the reader asks for it.
