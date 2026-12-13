# The indexer (search by meaning)

```sh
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

The Go code is in ../indexer.
