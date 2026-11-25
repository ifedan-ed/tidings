package api

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/ifedan-ed/tidings/indexer/internal/embed"
	"github.com/ifedan-ed/tidings/indexer/internal/indexer"
	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
)

type fakeBackend struct {
	searchErr error
	forgotten *[]mailbox.Mailbox
}

func (f fakeBackend) Status(user string) (indexer.Status, error) {
	return indexer.Status{User: user, Accounts: []indexer.AccountStatus{{Account: "a1", State: "idle"}}}, nil
}
func (f fakeBackend) Search(_ context.Context, user string, accounts []string, q string, limit int) ([]qdrant.Hit, error) {
	if f.searchErr != nil {
		return nil, f.searchErr
	}
	return []qdrant.Hit{{Account: accounts[0], EmailID: "E" + fmt.Sprint(limit), Score: 0.9}}, nil
}
func (f fakeBackend) Similar(_ context.Context, user string, accounts []string, account, emailID string, limit int) ([]qdrant.Hit, error) {
	if emailID == "new" {
		return nil, qdrant.ErrNotIndexed
	}
	return []qdrant.Hit{{Account: accounts[0], EmailID: "like-" + emailID, Score: 0.8}}, nil
}
func (f fakeBackend) Sync(context.Context, string) error       { return indexer.ErrUnknownUser }
func (f fakeBackend) ForgetUser(context.Context, string) error { return nil }
func (f fakeBackend) ForgetMailbox(_ context.Context, m mailbox.Mailbox) error {
	*f.forgotten = append(*f.forgotten, m)
	return nil
}

type okHealth struct{}

func (okHealth) ModelOK() bool  { return true }
func (okHealth) QdrantOK() bool { return false }

func do(t *testing.T, h http.Handler, method, path, auth, body string) (int, string) {
	req := httptest.NewRequest(method, path, strings.NewReader(body))
	if auth != "" {
		req.Header.Set("Authorization", "Bearer "+auth)
	}
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	b, _ := io.ReadAll(rec.Body)
	return rec.Code, string(b)
}

func TestRoutes(t *testing.T) {
	var forgotten []mailbox.Mailbox
	s := &Server{Secret: "secret", Backend: fakeBackend{forgotten: &forgotten}, Health: okHealth{}, Log: slog.New(slog.DiscardHandler)}
	h := s.Handler()
	if code, body := do(t, h, "GET", "/healthz", "", ""); code != 200 || !strings.Contains(body, `"qdrant":false`) {
		t.Fatalf("healthz %d %s", code, body)
	}
	if code, _ := do(t, h, "GET", "/v1/users/dan", "wrong", ""); code != 401 {
		t.Fatalf("want 401, got %d", code)
	}
	if code, body := do(t, h, "GET", "/v1/users/dan", "secret", ""); code != 200 || !strings.Contains(body, `"user":"dan"`) || !strings.Contains(body, `"account":"a1"`) {
		t.Fatalf("status %d %s", code, body)
	}
	if code, body := do(t, h, "POST", "/v1/search", "secret", `{"user":"dan","accounts":["b2"],"query":"flights","limit":500}`); code != 200 || !strings.Contains(body, `"emailId":"E100"`) || !strings.Contains(body, `"account":"b2"`) {
		t.Fatalf("search %d %s (limit should be capped at 100)", code, body)
	}
	if code, _ := do(t, h, "POST", "/v1/search", "secret", `{"user":"dan"}`); code != 400 {
		t.Fatalf("want 400, got %d", code)
	}
	if code, _ := do(t, h, "POST", "/v1/search", "secret", `{"user":"dan","query":"x"}`); code != 400 {
		t.Fatalf("a search without accounts must be refused, got %d", code)
	}
	if code, _ := do(t, h, "POST", "/v1/users/dan/sync", "secret", ""); code != 404 {
		t.Fatalf("unknown user sync want 404, got %d", code)
	}
	if code, _ := do(t, h, "DELETE", "/v1/users/dan", "secret", ""); code != 200 {
		t.Fatalf("forget %d", code)
	}
	if code, _ := do(t, h, "DELETE", "/v1/users/dan/accounts/b2", "secret", ""); code != 200 || len(forgotten) != 1 || forgotten[0] != (mailbox.Mailbox{User: "dan", Account: "b2"}) {
		t.Fatalf("forget account %d %v", code, forgotten)
	}
}

func TestSearchOutageIs503WithMessage(t *testing.T) {
	s := &Server{Secret: "secret", Backend: fakeBackend{searchErr: fmt.Errorf("%w: connection refused", embed.ErrUnavailable)}, Health: okHealth{}, Log: slog.New(slog.DiscardHandler)}
	code, body := do(t, s.Handler(), "POST", "/v1/search", "secret", `{"user":"dan","accounts":["a1"],"query":"x","limit":5}`)
	if code != 503 || !strings.Contains(body, "The embedding model is not reachable") {
		t.Fatalf("%d %s", code, body)
	}
}

func TestSimilar(t *testing.T) {
	s := &Server{Secret: "secret", Backend: fakeBackend{}, Health: okHealth{}, Log: slog.New(slog.DiscardHandler)}
	h := s.Handler()
	if code, body := do(t, h, "POST", "/v1/similar", "secret", `{"user":"u","accounts":["a1"],"account":"a1","emailId":"E1","limit":5}`); code != 200 || !strings.Contains(body, `"emailId":"like-E1"`) {
		t.Fatalf("similar: %d %s", code, body)
	}
	if code, body := do(t, h, "POST", "/v1/similar", "secret", `{"user":"u","accounts":["a1"],"account":"a1","emailId":"new"}`); code != 404 || !strings.Contains(body, "not indexed yet") {
		t.Fatalf("not indexed: %d %s", code, body)
	}
	if code, _ := do(t, h, "POST", "/v1/similar", "secret", `{"user":"u","accounts":["a1"]}`); code != 400 {
		t.Fatalf("missing fields: %d", code)
	}
	if code, _ := do(t, h, "POST", "/v1/similar", "wrong", `{}`); code != 401 {
		t.Fatalf("auth: %d", code)
	}
}
