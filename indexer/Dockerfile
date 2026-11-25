# Build a static binary, then ship it alone in a distroless image that runs
# as a non-root user. No shell in the final image; the container healthcheck
# uses the binary's own -healthcheck flag.
FROM golang:1.27.3-trixie AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/tidings-indexer ./cmd/tidings-indexer

FROM gcr.io/distroless/static-debian12:nonroot
COPY --from=build /out/tidings-indexer /tidings-indexer
USER nonroot:nonroot
EXPOSE 8080
ENTRYPOINT ["/tidings-indexer"]
