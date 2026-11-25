package indexer

import (
	"context"
	"errors"
	"log/slog"
	"path/filepath"
	"testing"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/embed"
	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/nextcloud"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
	"github.com/ifedan-ed/tidings/indexer/internal/store"
)

// dan is the mailbox most tests index: account a1 of user dan.
var dan = mailbox.Mailbox{User: "dan", Account: "a1"}

var fastTimings = Timings{PollEvery: 50 * time.Millisecond, ResyncEvery: time.Hour, BackoffMin: 20 * time.Millisecond, BackoffMax: 100 * time.Millisecond}

type rig struct {
	mail *fakeJMAP
	nc   *fakeNextcloud
	vec  *memVectors
	st   *store.Store
	m    *Manager
	stop context.CancelFunc
	done chan struct{}
	path string
}

func newRig(t *testing.T, emails int) *rig {
	mail := newFakeJMAP(t, emails)
	nc := newFakeNextcloud(t, map[string]string{"a1": mail.sessionURL()})
	r := &rig{mail: mail, nc: nc, vec: newMemVectors(), path: filepath.Join(t.TempDir(), "state.db")}
	r.start(t)
	return r
}

// start (re)starts the manager on the same state file.
func (r *rig) start(t *testing.T) {
	st, err := store.Open(r.path)
	if err != nil {
		t.Fatal(err)
	}
	r.st = st
	llm := newFakeLiteLLM(t)
	emb := embed.New(llm.URL, "k", "bge", 2)
	r.m = New(nextcloud.New(r.nc.srv.URL, testSecret), emb, r.vec, st, "bge", fastTimings, slog.New(slog.DiscardHandler))
	ctx, cancel := context.WithCancel(context.Background())
	r.stop = cancel
	r.done = make(chan struct{})
	go func() { r.m.Run(ctx); close(r.done) }()
	t.Cleanup(r.shutdown)
}

func (r *rig) shutdown() {
	if r.stop != nil {
		r.stop()
		<-r.done
		r.st.Close()
		r.stop = nil
	}
}

// status is dan/a1's entry of the user status.
func (r *rig) status(t *testing.T) (AccountStatus, error) {
	s, err := r.m.Status("dan")
	for _, a := range s.Accounts {
		if a.Account == dan.Account {
			return a, err
		}
	}
	return AccountStatus{}, err
}

func (r *rig) indexed(t *testing.T) int {
	n, err := r.st.Count(dan.Key())
	if err != nil {
		t.Fatal(err)
	}
	return n
}

func TestBackfillThenFollowChanges(t *testing.T) {
	r := newRig(t, 250) // three query pages
	eventually(t, "backfill of 250", func() bool { return r.indexed(t) == 250 })
	eventually(t, "idle after backfill", func() bool {
		s, _ := r.status(t)
		return s.State == "idle" && s.Total != nil && *s.Total == 250
	})
	if got := len(r.vec.emails(dan)); got != 250 {
		t.Fatalf("want vectors for 250 emails, got %d", got)
	}

	r.mail.add(fakeEmail{ID: "FLIGHT", Subject: "Your flight to Lagos is confirmed", From: "bookings@airline.example", Body: "Boarding pass for flight AB123 to Lagos, departure gate 12, seat 14C.", At: time.Now()})
	eventually(t, "pushed email indexed", func() bool { return r.vec.emails(dan)["FLIGHT"] })

	r.mail.remove("M005")
	eventually(t, "destroyed email removed", func() bool { return !r.vec.emails(dan)["M005"] })
	if r.indexed(t) != 250 {
		t.Fatalf("count should be 250 after +1 -1, got %d", r.indexed(t))
	}

	hits, err := r.m.Search(context.Background(), "dan", []string{"a1"}, "plane ticket boarding pass Lagos", 5)
	if err != nil {
		t.Fatal(err)
	}
	if len(hits) == 0 || hits[0].EmailID != "FLIGHT" {
		t.Fatalf("the flight mail should rank first: %+v", hits)
	}
	if _, err := r.m.Search(context.Background(), "ann", []string{"a1"}, "x", 5); !errors.Is(err, ErrUnknownUser) {
		t.Fatalf("unknown user must be refused, got %v", err)
	}
}

func TestRestartResumesWithoutReembedding(t *testing.T) {
	r := newRig(t, 120)
	eventually(t, "backfill finished", func() bool { m, _, _ := r.st.Meta(dan.Key()); return m.BackfillDone })
	r.shutdown()
	r.mail.mu.Lock()
	before := r.mail.queries
	r.mail.mu.Unlock()
	r.start(t)
	eventually(t, "running again", func() bool { s, _ := r.status(t); return s.LastSyncAt != nil && s.State == "idle" })
	time.Sleep(100 * time.Millisecond)
	r.mail.mu.Lock()
	after := r.mail.queries
	r.mail.mu.Unlock()
	if after != before {
		t.Fatalf("a finished backfill must not list the mailbox again (%d -> %d queries)", before, after)
	}
}

func TestMailboxChangeWipesOldVectors(t *testing.T) {
	r := newRig(t, 10)
	eventually(t, "backfill", func() bool { return r.indexed(t) == 10 })
	r.shutdown()
	r.mail.mu.Lock()
	r.mail.username = "other@example.com"
	r.mail.accountID = "acc2"
	r.mail.emails = []fakeEmail{{ID: "N1", Subject: "Hello from the new mailbox", Body: "Fresh start.", At: time.Now()}}
	r.mail.mu.Unlock()
	r.start(t)
	eventually(t, "only the new mailbox indexed", func() bool {
		e := r.vec.emails(dan)
		return len(e) == 1 && e["N1"]
	})
	meta, _, _ := r.st.Meta(dan.Key())
	if meta.AccountID != "acc2" || meta.Username != "other@example.com" {
		t.Fatalf("meta not reset: %+v", meta)
	}
}

func TestCannotCalculateChangesReindexes(t *testing.T) {
	r := newRig(t, 5)
	eventually(t, "backfill", func() bool { return r.indexed(t) == 5 })
	// The server forgets every state older than the one after LATE
	// arrives, so the stored state can no longer be used.
	r.mail.mu.Lock()
	r.mail.minState = r.mail.state + 1
	r.mail.mu.Unlock()
	r.mail.add(fakeEmail{ID: "LATE", Subject: "Late arrival", Body: "Something new.", At: time.Now()})
	eventually(t, "re-indexed including LATE", func() bool { return r.vec.emails(dan)["LATE"] && r.indexed(t) == 6 })
}

func TestTokenConflictStopsWorker(t *testing.T) {
	mail := newFakeJMAP(t, 3)
	nc := newFakeNextcloud(t, map[string]string{"a1": mail.sessionURL()})
	nc.tokenCode = 409
	r := &rig{mail: mail, nc: nc, vec: newMemVectors(), path: filepath.Join(t.TempDir(), "s.db")}
	r.start(t)
	eventually(t, "error state", func() bool {
		s, _ := r.status(t)
		return s.State == "error" && s.Error != nil && *s.Error == "The mailbox is not connected in Nextcloud."
	})
	// The worker must not hammer Nextcloud: it stopped, so only polls
	// restart it (once per poll at most).
	nc.mu.Lock()
	calls := nc.tokenCalls
	nc.mu.Unlock()
	if calls > 20 {
		t.Fatalf("too many token calls: %d", calls)
	}
}

func TestExpiredTokenIsRefreshedOnce(t *testing.T) {
	mail := newFakeJMAP(t, 3)
	mail.validTokens = map[string]bool{"fresh": true}
	nc := newFakeNextcloud(t, map[string]string{"a1": mail.sessionURL()})
	nc.token = "stale"
	r := &rig{mail: mail, nc: nc, vec: newMemVectors(), path: filepath.Join(t.TempDir(), "s.db")}
	r.start(t)
	time.Sleep(100 * time.Millisecond)
	nc.mu.Lock()
	nc.token = "fresh" // Nextcloud has renewed it by now
	nc.mu.Unlock()
	eventually(t, "indexed with the fresh token", func() bool { return r.indexed(t) == 3 })
}

func TestPollForgetsUnlistedMailboxesButNotOnFailure(t *testing.T) {
	r := newRig(t, 4)
	eventually(t, "backfill", func() bool { return r.indexed(t) == 4 })

	r.nc.mu.Lock()
	r.nc.failList = true
	r.nc.mu.Unlock()
	time.Sleep(200 * time.Millisecond) // several failed polls
	if len(r.vec.emails(dan)) != 4 {
		t.Fatal("a failed poll must not delete anything")
	}

	r.nc.mu.Lock()
	r.nc.failList = false
	r.nc.boxes = []mailbox.Mailbox{}
	r.nc.mu.Unlock()
	eventually(t, "vectors deleted", func() bool { return len(r.vec.emails(dan)) == 0 })
	if _, ok, _ := r.st.Meta(dan.Key()); ok {
		t.Fatal("state should be gone")
	}
}

func TestForgetAndSync(t *testing.T) {
	r := newRig(t, 4)
	eventually(t, "backfill", func() bool { return r.indexed(t) == 4 })
	if err := r.m.ForgetUser(context.Background(), "dan"); err != nil {
		t.Fatal(err)
	}
	if len(r.vec.emails(dan)) != 0 {
		t.Fatal("forget left vectors")
	}
	// Still listed by Nextcloud: Sync re-polls and indexes again.
	if err := r.m.Sync(context.Background(), "dan"); err != nil {
		t.Fatal(err)
	}
	eventually(t, "indexed again", func() bool { return r.indexed(t) == 4 })
	r.nc.mu.Lock()
	r.nc.boxes = []mailbox.Mailbox{}
	r.nc.mu.Unlock()
	if err := r.m.Sync(context.Background(), "dan"); !errors.Is(err, ErrUnknownUser) {
		t.Fatalf("sync of an unlisted user: %v", err)
	}
}

// Two accounts of one user, on two mail servers that use the same email
// ids: each is indexed on its own, a search names the accounts it covers,
// and removing one account leaves the other untouched.
func TestTwoAccountsAreKeptApart(t *testing.T) {
	work := newFakeJMAP(t, 3)
	home := newFakeJMAP(t, 3) // same ids M000..M002, different mail
	home.mu.Lock()
	home.username = "dan@home.example"
	home.emails[0] = fakeEmail{ID: "M002", Subject: "Garden party on Saturday", From: "neighbour@home.example", Body: "Bring a salad for the garden party, barbecue from four.", At: time.Now()}
	home.mu.Unlock()
	nc := newFakeNextcloud(t, map[string]string{"a1": work.sessionURL(), "b2": home.sessionURL()})
	r := &rig{mail: work, nc: nc, vec: newMemVectors(), path: filepath.Join(t.TempDir(), "s.db")}
	r.start(t)
	homeBox := mailbox.Mailbox{User: "dan", Account: "b2"}
	eventually(t, "both accounts indexed", func() bool {
		return len(r.vec.emails(dan)) == 3 && len(r.vec.emails(homeBox)) == 3
	})

	hits, err := r.m.Search(context.Background(), "dan", []string{"a1", "b2"}, "garden party salad barbecue", 2)
	if err != nil || len(hits) == 0 || hits[0].Account != "b2" || hits[0].EmailID != "M002" {
		t.Fatalf("the home account's garden party should come first: %+v %v", hits, err)
	}
	only, err := r.m.Search(context.Background(), "dan", []string{"a1"}, "garden party salad barbecue", 5)
	if err != nil {
		t.Fatal(err)
	}
	for _, h := range only {
		if h.Account != "a1" {
			t.Fatalf("a search of a1 returned %+v", h)
		}
	}
	if _, err := r.m.Search(context.Background(), "dan", []string{"zz"}, "x", 5); !errors.Is(err, ErrUnknownUser) {
		t.Fatalf("an account that is not indexed must be refused, got %v", err)
	}
	s, _ := r.m.Status("dan")
	if len(s.Accounts) != 2 || s.Accounts[0].Account != "a1" || s.Accounts[1].Account != "b2" {
		t.Fatalf("status should list both accounts: %+v", s.Accounts)
	}

	// The account is removed in Nextcloud: the next poll forgets it alone.
	nc.mu.Lock()
	nc.boxes = []mailbox.Mailbox{dan}
	nc.mu.Unlock()
	eventually(t, "home vectors deleted", func() bool { return len(r.vec.emails(homeBox)) == 0 })
	if len(r.vec.emails(dan)) != 3 {
		t.Fatal("removing b2 must not touch a1")
	}
	if _, ok, _ := r.st.Meta(homeBox.Key()); ok {
		t.Fatal("b2 state should be gone")
	}
}

// State from the version with one account per user has no account id; it
// is not listed any more and is deleted, without touching the new state.
func TestLegacyStateIsForgotten(t *testing.T) {
	r := newRig(t, 2)
	eventually(t, "backfill", func() bool { return r.indexed(t) == 2 })
	legacy := mailbox.Mailbox{User: "dan"}
	if err := r.st.UpdateMeta(legacy.Key(), func(m *store.Meta) { m.AccountID = "old" }); err != nil {
		t.Fatal(err)
	}
	r.vec.Upsert(context.Background(), []qdrant.Point{{ID: "legacy", Vector: hashEmbed("old"), User: "dan", EmailID: "OLD"}})
	eventually(t, "legacy state gone", func() bool {
		_, ok, _ := r.st.Meta(legacy.Key())
		return !ok && len(r.vec.emails(legacy)) == 0
	})
	if r.indexed(t) != 2 || len(r.vec.emails(dan)) != 2 {
		t.Fatal("the account's own index must stay")
	}
}

func TestSimilarFindsRelatedMailButNotItself(t *testing.T) {
	r := newRig(t, 20)
	eventually(t, "backfill of 20", func() bool { return r.indexed(t) == 20 })
	r.mail.add(fakeEmail{ID: "FLIGHT", Subject: "Your flight to Lagos is confirmed", From: "bookings@airline.example", Body: "Boarding pass for flight AB123 to Lagos, departure gate 12, seat 14C.", At: time.Now()})
	r.mail.add(fakeEmail{ID: "RETURN", Subject: "Return flight from Lagos", From: "bookings@airline.example", Body: "Boarding pass for your return flight from Lagos, gate 4, seat 22A.", At: time.Now()})
	eventually(t, "both flights indexed", func() bool { e := r.vec.emails(dan); return e["FLIGHT"] && e["RETURN"] })

	hits, err := r.m.Similar(context.Background(), "dan", []string{"a1"}, "a1", "FLIGHT", 3)
	if err != nil {
		t.Fatal(err)
	}
	if len(hits) == 0 || hits[0].EmailID != "RETURN" {
		t.Fatalf("the return flight should be most similar: %+v", hits)
	}
	for _, h := range hits {
		if h.EmailID == "FLIGHT" {
			t.Fatalf("the message itself must not be listed: %+v", hits)
		}
	}
	if _, err := r.m.Similar(context.Background(), "dan", []string{"a1"}, "a1", "NOPE", 3); !errors.Is(err, qdrant.ErrNotIndexed) {
		t.Fatalf("an unindexed email must say so, got %v", err)
	}
	if _, err := r.m.Similar(context.Background(), "dan", []string{"a1"}, "zz", "FLIGHT", 3); !errors.Is(err, ErrUnknownUser) {
		t.Fatalf("an account that is not indexed must be refused, got %v", err)
	}
}
