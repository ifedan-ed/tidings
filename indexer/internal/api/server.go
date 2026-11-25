// Package api is the indexer's HTTP interface, used only by the Tidings
// Nextcloud app. Every route but /healthz needs the shared secret.
package api

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"strings"
	"unicode/utf8"

	"github.com/ifedan-ed/tidings/indexer/internal/embed"
	"github.com/ifedan-ed/tidings/indexer/internal/indexer"
	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
)

// Backend is what the API needs from the indexer.
type Backend interface {
	Status(user string) (indexer.Status, error)
	Search(ctx context.Context, user string, accounts []string, query string, limit int) ([]qdrant.Hit, error)
	Similar(ctx context.Context, user string, accounts []string, account, emailID string, limit int) ([]qdrant.Hit, error)
	Sync(ctx context.Context, user string) error
	ForgetUser(ctx context.Context, user string) error
	ForgetMailbox(ctx context.Context, m mailbox.Mailbox) error
}

// Health reports dependency health for /healthz.
type Health interface {
	ModelOK() bool
	QdrantOK() bool
}

// Server holds the handlers.
type Server struct {
	Secret  string
	Backend Backend
	Health  Health
	Log     *slog.Logger
}

// Handler builds the router.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", s.healthz)
	mux.Handle("GET /v1/users/{user}", s.auth(s.status))
	mux.Handle("POST /v1/users/{user}/sync", s.auth(s.sync))
	mux.Handle("DELETE /v1/users/{user}", s.auth(s.forget))
	mux.Handle("DELETE /v1/users/{user}/accounts/{account}", s.auth(s.forgetAccount))
	mux.Handle("POST /v1/search", s.auth(s.search))
	mux.Handle("POST /v1/similar", s.auth(s.similar))
	return mux
}

func (s *Server) auth(next http.HandlerFunc) http.Handler {
	want := []byte("Bearer " + s.Secret)
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got := []byte(r.Header.Get("Authorization"))
		if subtle.ConstantTimeCompare(got, want) != 1 {
			writeErr(w, http.StatusUnauthorized, "Unauthorised.")
			return
		}
		next(w, r)
	})
}

func (s *Server) healthz(w http.ResponseWriter, _ *http.Request) {
	// ok is liveness only. A model outage is reported, not hidden, but it
	// must not make Docker think the process itself is broken.
	writeJSON(w, http.StatusOK, map[string]bool{"ok": true, "model": s.Health.ModelOK(), "qdrant": s.Health.QdrantOK()})
}

func (s *Server) status(w http.ResponseWriter, r *http.Request) {
	st, err := s.Backend.Status(r.PathValue("user"))
	if err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusOK, st)
}

func (s *Server) sync(w http.ResponseWriter, r *http.Request) {
	if err := s.Backend.Sync(r.Context(), r.PathValue("user")); err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]bool{"accepted": true})
}

func (s *Server) forget(w http.ResponseWriter, r *http.Request) {
	if err := s.Backend.ForgetUser(r.Context(), r.PathValue("user")); err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]bool{"forgotten": true})
}

func (s *Server) forgetAccount(w http.ResponseWriter, r *http.Request) {
	m := mailbox.Mailbox{User: r.PathValue("user"), Account: r.PathValue("account")}
	if m.Account == "" {
		writeErr(w, http.StatusBadRequest, "account is required.")
		return
	}
	if err := s.Backend.ForgetMailbox(r.Context(), m); err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]bool{"forgotten": true})
}

func (s *Server) search(w http.ResponseWriter, r *http.Request) {
	var req struct {
		User     string   `json:"user"`
		Accounts []string `json:"accounts"`
		Query    string   `json:"query"`
		Limit    int      `json:"limit"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 64<<10)).Decode(&req); err != nil {
		writeErr(w, http.StatusBadRequest, "The request is not valid JSON.")
		return
	}
	req.Query = strings.TrimSpace(req.Query)
	if req.User == "" || req.Query == "" || len(req.Accounts) == 0 {
		writeErr(w, http.StatusBadRequest, "user, accounts and query are required.")
		return
	}
	if utf8.RuneCountInString(req.Query) > 500 {
		req.Query = string([]rune(req.Query)[:500])
	}
	req.Limit = max(1, min(req.Limit, 100))
	hits, err := s.Backend.Search(r.Context(), req.User, req.Accounts, req.Query, req.Limit)
	if err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"results": hits})
}

// similar answers "messages like this one".
func (s *Server) similar(w http.ResponseWriter, r *http.Request) {
	var req struct {
		User     string   `json:"user"`
		Accounts []string `json:"accounts"`
		Account  string   `json:"account"`
		EmailID  string   `json:"emailId"`
		Limit    int      `json:"limit"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 64<<10)).Decode(&req); err != nil {
		writeErr(w, http.StatusBadRequest, "The request is not valid JSON.")
		return
	}
	if req.User == "" || req.Account == "" || req.EmailID == "" || len(req.Accounts) == 0 {
		writeErr(w, http.StatusBadRequest, "user, accounts, account and emailId are required.")
		return
	}
	req.Limit = max(1, min(req.Limit, 100))
	hits, err := s.Backend.Similar(r.Context(), req.User, req.Accounts, req.Account, req.EmailID, req.Limit)
	if err != nil {
		s.fail(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"results": hits})
}

// fail maps errors to status codes with messages meant for people.
func (s *Server) fail(w http.ResponseWriter, err error) {
	switch {
	case errors.Is(err, indexer.ErrUnknownUser):
		writeErr(w, http.StatusNotFound, "Search by meaning is not on for this user.")
	case errors.Is(err, qdrant.ErrNotIndexed):
		writeErr(w, http.StatusNotFound, "This message is not indexed yet.")
	case errors.Is(err, embed.ErrUnavailable), errors.Is(err, qdrant.ErrUnavailable), errors.Is(err, indexer.ErrNotReady):
		writeErr(w, http.StatusServiceUnavailable, capitalise(err.Error()))
	default:
		s.Log.Error("request failed", "error", err)
		writeErr(w, http.StatusServiceUnavailable, capitalise(err.Error()))
	}
}

func capitalise(s string) string {
	if s == "" {
		return s
	}
	return strings.ToUpper(s[:1]) + s[1:]
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func writeErr(w http.ResponseWriter, status int, msg string) {
	writeJSON(w, status, map[string]string{"error": msg})
}
