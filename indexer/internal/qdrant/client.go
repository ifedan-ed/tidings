// Package qdrant is a minimal REST client for the one collection that holds
// mail vectors.
//
// All users share one collection, partitioned by the "user" payload field
// with a tenant index (Qdrant's recommended multitenancy layout): one HNSW
// graph per tenant, cheap user deletion by filter, and no per-user
// collection sprawl. Every read and delete is filtered by user, so one
// user's mail can never come back in another user's search.
//
// Within a user, every point also carries the account it came from, and
// every search and delete names the accounts as well. Two accounts can use
// the same email ids (ids are per server), so results are grouped by
// "mail_key" (account/email id), never by the email id alone.
package qdrant

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"sync/atomic"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
)

// ErrUnavailable wraps every Qdrant failure.
var ErrUnavailable = errors.New("the vector store is not reachable")

// Point is one chunk vector.
type Point struct {
	ID         string
	Vector     []float32
	User       string
	Account    string
	EmailID    string
	Chunk      int
	ReceivedAt int64
}

// Hit is one email in a search result.
type Hit struct {
	Account string  `json:"account"`
	EmailID string  `json:"emailId"`
	Score   float64 `json:"score"`
}

// mailKey identifies an email across a user's accounts. Account ids are
// hex, so the first "/" always ends the account.
func mailKey(account, emailID string) string { return account + "/" + emailID }

// Client talks to one collection.
type Client struct {
	BaseURL    string
	APIKey     string
	Collection string
	HTTP       *http.Client
	ok         atomic.Bool
}

// New builds a client.
func New(baseURL, apiKey, collection string) *Client {
	return &Client{BaseURL: baseURL, APIKey: apiKey, Collection: collection, HTTP: &http.Client{Timeout: 60 * time.Second}}
}

// Healthy reports the outcome of the last call.
func (c *Client) Healthy() bool { return c.ok.Load() }

func (c *Client) do(ctx context.Context, method, path string, body any, out any) (int, error) {
	var reader io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return 0, err
		}
		reader = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.BaseURL+path, reader)
	if err != nil {
		return 0, err
	}
	req.Header.Set("api-key", c.APIKey)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		c.ok.Store(false)
		return 0, fmt.Errorf("%w: %v", ErrUnavailable, err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 32<<20))
	if resp.StatusCode >= 500 || resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		c.ok.Store(false)
		return resp.StatusCode, fmt.Errorf("%w: HTTP %d: %s", ErrUnavailable, resp.StatusCode, shorten(data))
	}
	c.ok.Store(true)
	if resp.StatusCode == http.StatusNotFound {
		return resp.StatusCode, nil
	}
	if resp.StatusCode >= 300 {
		return resp.StatusCode, fmt.Errorf("qdrant %s %s: HTTP %d: %s", method, path, resp.StatusCode, shorten(data))
	}
	if out != nil {
		if err := json.Unmarshal(data, out); err != nil {
			return resp.StatusCode, fmt.Errorf("qdrant: bad JSON: %w", err)
		}
	}
	return resp.StatusCode, nil
}

// EnsureCollection creates the collection and its payload indexes when
// missing. An existing collection with another vector size means the
// embedding model changed; mixing vectors of two models would make search
// silently wrong, so that is a hard error.
func (c *Client) EnsureCollection(ctx context.Context, size int) error {
	var info struct {
		Result struct {
			Config struct {
				Params struct {
					Vectors struct {
						Size int `json:"size"`
					} `json:"vectors"`
				} `json:"params"`
			} `json:"config"`
		} `json:"result"`
	}
	status, err := c.do(ctx, http.MethodGet, "/collections/"+c.Collection, nil, &info)
	if err != nil {
		return err
	}
	if status == http.StatusOK {
		if got := info.Result.Config.Params.Vectors.Size; got != size {
			return fmt.Errorf("collection %q holds %d-dimensional vectors but the model gives %d; use a new QDRANT_COLLECTION for a new model", c.Collection, got, size)
		}
	} else {
		if _, err := c.do(ctx, http.MethodPut, "/collections/"+c.Collection, map[string]any{
			"vectors":         map[string]any{"size": size, "distance": "Cosine"},
			"on_disk_payload": true,
			// Per-tenant graphs instead of one global graph: searches are
			// always filtered by user.
			"hnsw_config": map[string]any{"payload_m": 16, "m": 0},
		}, nil); err != nil {
			return err
		}
	}
	indexes := []map[string]any{
		{"field_name": "user", "field_schema": map[string]any{"type": "keyword", "is_tenant": true}},
		{"field_name": "account", "field_schema": "keyword"},
		{"field_name": "email_id", "field_schema": "keyword"},
		{"field_name": "mail_key", "field_schema": "keyword"},
	}
	for _, idx := range indexes {
		if _, err := c.do(ctx, http.MethodPut, "/collections/"+c.Collection+"/index?wait=true", idx, nil); err != nil {
			return err
		}
	}
	return nil
}

// Ping checks that the collection is reachable.
func (c *Client) Ping(ctx context.Context) error {
	status, err := c.do(ctx, http.MethodGet, "/collections/"+c.Collection, nil, nil)
	if err == nil && status == http.StatusNotFound {
		return fmt.Errorf("%w: collection %q is missing", ErrUnavailable, c.Collection)
	}
	return err
}

// Upsert writes points; wait=true so a search right after sees them.
func (c *Client) Upsert(ctx context.Context, points []Point) error {
	if len(points) == 0 {
		return nil
	}
	ps := make([]map[string]any, len(points))
	for i, p := range points {
		ps[i] = map[string]any{
			"id":     p.ID,
			"vector": p.Vector,
			"payload": map[string]any{
				"user": p.User, "account": p.Account, "email_id": p.EmailID, "mail_key": mailKey(p.Account, p.EmailID),
				"chunk": p.Chunk, "received_at": p.ReceivedAt,
			},
		}
	}
	_, err := c.do(ctx, http.MethodPut, "/collections/"+c.Collection+"/points?wait=true", map[string]any{"points": ps}, nil)
	return err
}

func userFilter(user string) map[string]any {
	return map[string]any{"key": "user", "match": map[string]any{"value": user}}
}

// mailboxFilter selects one account of one user. A legacy mailbox (from
// the version with one account per user) matches the user's points that
// have no account at all, and nothing else.
func mailboxFilter(m mailbox.Mailbox) []any {
	if m.Legacy() {
		return []any{userFilter(m.User), map[string]any{"is_empty": map[string]any{"key": "account"}}}
	}
	return []any{userFilter(m.User), map[string]any{"key": "account", "match": map[string]any{"value": m.Account}}}
}

// DeleteEmails removes every chunk of the given emails of one mailbox.
func (c *Client) DeleteEmails(ctx context.Context, m mailbox.Mailbox, emailIDs []string) error {
	if len(emailIDs) == 0 {
		return nil
	}
	must := append(mailboxFilter(m), map[string]any{"key": "email_id", "match": map[string]any{"any": emailIDs}})
	_, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/delete?wait=true", map[string]any{
		"filter": map[string]any{"must": must},
	}, nil)
	return err
}

// DeleteMailbox removes all points of one account of a user.
func (c *Client) DeleteMailbox(ctx context.Context, m mailbox.Mailbox) error {
	_, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/delete?wait=true", map[string]any{
		"filter": map[string]any{"must": mailboxFilter(m)},
	}, nil)
	return err
}

// DeleteUser removes all of user's points, every account.
func (c *Client) DeleteUser(ctx context.Context, user string) error {
	_, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/delete?wait=true", map[string]any{
		"filter": map[string]any{"must": []any{userFilter(user)}},
	}, nil)
	return err
}

// Search returns up to limit emails of user in the given accounts, best
// first, one entry per email: the groups API collapses an email's chunks
// to its best chunk.
func (c *Client) Search(ctx context.Context, user string, accounts []string, vector []float32, limit int) ([]Hit, error) {
	if len(accounts) == 0 {
		return nil, nil
	}
	return c.groups(ctx, map[string]any{
		"query": vector,
		"filter": map[string]any{"must": []any{
			userFilter(user),
			map[string]any{"key": "account", "match": map[string]any{"any": accounts}},
		}},
		"group_by":     "mail_key",
		"group_size":   1,
		"limit":        limit,
		"with_payload": false,
	})
}

// groups runs a grouped query (one group per email) and reads the hits.
func (c *Client) groups(ctx context.Context, body map[string]any) ([]Hit, error) {
	var out struct {
		Result struct {
			Groups []struct {
				ID   json.RawMessage `json:"id"`
				Hits []struct {
					Score float64 `json:"score"`
				} `json:"hits"`
			} `json:"groups"`
		} `json:"result"`
	}
	if _, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/query/groups", body, &out); err != nil {
		return nil, err
	}
	hits := make([]Hit, 0, len(out.Result.Groups))
	for _, g := range out.Result.Groups {
		var key string
		if json.Unmarshal(g.ID, &key) != nil || len(g.Hits) == 0 {
			continue
		}
		account, emailID, ok := strings.Cut(key, "/")
		if !ok {
			continue
		}
		hits = append(hits, Hit{Account: account, EmailID: emailID, Score: g.Hits[0].Score})
	}
	return hits, nil
}

// ErrNotIndexed is returned by Similar for an email with no vectors yet.
var ErrNotIndexed = errors.New("this message is not indexed yet")

// Similar returns up to limit emails of user in the given accounts that
// are closest to one email, best first; the email itself is left out.
// The query is the average of the email's chunk vectors (Qdrant's
// "recommend" query with the average_vector strategy), so a long message
// is matched on all of its parts, not just the first.
func (c *Client) Similar(ctx context.Context, user string, accounts []string, account, emailID string, limit int) ([]Hit, error) {
	if len(accounts) == 0 {
		return nil, nil
	}
	key := mailKey(account, emailID)
	var scroll struct {
		Result struct {
			Points []struct {
				ID json.RawMessage `json:"id"`
			} `json:"points"`
		} `json:"result"`
	}
	_, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/scroll", map[string]any{
		"filter":       map[string]any{"must": []any{userFilter(user), map[string]any{"key": "mail_key", "match": map[string]any{"value": key}}}},
		"limit":        16,
		"with_payload": false,
		"with_vector":  false,
	}, &scroll)
	if err != nil {
		return nil, err
	}
	if len(scroll.Result.Points) == 0 {
		return nil, ErrNotIndexed
	}
	ids := make([]json.RawMessage, len(scroll.Result.Points))
	for i, p := range scroll.Result.Points {
		ids[i] = p.ID
	}
	return c.groups(ctx, map[string]any{
		"query": map[string]any{"recommend": map[string]any{"positive": ids, "strategy": "average_vector"}},
		"filter": map[string]any{
			"must": []any{
				userFilter(user),
				map[string]any{"key": "account", "match": map[string]any{"any": accounts}},
			},
			"must_not": []any{map[string]any{"key": "mail_key", "match": map[string]any{"value": key}}},
		},
		"group_by":     "mail_key",
		"group_size":   1,
		"limit":        limit,
		"with_payload": false,
	})
}

// Count returns how many points a mailbox has (used by tests).
func (c *Client) Count(ctx context.Context, m mailbox.Mailbox) (int, error) {
	var out struct {
		Result struct {
			Count int `json:"count"`
		} `json:"result"`
	}
	_, err := c.do(ctx, http.MethodPost, "/collections/"+c.Collection+"/points/count", map[string]any{
		"filter": map[string]any{"must": mailboxFilter(m)}, "exact": true,
	}, &out)
	return out.Result.Count, err
}

// DropCollection deletes the collection (tests only).
func (c *Client) DropCollection(ctx context.Context) error {
	_, err := c.do(ctx, http.MethodDelete, "/collections/"+c.Collection, nil, nil)
	return err
}

func shorten(b []byte) string {
	if len(b) > 300 {
		return string(b[:300]) + "…"
	}
	return string(b)
}
