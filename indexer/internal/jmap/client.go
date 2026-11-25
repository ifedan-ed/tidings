// Package jmap is the small part of JMAP (RFC 8620/8621) the indexer needs:
// the session, Email/query, Email/get, Email/changes, and push over
// EventSource. It is read-only by design; the indexer never changes mail.
package jmap

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const (
	capCore = "urn:ietf:params:jmap:core"
	capMail = "urn:ietf:params:jmap:mail"
)

var (
	// ErrUnauthorized is a 401 from the server even after a fresh token.
	ErrUnauthorized = errors.New("jmap: the mail server refused the token")
	// ErrCannotCalculateChanges means the stored state is too old; the
	// caller must start over from a full listing.
	ErrCannotCalculateChanges = errors.New("jmap: cannot calculate changes")
	// ErrAnchorNotFound means the query anchor email no longer exists.
	ErrAnchorNotFound = errors.New("jmap: anchor not found")
)

// TokenFunc returns the Authorization header value for the mailbox;
// refresh=true asks for a new one because the last one was refused.
type TokenFunc func(ctx context.Context, refresh bool) (string, error)

// Session is the part of the JMAP session object the indexer uses.
type Session struct {
	Username       string
	AccountID      string
	APIURL         string
	EventSourceURL string
}

// Client is bound to one user.
type Client struct {
	HTTP  *http.Client
	Token TokenFunc
}

// New builds a client. Streams (push) use their own client without a
// total timeout, see Listen.
func New(token TokenFunc) *Client {
	return &Client{HTTP: &http.Client{Timeout: 60 * time.Second}, Token: token}
}

// send performs an authorised request and retries exactly once with a
// fresh token on 401, because access tokens expire within the hour.
func (c *Client) send(ctx context.Context, build func(token string) (*http.Request, error), hc *http.Client) (*http.Response, error) {
	for attempt := 0; attempt < 2; attempt++ {
		token, err := c.Token(ctx, attempt > 0)
		if err != nil {
			return nil, err
		}
		req, err := build(token)
		if err != nil {
			return nil, err
		}
		resp, err := hc.Do(req)
		if err != nil {
			return nil, fmt.Errorf("the mail server is not reachable: %w", err)
		}
		if resp.StatusCode == http.StatusUnauthorized {
			resp.Body.Close()
			continue
		}
		return resp, nil
	}
	return nil, ErrUnauthorized
}

// GetSession fetches and parses the session.
func (c *Client) GetSession(ctx context.Context, sessionURL string) (Session, error) {
	resp, err := c.send(ctx, func(token string) (*http.Request, error) {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, sessionURL, nil)
		if err == nil {
			req.Header.Set("Authorization", token)
			req.Header.Set("Accept", "application/json")
		}
		return req, err
	}, c.HTTP)
	if err != nil {
		return Session{}, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return Session{}, fmt.Errorf("jmap: session answered HTTP %d", resp.StatusCode)
	}
	var raw struct {
		Username        string            `json:"username"`
		APIURL          string            `json:"apiUrl"`
		EventSourceURL  string            `json:"eventSourceUrl"`
		PrimaryAccounts map[string]string `json:"primaryAccounts"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 4<<20)).Decode(&raw); err != nil {
		return Session{}, fmt.Errorf("jmap: bad session: %w", err)
	}
	s := Session{Username: raw.Username, AccountID: raw.PrimaryAccounts[capMail], APIURL: raw.APIURL, EventSourceURL: raw.EventSourceURL}
	if s.AccountID == "" || s.APIURL == "" {
		return Session{}, errors.New("jmap: the session has no mail account")
	}
	return s, nil
}

type invocation [3]json.RawMessage

// call runs one method and decodes its arguments into out. A JMAP error
// response is returned as an error carrying its type.
func (c *Client) call(ctx context.Context, s Session, method string, args any, out any) error {
	argBytes, err := json.Marshal(args)
	if err != nil {
		return err
	}
	body, err := json.Marshal(map[string]any{
		"using":       []string{capCore, capMail},
		"methodCalls": []any{[]any{method, json.RawMessage(argBytes), "0"}},
	})
	if err != nil {
		return err
	}
	resp, err := c.send(ctx, func(token string) (*http.Request, error) {
		req, err := http.NewRequestWithContext(ctx, http.MethodPost, s.APIURL, bytes.NewReader(body))
		if err == nil {
			req.Header.Set("Authorization", token)
			req.Header.Set("Content-Type", "application/json")
		}
		return req, err
	}, c.HTTP)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 2000))
		return fmt.Errorf("jmap: %s answered HTTP %d: %s", method, resp.StatusCode, strings.TrimSpace(string(b)))
	}
	var envelope struct {
		MethodResponses []invocation `json:"methodResponses"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 64<<20)).Decode(&envelope); err != nil {
		return fmt.Errorf("jmap: bad response: %w", err)
	}
	if len(envelope.MethodResponses) == 0 {
		return errors.New("jmap: empty response")
	}
	var name string
	_ = json.Unmarshal(envelope.MethodResponses[0][0], &name)
	if name == "error" {
		var e struct {
			Type        string `json:"type"`
			Description string `json:"description"`
		}
		_ = json.Unmarshal(envelope.MethodResponses[0][1], &e)
		switch e.Type {
		case "cannotCalculateChanges":
			return ErrCannotCalculateChanges
		case "anchorNotFound":
			return ErrAnchorNotFound
		}
		return fmt.Errorf("jmap: %s failed: %s %s", method, e.Type, e.Description)
	}
	return json.Unmarshal(envelope.MethodResponses[0][1], out)
}

// EmailState returns the account's current Email state string.
func (c *Client) EmailState(ctx context.Context, s Session) (string, error) {
	var out struct {
		State string `json:"state"`
	}
	err := c.call(ctx, s, "Email/get", map[string]any{"accountId": s.AccountID, "ids": []string{}}, &out)
	return out.State, err
}

// QueryPage lists email ids newest first. With an anchor, the page starts
// right after that email, which stays correct when new mail arrives at the
// top during a long backfill (a position offset would shift).
func (c *Client) QueryPage(ctx context.Context, s Session, anchor string, limit int) (ids []string, total int, err error) {
	args := map[string]any{
		"accountId":       s.AccountID,
		"sort":            []map[string]any{{"property": "receivedAt", "isAscending": false}},
		"limit":           limit,
		"calculateTotal":  true,
		"collapseThreads": false,
	}
	if anchor != "" {
		args["anchor"] = anchor
		args["anchorOffset"] = 1
	}
	var out struct {
		IDs   []string `json:"ids"`
		Total int      `json:"total"`
	}
	err = c.call(ctx, s, "Email/query", args, &out)
	return out.IDs, out.Total, err
}

// Address as JMAP sends it.
type Address struct {
	Name  string `json:"name"`
	Email string `json:"email"`
}

// Email is the subset of properties fetched for embedding.
type Email struct {
	ID         string     `json:"id"`
	Subject    string     `json:"subject"`
	From       []Address  `json:"from"`
	To         []Address  `json:"to"`
	Cc         []Address  `json:"cc"`
	ReceivedAt time.Time  `json:"receivedAt"`
	Preview    string     `json:"preview"`
	TextBody   []BodyPart `json:"textBody"`
	BodyValues map[string]struct {
		Value string `json:"value"`
	} `json:"bodyValues"`
}

// BodyPart is a text body part reference.
type BodyPart struct {
	PartID string `json:"partId"`
	Type   string `json:"type"`
}

// Text returns the joined text body and whether it is HTML (JMAP puts the
// HTML part in textBody when a mail has no plain-text alternative). When
// no body value came back, the server's preview is used: it is the only
// text the mail has.
func (e Email) Text() (string, bool) {
	var parts []string
	isHTML := false
	for _, p := range e.TextBody {
		if v, ok := e.BodyValues[p.PartID]; ok && strings.TrimSpace(v.Value) != "" {
			parts = append(parts, v.Value)
			if strings.EqualFold(p.Type, "text/html") {
				isHTML = true
			}
		}
	}
	if len(parts) == 0 {
		return e.Preview, false
	}
	return strings.Join(parts, "\n\n"), isHTML
}

// GetEmails fetches the given emails with their text bodies.
func (c *Client) GetEmails(ctx context.Context, s Session, ids []string) ([]Email, error) {
	if len(ids) == 0 {
		return nil, nil
	}
	var out struct {
		List []Email `json:"list"`
	}
	err := c.call(ctx, s, "Email/get", map[string]any{
		"accountId":           s.AccountID,
		"ids":                 ids,
		"properties":          []string{"id", "subject", "from", "to", "cc", "receivedAt", "preview", "textBody", "bodyValues"},
		"fetchTextBodyValues": true,
		"maxBodyValueBytes":   20000,
	}, &out)
	return out.List, err
}

// Changes is one Email/changes answer.
type Changes struct {
	OldState       string   `json:"oldState"`
	NewState       string   `json:"newState"`
	HasMoreChanges bool     `json:"hasMoreChanges"`
	Created        []string `json:"created"`
	Updated        []string `json:"updated"`
	Destroyed      []string `json:"destroyed"`
}

// EmailChanges lists what changed since state.
func (c *Client) EmailChanges(ctx context.Context, s Session, since string) (Changes, error) {
	var out Changes
	err := c.call(ctx, s, "Email/changes", map[string]any{"accountId": s.AccountID, "sinceState": since, "maxChanges": 500}, &out)
	return out, err
}
