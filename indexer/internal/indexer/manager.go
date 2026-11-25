// Package indexer runs one worker per mailbox (one account of one user who
// switched search by meaning on), keeps the set of workers in line with
// Nextcloud's list, and answers searches and status questions for the
// HTTP API.
package indexer

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"slices"
	"sort"
	"sync"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/jmap"
	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/nextcloud"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
	"github.com/ifedan-ed/tidings/indexer/internal/store"
)

// Directory is the Nextcloud side: what to index, and access to it.
type Directory interface {
	Mailboxes(ctx context.Context) ([]mailbox.Mailbox, error)
	Token(ctx context.Context, m mailbox.Mailbox) (nextcloud.Token, error)
}

// Embedder turns texts into vectors.
type Embedder interface {
	Embed(ctx context.Context, texts []string) ([][]float32, error)
	Healthy() bool
}

// Vectors is the vector store.
type Vectors interface {
	Upsert(ctx context.Context, points []qdrant.Point) error
	DeleteEmails(ctx context.Context, m mailbox.Mailbox, emailIDs []string) error
	DeleteMailbox(ctx context.Context, m mailbox.Mailbox) error
	DeleteUser(ctx context.Context, user string) error
	Search(ctx context.Context, user string, accounts []string, vector []float32, limit int) ([]qdrant.Hit, error)
	Similar(ctx context.Context, user string, accounts []string, account, emailID string, limit int) ([]qdrant.Hit, error)
	Healthy() bool
}

// ErrUnknownUser is returned for users (or accounts) that are not being indexed.
var ErrUnknownUser = errors.New("search by meaning is not on for this user")

// ErrNotReady is returned while start-up checks have not passed yet.
var ErrNotReady = errors.New("the indexer is still starting")

// Timings are the loop intervals; tests shorten them.
type Timings struct {
	PollEvery   time.Duration // Nextcloud mailboxes list
	ResyncEvery time.Duration // Email/changes even without a push event
	BackoffMin  time.Duration
	BackoffMax  time.Duration
}

// DefaultTimings are the production intervals.
var DefaultTimings = Timings{PollEvery: time.Minute, ResyncEvery: 10 * time.Minute, BackoffMin: 5 * time.Second, BackoffMax: 5 * time.Minute}

// Manager owns the workers.
type Manager struct {
	dir     Directory
	emb     Embedder
	vec     Vectors
	st      *store.Store
	model   string
	timings Timings
	log     *slog.Logger
	tokens  *tokenCache
	// NewJMAP builds the per-mailbox JMAP client; tests swap the HTTP client.
	NewJMAP func(jmap.TokenFunc) *jmap.Client

	mu       sync.Mutex
	root     context.Context
	enabled  map[string]mailbox.Mailbox // by Key
	workers  map[string]*worker         // by Key
	notReady string                     // empty once start-up checks passed
}

// New builds a manager. Call Run to start it.
func New(dir Directory, emb Embedder, vec Vectors, st *store.Store, model string, t Timings, log *slog.Logger) *Manager {
	return &Manager{
		dir: dir, emb: emb, vec: vec, st: st, model: model, timings: t, log: log,
		tokens:   newTokenCache(dir),
		NewJMAP:  jmap.New,
		enabled:  map[string]mailbox.Mailbox{},
		workers:  map[string]*worker{},
		notReady: "start-up checks have not run",
		root:     context.Background(),
	}
}

// SetNotReady records why the indexer cannot work yet (shown to users).
func (m *Manager) SetNotReady(reason string) {
	m.mu.Lock()
	m.notReady = reason
	m.mu.Unlock()
}

func (m *Manager) readyErr() error {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.notReady != "" {
		return fmt.Errorf("%w: %s", ErrNotReady, m.notReady)
	}
	return nil
}

// Run marks the manager ready and polls Nextcloud until ctx ends, then
// stops every worker.
func (m *Manager) Run(ctx context.Context) {
	m.mu.Lock()
	m.root = ctx
	m.notReady = ""
	m.mu.Unlock()
	t := time.NewTicker(m.timings.PollEvery)
	defer t.Stop()
	for {
		if err := m.Poll(ctx); err != nil && ctx.Err() == nil {
			m.log.Warn("mailboxes poll failed", "error", err)
		}
		select {
		case <-ctx.Done():
			m.stopAll()
			return
		case <-t.C:
		}
	}
}

// Poll reconciles workers with Nextcloud's list. A failed poll changes
// nothing: an outage must never look like "everybody switched off".
// Mailboxes that are no longer listed (account removed, search switched
// off, or state of the first version without account ids) are forgotten.
func (m *Manager) Poll(ctx context.Context) error {
	boxes, err := m.dir.Mailboxes(ctx)
	if err != nil {
		return err
	}
	listed := make(map[string]mailbox.Mailbox, len(boxes))
	for _, b := range boxes {
		listed[b.Key()] = b
	}
	m.mu.Lock()
	m.enabled = listed
	for _, b := range listed {
		m.startLocked(b)
	}
	var gone []string
	for k := range m.workers {
		if _, ok := listed[k]; !ok {
			gone = append(gone, k)
		}
	}
	m.mu.Unlock()

	known, err := m.st.Keys()
	if err != nil {
		return err
	}
	for _, k := range known {
		if _, ok := listed[k]; !ok {
			gone = append(gone, k)
		}
	}
	var errs []error
	seen := map[string]bool{}
	for _, k := range gone {
		if seen[k] {
			continue
		}
		seen[k] = true
		if err := m.forget(ctx, mailbox.Parse(k)); err != nil {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// Sync re-reads the list and wakes every worker of the user.
func (m *Manager) Sync(ctx context.Context, user string) error {
	if err := m.readyErr(); err != nil {
		return err
	}
	if err := m.Poll(ctx); err != nil {
		return fmt.Errorf("nextcloud could not be asked for the mailboxes list: %w", err)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	found := false
	for _, b := range m.enabled {
		if b.User == user {
			found = true
			m.startLocked(b).poke()
		}
	}
	if !found {
		return ErrUnknownUser
	}
	return nil
}

// ForgetUser stops every worker of the user and deletes all their vectors
// and state.
func (m *Manager) ForgetUser(ctx context.Context, user string) error {
	m.mu.Lock()
	var boxes []mailbox.Mailbox
	for k, b := range m.enabled {
		if b.User == user {
			delete(m.enabled, k)
		}
	}
	for _, w := range m.workers {
		if w.box.User == user {
			boxes = append(boxes, w.box)
		}
	}
	m.mu.Unlock()
	known, err := m.st.Keys()
	if err != nil {
		return err
	}
	for _, k := range known {
		if b := mailbox.Parse(k); b.User == user {
			boxes = append(boxes, b)
		}
	}
	for _, b := range boxes {
		if err := m.forget(ctx, b); err != nil {
			return err
		}
	}
	// Anything left under the user (whatever its account) goes too.
	if err := m.vec.DeleteUser(ctx, user); err != nil {
		return fmt.Errorf("forget %s: %w", user, err)
	}
	return nil
}

// ForgetMailbox stops one account's worker and deletes its vectors and state.
func (m *Manager) ForgetMailbox(ctx context.Context, b mailbox.Mailbox) error {
	m.mu.Lock()
	delete(m.enabled, b.Key())
	m.mu.Unlock()
	return m.forget(ctx, b)
}

func (m *Manager) forget(ctx context.Context, b mailbox.Mailbox) error {
	m.mu.Lock()
	w := m.workers[b.Key()]
	delete(m.workers, b.Key())
	m.mu.Unlock()
	if w != nil {
		w.stop()
	}
	m.tokens.drop(b)
	// Vectors first: if Qdrant is down the state stays, and the next poll
	// tries again, so no vectors are ever left without a record of them.
	if err := m.vec.DeleteMailbox(ctx, b); err != nil {
		return fmt.Errorf("forget %s: %w", b, err)
	}
	if err := m.st.Delete(b.Key()); err != nil {
		return err
	}
	m.log.Info("mailbox forgotten", "mailbox", b.String())
	return nil
}

// startLocked starts a worker for b if none runs. m.mu must be held.
func (m *Manager) startLocked(b mailbox.Mailbox) *worker {
	if w, ok := m.workers[b.Key()]; ok {
		return w
	}
	ctx, cancel := context.WithCancel(m.root)
	w := newWorker(m, b, cancel)
	m.workers[b.Key()] = w
	go w.run(ctx)
	return w
}

// workerExited removes a worker that stopped by itself.
func (m *Manager) workerExited(w *worker) {
	m.mu.Lock()
	if m.workers[w.box.Key()] == w {
		delete(m.workers, w.box.Key())
	}
	m.mu.Unlock()
}

func (m *Manager) stopAll() {
	m.mu.Lock()
	ws := make([]*worker, 0, len(m.workers))
	for _, w := range m.workers {
		ws = append(ws, w)
	}
	m.workers = map[string]*worker{}
	m.mu.Unlock()
	for _, w := range ws {
		w.stop()
	}
}

// AccountStatus is one mailbox's progress.
type AccountStatus struct {
	Account    string     `json:"account"`
	State      string     `json:"state"`
	Indexed    int        `json:"indexed"`
	Total      *int       `json:"total"`
	LastSyncAt *time.Time `json:"lastSyncAt"`
	Error      *string    `json:"error"`
}

// Status is the answer of GET /v1/users/{user}: the user's accounts, and
// the health of the model and Qdrant (shared by all).
type Status struct {
	User     string          `json:"user"`
	Enabled  bool            `json:"enabled"`
	Accounts []AccountStatus `json:"accounts"`
	Error    *string         `json:"error"`
	Model    struct {
		Name string `json:"name"`
		OK   bool   `json:"ok"`
	} `json:"model"`
	Qdrant struct {
		OK bool `json:"ok"`
	} `json:"qdrant"`
}

// Status reports a user's progress, per account.
func (m *Manager) Status(user string) (Status, error) {
	var s Status
	s.User = user
	s.Model.Name = m.model
	s.Model.OK = m.emb.Healthy()
	s.Qdrant.OK = m.vec.Healthy()
	s.Accounts = []AccountStatus{}
	m.mu.Lock()
	var boxes []mailbox.Mailbox
	workers := map[string]*worker{}
	for k, b := range m.enabled {
		if b.User == user {
			boxes = append(boxes, b)
			workers[k] = m.workers[k]
		}
	}
	notReady := m.notReady
	m.mu.Unlock()
	sort.Slice(boxes, func(i, j int) bool { return boxes[i].Account < boxes[j].Account })
	s.Enabled = len(boxes) > 0
	for _, b := range boxes {
		a, err := m.accountStatus(b, workers[b.Key()])
		if err != nil {
			return s, err
		}
		s.Accounts = append(s.Accounts, a)
	}
	if notReady != "" {
		e := "The indexer is still starting: " + notReady
		s.Error = &e
	}
	return s, nil
}

func (m *Manager) accountStatus(b mailbox.Mailbox, w *worker) (AccountStatus, error) {
	a := AccountStatus{Account: b.Account, State: "idle"}
	if w != nil {
		a.State = w.State()
	}
	meta, ok, err := m.st.Meta(b.Key())
	if err != nil {
		return a, err
	}
	if ok {
		if !meta.BackfillDone && w != nil && a.State == "idle" {
			a.State = "backfilling"
		}
		if meta.Total > 0 || meta.BackfillDone {
			t := meta.Total
			a.Total = &t
		}
		if !meta.LastSyncAt.IsZero() {
			t := meta.LastSyncAt
			a.LastSyncAt = &t
		}
		if meta.LastError != "" {
			e := meta.LastError
			a.Error = &e
			if w == nil {
				a.State = "error"
			}
		}
	}
	a.Indexed, err = m.st.Count(b.Key())
	return a, err
}

// Search embeds the query and returns the best matching emails in the
// named accounts of the user. Accounts that are not indexed are skipped;
// if none is, the user is told search by meaning is off.
func (m *Manager) Search(ctx context.Context, user string, accounts []string, query string, limit int) ([]qdrant.Hit, error) {
	usable := m.indexedOf(user, accounts)
	if len(usable) == 0 {
		return nil, ErrUnknownUser
	}
	vecs, err := m.emb.Embed(ctx, []string{query})
	if err != nil {
		return nil, err
	}
	return m.vec.Search(ctx, user, usable, vecs[0], limit)
}

// Similar returns the emails closest to one email of the user, in the
// named accounts. The email's own account must be indexed.
func (m *Manager) Similar(ctx context.Context, user string, accounts []string, account, emailID string, limit int) ([]qdrant.Hit, error) {
	if len(m.indexedOf(user, []string{account})) == 0 {
		return nil, ErrUnknownUser
	}
	usable := m.indexedOf(user, accounts)
	if len(usable) == 0 {
		return nil, ErrUnknownUser
	}
	return m.vec.Similar(ctx, user, usable, account, emailID, limit)
}

// indexedOf keeps the accounts of user that are being indexed, once each.
func (m *Manager) indexedOf(user string, accounts []string) []string {
	m.mu.Lock()
	defer m.mu.Unlock()
	var usable []string
	for _, a := range accounts {
		if _, ok := m.enabled[mailbox.Mailbox{User: user, Account: a}.Key()]; ok && a != "" && !slices.Contains(usable, a) {
			usable = append(usable, a)
		}
	}
	return usable
}

// tokenCache keeps access in memory until a minute before expiry.
type tokenCache struct {
	dir Directory
	mu  sync.Mutex
	m   map[string]nextcloud.Token
	now func() time.Time
}

func newTokenCache(dir Directory) *tokenCache {
	return &tokenCache{dir: dir, m: map[string]nextcloud.Token{}, now: time.Now}
}

func (c *tokenCache) get(ctx context.Context, b mailbox.Mailbox, refresh bool) (nextcloud.Token, error) {
	c.mu.Lock()
	t, ok := c.m[b.Key()]
	c.mu.Unlock()
	if ok && !refresh && c.now().Add(time.Minute).Before(t.Expires()) {
		return t, nil
	}
	// The network call runs unlocked; two parallel fetches for one mailbox
	// are harmless because Nextcloud serialises refreshes itself.
	t, err := c.dir.Token(ctx, b)
	if err != nil {
		c.drop(b)
		return nextcloud.Token{}, err
	}
	c.mu.Lock()
	c.m[b.Key()] = t
	c.mu.Unlock()
	return t, nil
}

func (c *tokenCache) drop(b mailbox.Mailbox) {
	c.mu.Lock()
	delete(c.m, b.Key())
	c.mu.Unlock()
}
