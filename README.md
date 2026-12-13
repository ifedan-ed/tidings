# Tidings

A fast mail app for Nextcloud, for mailboxes on a JMAP server such as
Stalwart.

- Opens the inbox in one request to the mail server, without a sync into
  Nextcloud's database; new mail appears by itself through JMAP push.
- Several mailboxes per Nextcloud user, with combined folders across all of
  them.
- Meeting invitations with Accept, Maybe and Decline that update your
  Nextcloud calendar; "Add to calendar" for bookings a message mentions.
- Send later, snooze, "Remind me if no reply", out of office and rules, all
  run by the mail server.
- Recipients from Nextcloud Contacts; large files sent as Nextcloud share
  links.
- Optional search by meaning, combined with the mail server's full-text
  search.
- Nextcloud's light, dark and high-contrast themes, and phone width.

[docs/how-it-works.md](docs/how-it-works.md) has every feature, how each
works, the speed measured against Nextcloud Mail and the keyboard
shortcuts.

## Install

Nextcloud 30 to 35 with PHP 8.3 or later, and a JMAP mail server:

```sh
./deploy.sh                       # builds the front end, installs or updates
occ config:app:set tidings jmap_url --value=https://mail.example.com
```

[docs/install.md](docs/install.md) has the requirements, the settings and
installing on a server without Nextcloud AIO;
[deploy/README.md](deploy/README.md) the indexer for search by meaning.

## Development

[docs/development.md](docs/development.md) has the build, every test suite,
the end-to-end tests against a real Nextcloud and mail server, and the code
layout.

## Credits

The HTML sanitising approach (DOMPurify configuration and the guard on
`data:` URIs) follows Bulwark webmail's `lib/email-sanitization.ts`
(AGPL-3.0, https://github.com/bulwarkmail/webmail). Mail bodies are also
shown in a script-free sandboxed frame with its own Content-Security-Policy
that blocks remote content until the reader asks for it.

Licence: AGPL-3.0-or-later.
