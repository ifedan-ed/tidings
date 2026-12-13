# Developing Tidings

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
