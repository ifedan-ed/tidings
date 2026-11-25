#!/usr/bin/env bash
# Run a Go command in the pinned toolchain image, so the host's Go version
# does not matter. Usage: ./run-go.sh go test ./...
# Extra docker flags (e.g. -e QDRANT_TEST_URL=..., --network ...) go in
# GO_DOCKER_ARGS.
set -euo pipefail
cd "$(dirname "$0")"
exec docker run --rm \
	-v "$PWD":/src -w /src \
	-v tidings-gomod:/go/pkg/mod \
	-e GOFLAGS=-buildvcs=false \
	${GO_DOCKER_ARGS:-} \
	golang:1.27.3-trixie "$@"
