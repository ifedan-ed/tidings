# Installing Tidings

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

Search by meaning needs the indexer: ../deploy/README.md.
