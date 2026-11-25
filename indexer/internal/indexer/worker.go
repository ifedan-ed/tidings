package indexer

import (
	"context"
	"errors"
	"fmt"
	"sync/atomic"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/jmap"
	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/mailtext"
	"github.com/ifedan-ed/tidings/indexer/internal/nextcloud"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
	"github.com/ifedan-ed/tidings/indexer/internal/store"
)

const (
	pageSize = 100 // Email/query and Email/get page
)

var (
	// errPush marks a push stream that ended; it is routine (servers and
	// proxies close long streams) and only means "reconnect".
	errPush = errors.New("push stream ended")
	// errRestart asks the run loop to start over at once (after a wipe).
	errRestart = errors.New("restart indexing")
)

// worker indexes one mailbox (one account of one user): backfill, then
// follow changes. Its state lives under the mailbox key, its vectors carry
// the user and the account.
type worker struct {
	m      *Manager
	box    mailbox.Mailbox
	key    string
	cancel context.CancelFunc
	done   chan struct{}
	wake   chan struct{}
	state  atomic.Value // string: idle, backfilling, syncing, error
	client *jmap.Client
}

func newWorker(m *Manager, box mailbox.Mailbox, cancel context.CancelFunc) *worker {
	w := &worker{m: m, box: box, key: box.Key(), cancel: cancel, done: make(chan struct{}), wake: make(chan struct{}, 1)}
	w.state.Store("idle")
	w.client = m.NewJMAP(func(ctx context.Context, refresh bool) (string, error) {
		t, err := m.tokens.get(ctx, box, refresh)
		return t.Authorization, err
	})
	return w
}

// State is the worker's current activity.
func (w *worker) State() string { return w.state.Load().(string) }

// poke asks for an Email/changes run soon; it never blocks.
func (w *worker) poke() {
	select {
	case w.wake <- struct{}{}:
	default:
	}
}

func (w *worker) stop() {
	w.cancel()
	<-w.done
}

func (w *worker) run(ctx context.Context) {
	defer close(w.done)
	defer w.m.workerExited(w)
	backoff := w.m.timings.BackoffMin
	for ctx.Err() == nil {
		started := time.Now()
		sess, err := w.prepare(ctx)
		if err == nil {
			w.state.Store("idle")
			err = w.follow(ctx, sess)
		}
		if ctx.Err() != nil {
			return
		}
		switch {
		case errors.Is(err, errRestart):
			continue
		case errors.Is(err, nextcloud.ErrStopUser):
			// Disconnected or switched off in Nextcloud. The vectors stay
			// until the mailboxes poll no longer lists this mailbox, which
			// then deletes them.
			w.recordError("The mailbox is not connected in Nextcloud.")
			w.state.Store("error")
			return
		case errors.Is(err, errPush):
			w.m.log.Debug("push ended", "mailbox", w.box.String(), "error", err)
		case err != nil:
			w.m.log.Warn("indexing failed", "mailbox", w.box.String(), "error", err)
			w.recordError(err.Error())
			w.state.Store("error")
		}
		// A stream that stayed up a while was healthy: reconnect quickly.
		if time.Since(started) > 2*time.Minute {
			backoff = w.m.timings.BackoffMin
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(backoff):
		}
		backoff = min(backoff*2, w.m.timings.BackoffMax)
	}
}

func (w *worker) recordError(msg string) {
	_ = w.m.st.UpdateMeta(w.key, func(m *store.Meta) { m.LastError = msg })
}

// prepare loads the session, wipes state that belongs to another mailbox,
// backfills if needed and catches up on changes.
func (w *worker) prepare(ctx context.Context) (jmap.Session, error) {
	tok, err := w.m.tokens.get(ctx, w.box, false)
	if err != nil {
		return jmap.Session{}, err
	}
	sess, err := w.client.GetSession(ctx, tok.SessionURL)
	if err != nil {
		return sess, err
	}
	meta, ok, err := w.m.st.Meta(w.key)
	if err != nil {
		return sess, err
	}
	if ok && meta.AccountID != "" && (meta.AccountID != sess.AccountID || meta.Username != sess.Username) {
		// The account now signs in as a different mailbox. Vectors of the
		// old one must not answer searches any more.
		w.m.log.Info("mailbox changed, starting over", "mailbox", w.box.String())
		if err := w.wipe(ctx); err != nil {
			return sess, err
		}
		meta = store.Meta{}
	}
	if meta.EmailState == "" {
		// Record the state BEFORE listing: anything that arrives during the
		// backfill then shows up in Email/changes afterwards.
		state, err := w.client.EmailState(ctx, sess)
		if err != nil {
			return sess, err
		}
		if err := w.m.st.UpdateMeta(w.key, func(m *store.Meta) {
			*m = store.Meta{AccountID: sess.AccountID, Username: sess.Username, EmailState: state}
		}); err != nil {
			return sess, err
		}
		meta.BackfillDone = false
	}
	if !meta.BackfillDone {
		if err := w.backfill(ctx, sess, meta.Anchor); err != nil {
			return sess, err
		}
	}
	return sess, w.changes(ctx, sess)
}

func (w *worker) wipe(ctx context.Context) error {
	if err := w.m.vec.DeleteMailbox(ctx, w.box); err != nil {
		return err
	}
	return w.m.st.Delete(w.key)
}

// backfill embeds the whole mailbox, newest first, resuming after anchor.
func (w *worker) backfill(ctx context.Context, sess jmap.Session, anchor string) error {
	w.state.Store("backfilling")
	for {
		ids, total, err := w.client.QueryPage(ctx, sess, anchor, pageSize)
		if errors.Is(err, jmap.ErrAnchorNotFound) {
			// The email we stopped at was deleted meanwhile. List again from
			// the top; mail already indexed is skipped below, so this costs
			// queries, not embeddings.
			anchor = ""
			continue
		}
		if err != nil {
			return err
		}
		if len(ids) == 0 {
			break
		}
		done, err := w.m.st.Indexed(w.key, ids)
		if err != nil {
			return err
		}
		todo := make([]string, 0, len(ids))
		for _, id := range ids {
			if !done[id] {
				todo = append(todo, id)
			}
		}
		if err := w.indexIDs(ctx, sess, todo); err != nil {
			return err
		}
		anchor = ids[len(ids)-1]
		if err := w.m.st.UpdateMeta(w.key, func(m *store.Meta) {
			m.Anchor = anchor
			m.Total = total
			m.LastSyncAt = time.Now().UTC()
			m.LastError = ""
		}); err != nil {
			return err
		}
	}
	return w.m.st.UpdateMeta(w.key, func(m *store.Meta) { m.BackfillDone = true; m.Anchor = "" })
}

// changes applies Email/changes since the stored state until up to date.
func (w *worker) changes(ctx context.Context, sess jmap.Session) error {
	w.state.Store("syncing")
	defer w.state.Store("idle")
	for {
		meta, _, err := w.m.st.Meta(w.key)
		if err != nil {
			return err
		}
		ch, err := w.client.EmailChanges(ctx, sess, meta.EmailState)
		if errors.Is(err, jmap.ErrCannotCalculateChanges) {
			// The server no longer knows our state; only a full re-index is
			// correct now.
			w.m.log.Info("state too old, re-indexing", "mailbox", w.box.String())
			if err := w.wipe(ctx); err != nil {
				return err
			}
			return errRestart
		}
		if err != nil {
			return err
		}
		if len(ch.Destroyed) > 0 {
			if err := w.m.vec.DeleteEmails(ctx, w.box, ch.Destroyed); err != nil {
				return err
			}
			if err := w.m.st.Unmark(w.key, ch.Destroyed); err != nil {
				return err
			}
		}
		// Updated emails only changed keywords or mailboxes; their text is
		// immutable in JMAP, so their vectors stay valid.
		for start := 0; start < len(ch.Created); start += pageSize {
			if err := w.indexIDs(ctx, sess, ch.Created[start:min(start+pageSize, len(ch.Created))]); err != nil {
				return err
			}
		}
		if err := w.m.st.UpdateMeta(w.key, func(m *store.Meta) {
			m.EmailState = ch.NewState
			m.Total = max(0, m.Total+len(ch.Created)-len(ch.Destroyed))
			m.LastSyncAt = time.Now().UTC()
			m.LastError = ""
		}); err != nil {
			return err
		}
		if !ch.HasMoreChanges {
			return nil
		}
	}
}

// indexIDs fetches, embeds and stores the given emails.
func (w *worker) indexIDs(ctx context.Context, sess jmap.Session, ids []string) error {
	if len(ids) == 0 {
		return nil
	}
	emails, err := w.client.GetEmails(ctx, sess, ids)
	if err != nil {
		return err
	}
	type ref struct {
		emailID    string
		chunk      int
		receivedAt int64
	}
	var texts []string
	var refs []ref
	var withText []string
	for _, e := range emails {
		body, isHTML := e.Text()
		chunks := mailtext.Chunks(mailtext.Mail{
			Subject: e.Subject, From: addrs(e.From), To: addrs(e.To), Cc: addrs(e.Cc),
			Body: body, BodyIsHTML: isHTML,
		})
		if len(chunks) == 0 {
			continue // no text at all: nothing to find it by
		}
		withText = append(withText, e.ID)
		for i, c := range chunks {
			texts = append(texts, c)
			refs = append(refs, ref{e.ID, i, e.ReceivedAt.Unix()})
		}
	}
	if len(texts) == 0 {
		return nil
	}
	vecs, err := w.m.emb.Embed(ctx, texts)
	if err != nil {
		return err
	}
	points := make([]qdrant.Point, len(vecs))
	for i, v := range vecs {
		r := refs[i]
		points[i] = qdrant.Point{ID: mailtext.PointID(w.key, r.emailID, r.chunk), Vector: v, User: w.box.User, Account: w.box.Account, EmailID: r.emailID, Chunk: r.chunk, ReceivedAt: r.receivedAt}
	}
	if err := w.m.vec.Upsert(ctx, points); err != nil {
		return err
	}
	return w.m.st.MarkIndexed(w.key, withText)
}

// follow waits for push events and the periodic resync, running
// Email/changes for each. It returns when the push stream ends.
func (w *worker) follow(ctx context.Context, sess jmap.Session) error {
	pushCtx, cancel := context.WithCancel(ctx)
	defer cancel()
	pushErr := make(chan error, 1)
	go func() { pushErr <- w.client.Listen(pushCtx, sess, w.poke) }()
	// The resync runs Email/changes every few minutes even without push
	// events. It is not a fallback for a missing feature: push events can
	// be lost between a stream dropping and reconnecting, and this bounds
	// how stale the index can get.
	t := time.NewTicker(w.m.timings.ResyncEvery)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-w.wake:
		case <-t.C:
		case err := <-pushErr:
			if err == nil {
				err = errors.New("closed")
			}
			return fmt.Errorf("%w: %v", errPush, err)
		}
		if err := w.changes(ctx, sess); err != nil {
			return err
		}
	}
}

func addrs(in []jmap.Address) []mailtext.Address {
	out := make([]mailtext.Address, len(in))
	for i, a := range in {
		out[i] = mailtext.Address{Name: a.Name, Email: a.Email}
	}
	return out
}
