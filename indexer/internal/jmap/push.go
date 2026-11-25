package jmap

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
)

// Listen holds the JMAP EventSource open and calls onChange whenever the
// server reports a new Email state for the account. It returns when the
// stream ends or fails, so the caller can reconnect with backoff.
//
// The browser EventSource API cannot send an Authorization header, but a
// server-side reader can, so the stream is read here with plain net/http.
func (c *Client) Listen(ctx context.Context, s Session, onChange func()) error {
	if s.EventSourceURL == "" {
		return fmt.Errorf("jmap: the server offers no push")
	}
	u := s.EventSourceURL
	for k, v := range map[string]string{"{types}": "Email", "{closeafter}": "no", "{ping}": "60"} {
		u = strings.ReplaceAll(u, k, v)
	}
	// No overall timeout: the stream is meant to stay open for hours. The
	// server pings every 60 s, and ctx cancels it.
	stream := &http.Client{Transport: c.HTTP.Transport}
	resp, err := c.send(ctx, func(token string) (*http.Request, error) {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, u, nil)
		if err == nil {
			req.Header.Set("Authorization", token)
			req.Header.Set("Accept", "text/event-stream")
		}
		return req, err
	}, stream)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("jmap: push answered HTTP %d", resp.StatusCode)
	}
	scanner := bufio.NewScanner(resp.Body)
	scanner.Buffer(make([]byte, 64<<10), 1<<20)
	event, data := "", strings.Builder{}
	for scanner.Scan() {
		line := scanner.Text()
		switch {
		case line == "":
			if (event == "" || event == "state") && data.Len() > 0 && touchesEmail(data.String(), s.AccountID) {
				onChange()
			}
			event = ""
			data.Reset()
		case strings.HasPrefix(line, "event:"):
			event = strings.TrimSpace(line[6:])
		case strings.HasPrefix(line, "data:"):
			data.WriteString(strings.TrimSpace(line[5:]))
		}
	}
	if err := scanner.Err(); err != nil {
		return fmt.Errorf("jmap: push stream: %w", err)
	}
	return fmt.Errorf("jmap: push stream closed")
}

// touchesEmail reports whether a StateChange object names an Email change
// for the account. Unparseable data counts as a change: a needless
// Email/changes call is cheap, a missed one is not.
func touchesEmail(data, accountID string) bool {
	var sc struct {
		Changed map[string]map[string]string `json:"changed"`
	}
	if err := json.Unmarshal([]byte(data), &sc); err != nil {
		return true
	}
	_, ok := sc.Changed[accountID]["Email"]
	return ok
}
