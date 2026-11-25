package nextcloud

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
)

func TestMailboxesAndToken(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer sekrit" {
			w.WriteHeader(401)
			return
		}
		switch r.URL.Path {
		case "/apps/tidings/api/indexer/mailboxes":
			// An entry without an account is ignored, never indexed.
			w.Write([]byte(`{"mailboxes":[{"user":"dan","account":"a1"},{"user":"dan","account":"b2"},{"user":"ann","account":""}]}`))
		case "/apps/tidings/api/indexer/token":
			var body map[string]string
			json.NewDecoder(r.Body).Decode(&body)
			switch body["user"] + "/" + body["account"] {
			case "dan/b2":
				w.Write([]byte(`{"authorization":"Basic eDp5","expiresAt":2000000000,"sessionUrl":"https://mail/.well-known/jmap"}`))
			case "gone/a1":
				w.WriteHeader(409)
				w.Write([]byte(`{"code":"not_connected"}`))
			default:
				w.WriteHeader(403)
			}
		}
	}))
	defer srv.Close()
	c := New(srv.URL, "sekrit")
	boxes, err := c.Mailboxes(context.Background())
	if err != nil || len(boxes) != 2 || boxes[1] != (mailbox.Mailbox{User: "dan", Account: "b2"}) {
		t.Fatalf("mailboxes %v %v", boxes, err)
	}
	tok, err := c.Token(context.Background(), mailbox.Mailbox{User: "dan", Account: "b2"})
	if err != nil || tok.Authorization != "Basic eDp5" {
		t.Fatalf("token %v %v", tok, err)
	}
	if _, err := c.Token(context.Background(), mailbox.Mailbox{User: "gone", Account: "a1"}); !errors.Is(err, ErrStopUser) {
		t.Fatalf("409 should stop the mailbox, got %v", err)
	}
	if _, err := c.Token(context.Background(), mailbox.Mailbox{User: "off", Account: "a1"}); !errors.Is(err, ErrStopUser) {
		t.Fatalf("403 should stop the mailbox, got %v", err)
	}
	bad := New(srv.URL, "wrong")
	if _, err := bad.Mailboxes(context.Background()); err == nil {
		t.Fatal("401 must be an error, not an empty list")
	}
}

func TestMailboxesMissingFieldIsAnError(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write([]byte(`{}`)) }))
	defer srv.Close()
	if _, err := New(srv.URL, "s").Mailboxes(context.Background()); err == nil {
		t.Fatal("want error")
	}
}
