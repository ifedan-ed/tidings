package indexer

// Fakes for the worker tests: a JMAP server holding a small mailbox, a
// Nextcloud with the two indexer endpoints, a LiteLLM that embeds by
// hashing words (so similar texts really get similar vectors), and an
// in-memory vector store. The JMAP, Nextcloud and LiteLLM clients under
// test are the real ones, talking HTTP.

import (
	"context"
	"encoding/json"
	"fmt"
	"hash/fnv"
	"math"
	"net/http"
	"net/http/httptest"
	"sort"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/qdrant"
)

type fakeEmail struct {
	ID, Subject, From, Body string
	At                      time.Time
}

type change struct {
	state              int
	created, destroyed []string
}

type fakeJMAP struct {
	t   *testing.T
	srv *httptest.Server

	mu          sync.Mutex
	username    string
	accountID   string
	emails      []fakeEmail // newest first
	state       int
	minState    int // states below this cannot calculate changes
	log         []change
	validTokens map[string]bool
	pushers     []chan struct{}
	queries     int
}

func newFakeJMAP(t *testing.T, n int) *fakeJMAP {
	f := &fakeJMAP{t: t, username: "dan@example.com", accountID: "acc1", state: 1, validTokens: map[string]bool{"tok": true}}
	base := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	for i := n - 1; i >= 0; i-- {
		f.emails = append(f.emails, fakeEmail{ID: fmt.Sprintf("M%03d", i), Subject: fmt.Sprintf("Weekly newsletter number %d", i), From: "news@example.com", Body: "Gardening tips and seasonal recipes for the weekend.", At: base.Add(time.Duration(i) * time.Hour)})
	}
	f.srv = httptest.NewServer(http.HandlerFunc(f.serve))
	t.Cleanup(f.srv.Close)
	return f
}

func (f *fakeJMAP) sessionURL() string { return f.srv.URL + "/.well-known/jmap" }

// add puts a new email at the top and records the change.
func (f *fakeJMAP) add(e fakeEmail) {
	f.mu.Lock()
	f.emails = append([]fakeEmail{e}, f.emails...)
	f.state++
	f.log = append(f.log, change{state: f.state, created: []string{e.ID}})
	f.mu.Unlock()
	f.push()
}

func (f *fakeJMAP) remove(id string) {
	f.mu.Lock()
	for i, e := range f.emails {
		if e.ID == id {
			f.emails = append(f.emails[:i], f.emails[i+1:]...)
			break
		}
	}
	f.state++
	f.log = append(f.log, change{state: f.state, destroyed: []string{id}})
	f.mu.Unlock()
	f.push()
}

func (f *fakeJMAP) push() {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, p := range f.pushers {
		select {
		case p <- struct{}{}:
		default:
		}
	}
}

func (f *fakeJMAP) authorised(r *http.Request) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.validTokens[strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")]
}

func (f *fakeJMAP) serve(w http.ResponseWriter, r *http.Request) {
	if !f.authorised(r) {
		w.WriteHeader(401)
		return
	}
	switch r.URL.Path {
	case "/.well-known/jmap":
		f.mu.Lock()
		json.NewEncoder(w).Encode(map[string]any{
			"username":        f.username,
			"apiUrl":          f.srv.URL + "/api",
			"eventSourceUrl":  f.srv.URL + "/es?types={types}&closeafter={closeafter}&ping={ping}",
			"primaryAccounts": map[string]string{"urn:ietf:params:jmap:mail": f.accountID},
		})
		f.mu.Unlock()
	case "/es":
		ch := make(chan struct{}, 1)
		f.mu.Lock()
		f.pushers = append(f.pushers, ch)
		acc := f.accountID
		f.mu.Unlock()
		w.Header().Set("Content-Type", "text/event-stream")
		w.WriteHeader(200)
		w.(http.Flusher).Flush()
		for {
			select {
			case <-r.Context().Done():
				return
			case <-ch:
				fmt.Fprintf(w, "event: state\ndata: {\"@type\":\"StateChange\",\"changed\":{%q:{\"Email\":\"x\"}}}\n\n", acc)
				w.(http.Flusher).Flush()
			}
		}
	case "/api":
		var req struct {
			MethodCalls [][3]json.RawMessage `json:"methodCalls"`
		}
		json.NewDecoder(r.Body).Decode(&req)
		var name string
		json.Unmarshal(req.MethodCalls[0][0], &name)
		var args map[string]any
		json.Unmarshal(req.MethodCalls[0][1], &args)
		respName, result := f.method(name, args)
		json.NewEncoder(w).Encode(map[string]any{"methodResponses": []any{[]any{respName, result, "0"}}})
	default:
		w.WriteHeader(404)
	}
}

func (f *fakeJMAP) method(name string, args map[string]any) (string, any) {
	f.mu.Lock()
	defer f.mu.Unlock()
	switch name {
	case "Email/get":
		ids, _ := args["ids"].([]any)
		var list []any
		for _, raw := range ids {
			for _, e := range f.emails {
				if e.ID == raw.(string) {
					list = append(list, map[string]any{
						"id": e.ID, "subject": e.Subject, "from": []any{map[string]string{"name": "", "email": e.From}},
						"receivedAt": e.At.Format(time.RFC3339), "preview": e.Body[:min(20, len(e.Body))],
						"textBody":   []any{map[string]string{"partId": "1", "type": "text/plain"}},
						"bodyValues": map[string]any{"1": map[string]string{"value": e.Body}},
					})
				}
			}
		}
		return name, map[string]any{"state": strconv.Itoa(f.state), "list": list}
	case "Email/query":
		f.queries++
		start := 0
		if a, ok := args["anchor"].(string); ok && a != "" {
			start = -1
			for i, e := range f.emails {
				if e.ID == a {
					start = i + 1
				}
			}
			if start < 0 {
				return "error", map[string]string{"type": "anchorNotFound"}
			}
		}
		limit := int(args["limit"].(float64))
		var ids []string
		for i := start; i < len(f.emails) && len(ids) < limit; i++ {
			ids = append(ids, f.emails[i].ID)
		}
		return name, map[string]any{"ids": ids, "total": len(f.emails)}
	case "Email/changes":
		since, _ := strconv.Atoi(args["sinceState"].(string))
		if since < f.minState {
			return "error", map[string]string{"type": "cannotCalculateChanges"}
		}
		created, destroyed := []string{}, []string{}
		for _, c := range f.log {
			if c.state > since {
				created = append(created, c.created...)
				destroyed = append(destroyed, c.destroyed...)
			}
		}
		return name, map[string]any{"oldState": strconv.Itoa(since), "newState": strconv.Itoa(f.state), "hasMoreChanges": false, "created": created, "updated": []string{}, "destroyed": destroyed}
	}
	return "error", map[string]string{"type": "unknownMethod"}
}

// fakeNextcloud serves the mailboxes list and access per mailbox. Each
// account can point at its own fake mail server.
type fakeNextcloud struct {
	srv *httptest.Server

	mu         sync.Mutex
	boxes      []mailbox.Mailbox
	failList   bool
	tokenCode  int               // non-zero: answer the token request with this status
	token      string            // bearer token handed out
	sessionURL map[string]string // by account id
	tokenCalls int
}

// newFakeNextcloud lists one mailbox per account given, as user "dan".
func newFakeNextcloud(t *testing.T, sessionURLs map[string]string) *fakeNextcloud {
	f := &fakeNextcloud{token: "tok", sessionURL: sessionURLs}
	for account := range sessionURLs {
		f.boxes = append(f.boxes, mailbox.Mailbox{User: "dan", Account: account})
	}
	sort.Slice(f.boxes, func(i, j int) bool { return f.boxes[i].Account < f.boxes[j].Account })
	f.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+testSecret {
			w.WriteHeader(401)
			return
		}
		f.mu.Lock()
		defer f.mu.Unlock()
		switch r.URL.Path {
		case "/apps/tidings/api/indexer/mailboxes":
			if f.failList {
				w.WriteHeader(500)
				return
			}
			json.NewEncoder(w).Encode(map[string]any{"mailboxes": append([]mailbox.Mailbox{}, f.boxes...)})
		case "/apps/tidings/api/indexer/token":
			f.tokenCalls++
			var body map[string]string
			json.NewDecoder(r.Body).Decode(&body)
			if f.tokenCode != 0 {
				w.WriteHeader(f.tokenCode)
				w.Write([]byte(`{"code":"not_connected"}`))
				return
			}
			json.NewEncoder(w).Encode(map[string]any{"authorization": "Bearer " + f.token, "expiresAt": time.Now().Add(time.Hour).Unix(), "sessionUrl": f.sessionURL[body["account"]]})
		}
	}))
	t.Cleanup(f.srv.Close)
	return f
}

const testSecret = "0123456789abcdef0123456789abcdef"

// hashEmbed maps a text to a normalised bag-of-words vector, so texts
// that share words are close, as with a real model.
func hashEmbed(text string) []float32 {
	v := make([]float32, 64)
	for _, w := range strings.FieldsFunc(strings.ToLower(text), func(r rune) bool { return !(r >= 'a' && r <= 'z') }) {
		if len(w) < 3 || w == "subject" || w == "from" {
			continue
		}
		h := fnv.New32a()
		h.Write([]byte(w))
		v[h.Sum32()%64]++
	}
	var n float64
	for _, x := range v {
		n += float64(x * x)
	}
	if n == 0 {
		v[0] = 1
		return v
	}
	for i := range v {
		v[i] = float32(float64(v[i]) / math.Sqrt(n))
	}
	return v
}

func newFakeLiteLLM(t *testing.T) *httptest.Server {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/model/info":
			w.Write([]byte(`{"data":[{"model_name":"bge","model_info":{"mode":"embedding"}}]}`))
		case "/v1/embeddings":
			var req struct {
				Input []string `json:"input"`
			}
			json.NewDecoder(r.Body).Decode(&req)
			var data []any
			for i, in := range req.Input {
				data = append(data, map[string]any{"index": i, "embedding": hashEmbed(in)})
			}
			json.NewEncoder(w).Encode(map[string]any{"data": data})
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

// memVectors is an in-memory Vectors with exact cosine search.
type memVectors struct {
	mu     sync.Mutex
	points map[string]qdrant.Point
}

func newMemVectors() *memVectors { return &memVectors{points: map[string]qdrant.Point{}} }

func (m *memVectors) Healthy() bool { return true }

func (m *memVectors) Upsert(_ context.Context, ps []qdrant.Point) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, p := range ps {
		m.points[p.ID] = p
	}
	return nil
}

func (m *memVectors) DeleteEmails(_ context.Context, b mailbox.Mailbox, ids []string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	set := map[string]bool{}
	for _, id := range ids {
		set[id] = true
	}
	for k, p := range m.points {
		if p.User == b.User && p.Account == b.Account && set[p.EmailID] {
			delete(m.points, k)
		}
	}
	return nil
}

func (m *memVectors) DeleteMailbox(_ context.Context, b mailbox.Mailbox) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	for k, p := range m.points {
		if p.User == b.User && p.Account == b.Account {
			delete(m.points, k)
		}
	}
	return nil
}

func (m *memVectors) DeleteUser(_ context.Context, user string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	for k, p := range m.points {
		if p.User == user {
			delete(m.points, k)
		}
	}
	return nil
}

func (m *memVectors) Search(_ context.Context, user string, accounts []string, v []float32, limit int) ([]qdrant.Hit, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	in := map[string]bool{}
	for _, a := range accounts {
		in[a] = true
	}
	best := map[[2]string]float64{}
	for _, p := range m.points {
		if p.User != user || !in[p.Account] {
			continue
		}
		var s float64
		for i := range v {
			s += float64(v[i] * p.Vector[i])
		}
		k := [2]string{p.Account, p.EmailID}
		if s > best[k] {
			best[k] = s
		}
	}
	var hits []qdrant.Hit
	for k, s := range best {
		hits = append(hits, qdrant.Hit{Account: k[0], EmailID: k[1], Score: s})
	}
	sort.Slice(hits, func(i, j int) bool { return hits[i].Score > hits[j].Score })
	if len(hits) > limit {
		hits = hits[:limit]
	}
	return hits, nil
}

// emails lists the email ids with vectors in one mailbox.
func (m *memVectors) emails(b mailbox.Mailbox) map[string]bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := map[string]bool{}
	for _, p := range m.points {
		if p.User == b.User && p.Account == b.Account {
			out[p.EmailID] = true
		}
	}
	return out
}

// eventually polls cond until it holds or the deadline passes.
func eventually(t *testing.T, what string, cond func() bool) {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		if cond() {
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
	t.Fatalf("timed out waiting for: %s", what)
}

// Similar averages the email's chunk vectors and searches with that,
// leaving the email itself out (as Qdrant's average_vector recommend does).
func (m *memVectors) Similar(ctx context.Context, user string, accounts []string, account, emailID string, limit int) ([]qdrant.Hit, error) {
	m.mu.Lock()
	var avg []float32
	n := 0
	for _, p := range m.points {
		if p.User == user && p.Account == account && p.EmailID == emailID {
			if avg == nil {
				avg = make([]float32, len(p.Vector))
			}
			for i := range p.Vector {
				avg[i] += p.Vector[i]
			}
			n++
		}
	}
	m.mu.Unlock()
	if n == 0 {
		return nil, qdrant.ErrNotIndexed
	}
	hits, err := m.Search(ctx, user, accounts, avg, limit+1)
	if err != nil {
		return nil, err
	}
	out := hits[:0]
	for _, h := range hits {
		if !(h.Account == account && h.EmailID == emailID) {
			out = append(out, h)
		}
	}
	if len(out) > limit {
		out = out[:limit]
	}
	return out, nil
}
