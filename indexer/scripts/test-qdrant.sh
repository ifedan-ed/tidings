#!/usr/bin/env bash
# Integration test against a real Qdrant: starts a throwaway, API-keyed
# Qdrant on its own Docker network, runs the qdrant package tests against
# it, and removes the container and network whatever happens.
set -euo pipefail
cd "$(dirname "$0")/.."
name="tidings-qdrant-test-$$"
key="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
cleanup() {
	docker rm -f "$name" >/dev/null 2>&1 || true
	docker network rm "$name" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker network create "$name" >/dev/null
docker run -d --name "$name" --network "$name" -e QDRANT__SERVICE__API_KEY="$key" \
	--memory 512m qdrant/qdrant:v1.20.2 >/dev/null
GO_DOCKER_ARGS="--network $name -e QDRANT_TEST_URL=http://$name:6333 -e QDRANT_TEST_KEY=$key" \
	./run-go.sh sh -c "for i in \$(seq 1 50); do (exec 3<>/dev/tcp/$name/6333) 2>/dev/null && break; sleep 0.2; done; go test -race -count=1 -v ./internal/qdrant/"
