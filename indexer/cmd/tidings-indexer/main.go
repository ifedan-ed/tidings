// Command tidings-indexer embeds the mail of Tidings users who switched on
// search by meaning, keeps the vectors in Qdrant up to date by following
// JMAP push, and answers searches for the Nextcloud app.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"syscall"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/api"
	"github.com/ifedan-ed/tidings/indexer/internal/config"
	"github.com/ifedan-ed/tidings/indexer/internal/embed"
	"github.com/ifedan-ed/tidings/indexer/internal/indexer"
	"github.com/ifedan-ed/tidings/indexer/internal/nextcloud"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
	"github.com/ifedan-ed/tidings/indexer/internal/store"
)

// embedConcurrency caps embedding calls in flight across all users.
const embedConcurrency = 2

func main() {
	healthcheck := flag.Bool("healthcheck", false, "probe /healthz on LISTEN_ADDR and exit 0 if it answers (for the container healthcheck)")
	flag.Parse()
	if *healthcheck {
		os.Exit(probe())
	}
	log := slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: slog.LevelInfo}))
	if err := run(log); err != nil {
		log.Error("stopped", "error", err)
		os.Exit(1)
	}
}

func run(log *slog.Logger) error {
	cfg, err := config.FromEnv()
	if err != nil {
		return err
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	st, err := store.Open(filepath.Join(cfg.DataDir, "state.db"))
	if err != nil {
		return fmt.Errorf("open state: %w", err)
	}
	defer st.Close()

	emb := embed.New(cfg.LiteLLMURL, cfg.LiteLLMKey, cfg.EmbeddingModel, embedConcurrency)
	vec := qdrant.New(cfg.QdrantURL, cfg.QdrantAPIKey, cfg.QdrantCollection)
	nc := nextcloud.New(cfg.NextcloudURL, cfg.IndexerSecret)
	mgr := indexer.New(nc, emb, vec, st, cfg.EmbeddingModel, indexer.DefaultTimings, log)

	srv := &http.Server{
		Addr:              cfg.ListenAddr,
		Handler:           (&api.Server{Secret: cfg.IndexerSecret, Backend: mgr, Health: health{emb, vec}, Log: log}).Handler(),
		ReadHeaderTimeout: 10 * time.Second,
	}
	serveErr := make(chan error, 1)
	go func() { serveErr <- srv.ListenAndServe() }()
	log.Info("listening", "addr", cfg.ListenAddr, "model", cfg.EmbeddingModel, "collection", cfg.QdrantCollection)

	// The API is up during start-up so users see why search is not working
	// yet. Configuration mistakes end the process; outages are waited out.
	if err := startup(ctx, log, mgr, emb, vec); err != nil {
		_ = srv.Close()
		return err
	}
	go mgr.Run(ctx)
	go watchHealth(ctx, log, emb, vec)

	select {
	case <-ctx.Done():
	case err := <-serveErr:
		return err
	}
	shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	return srv.Shutdown(shutdown)
}

// startup checks the model, learns its vector size from a probe, and
// makes sure the collection fits it.
func startup(ctx context.Context, log *slog.Logger, mgr *indexer.Manager, emb *embed.Client, vec *qdrant.Client) error {
	for {
		err := func() error {
			if err := emb.CheckModel(ctx); err != nil {
				return err
			}
			probe, err := emb.Embed(ctx, []string{"dimension probe"})
			if err != nil {
				return err
			}
			return vec.EnsureCollection(ctx, len(probe[0]))
		}()
		if err == nil {
			log.Info("ready")
			return nil
		}
		if !errors.Is(err, embed.ErrUnavailable) && !errors.Is(err, qdrant.ErrUnavailable) {
			return err
		}
		mgr.SetNotReady(err.Error())
		log.Warn("waiting for dependencies", "error", err)
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(30 * time.Second):
		}
	}
}

// watchHealth refreshes the health flags so status reflects an outage even
// when no indexing is happening.
func watchHealth(ctx context.Context, log *slog.Logger, emb *embed.Client, vec *qdrant.Client) {
	t := time.NewTicker(time.Minute)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		}
		if err := emb.CheckModel(ctx); err != nil {
			log.Warn("model check failed", "error", err)
		}
		if err := vec.Ping(ctx); err != nil {
			log.Warn("qdrant check failed", "error", err)
		}
	}
}

type health struct {
	emb *embed.Client
	vec *qdrant.Client
}

func (h health) ModelOK() bool  { return h.emb.Healthy() }
func (h health) QdrantOK() bool { return h.vec.Healthy() }

func probe() int {
	addr := os.Getenv("LISTEN_ADDR")
	_, port, err := net.SplitHostPort(addr)
	if err != nil {
		return 1
	}
	c := http.Client{Timeout: 3 * time.Second}
	resp, err := c.Get("http://127.0.0.1:" + port + "/healthz")
	if err != nil {
		return 1
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return 1
	}
	return 0
}
