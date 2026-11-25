// Package nextcloud calls the two endpoints the Tidings Nextcloud app
// offers the indexer: the mailboxes to index (every account of every user
// who switched search by meaning on), and current access to one of them.
//
// Nextcloud is the only holder of refresh tokens and passwords. The indexer
// keeps the Authorization header it is given in memory only, so a stolen
// indexer volume holds no credentials.
package nextcloud

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"time"

	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
)

// ErrStopUser means Nextcloud will not give access to this mailbox any more
// (not connected, or indexing switched off). The worker must stop.
var ErrStopUser = errors.New("nextcloud: the mailbox is not connected or indexing is off")

// Token is current access to one mailbox: the Authorization header value
// (a bearer token for OAuth accounts, Basic or bearer for password and
// token accounts) and the JMAP session URL.
type Token struct {
	Authorization string `json:"authorization"`
	ExpiresAt     int64  `json:"expiresAt"`
	SessionURL    string `json:"sessionUrl"`
}

// Expires returns the expiry as a time.
func (t Token) Expires() time.Time { return time.Unix(t.ExpiresAt, 0) }

// Client talks to Nextcloud.
type Client struct {
	BaseURL string
	Secret  string
	HTTP    *http.Client
}

// New builds a client with a sane timeout.
func New(baseURL, secret string) *Client {
	return &Client{BaseURL: baseURL, Secret: secret, HTTP: &http.Client{Timeout: 20 * time.Second}}
}

// Mailboxes returns the mailboxes to index.
func (c *Client) Mailboxes(ctx context.Context) ([]mailbox.Mailbox, error) {
	var out struct {
		Mailboxes []mailbox.Mailbox `json:"mailboxes"`
	}
	status, err := c.do(ctx, http.MethodGet, "/apps/tidings/api/indexer/mailboxes", nil, &out)
	if err != nil {
		return nil, err
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("nextcloud: mailboxes list answered HTTP %d", status)
	}
	if out.Mailboxes == nil {
		// A 200 without the field is a broken answer, not "nothing": treating
		// it as an empty list would delete every user's vectors.
		return nil, errors.New("nextcloud: mailboxes list has no mailboxes field")
	}
	valid := out.Mailboxes[:0]
	for _, m := range out.Mailboxes {
		if m.User != "" && m.Account != "" {
			valid = append(valid, m)
		}
	}
	return valid, nil
}

// Token asks for working access to one mailbox.
func (c *Client) Token(ctx context.Context, m mailbox.Mailbox) (Token, error) {
	var out Token
	status, err := c.do(ctx, http.MethodPost, "/apps/tidings/api/indexer/token", map[string]string{"user": m.User, "account": m.Account}, &out)
	if err != nil {
		return Token{}, err
	}
	switch {
	case status == http.StatusConflict || status == http.StatusForbidden:
		return Token{}, ErrStopUser
	case status != http.StatusOK:
		return Token{}, fmt.Errorf("nextcloud: token request answered HTTP %d", status)
	case out.Authorization == "" || out.SessionURL == "":
		return Token{}, errors.New("nextcloud: token answer is incomplete")
	}
	return out, nil
}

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
	req.Header.Set("Authorization", "Bearer "+c.Secret)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, fmt.Errorf("nextcloud is not reachable: %w", err)
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return 0, err
	}
	if resp.StatusCode == http.StatusOK {
		if err := json.Unmarshal(data, out); err != nil {
			return 0, fmt.Errorf("nextcloud: bad JSON: %w", err)
		}
	}
	return resp.StatusCode, nil
}
