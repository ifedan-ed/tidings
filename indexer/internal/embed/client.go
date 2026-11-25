// Package embed gets embeddings from LiteLLM, which is the only way this
// service reaches a model. The model is one explicit setting; if it is
// missing or not an embedding model, the service says so and does not
// pick another.
package embed

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"sync/atomic"
	"time"
)

// BatchSize is how many texts go into one embeddings call.
const BatchSize = 32

// ErrUnavailable wraps every failure to get embeddings, so callers can
// answer "the embedding model is not reachable" without string matching.
var ErrUnavailable = errors.New("the embedding model is not reachable")

// Client calls LiteLLM's OpenAI-compatible API.
type Client struct {
	BaseURL string
	Key     string
	Model   string
	HTTP    *http.Client
	// sem limits concurrent embedding calls across all users, so one big
	// backfill cannot flood LiteLLM (and the provider behind it).
	sem chan struct{}
	ok  atomic.Bool
}

// New builds a client allowing `concurrency` calls at once.
func New(baseURL, key, model string, concurrency int) *Client {
	return &Client{BaseURL: baseURL, Key: key, Model: model, HTTP: &http.Client{Timeout: 120 * time.Second}, sem: make(chan struct{}, concurrency)}
}

// Healthy reports the outcome of the last call.
func (c *Client) Healthy() bool { return c.ok.Load() }

// CheckModel confirms through /model/info that the configured model exists
// and has mode "embedding".
func (c *Client) CheckModel(ctx context.Context) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.BaseURL+"/model/info", nil)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.Key)
	resp, err := c.HTTP.Do(req)
	if err != nil {
		c.ok.Store(false)
		return fmt.Errorf("%w: %v", ErrUnavailable, err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		c.ok.Store(false)
		return fmt.Errorf("%w: LiteLLM /model/info answered HTTP %d", ErrUnavailable, resp.StatusCode)
	}
	var info struct {
		Data []struct {
			ModelName string `json:"model_name"`
			ModelInfo struct {
				Mode string `json:"mode"`
			} `json:"model_info"`
		} `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&info); err != nil {
		return fmt.Errorf("%w: bad /model/info answer: %v", ErrUnavailable, err)
	}
	for _, m := range info.Data {
		if m.ModelName != c.Model {
			continue
		}
		if m.ModelInfo.Mode != "embedding" {
			return fmt.Errorf("EMBEDDING_MODEL %q is a %q model, not an embedding model", c.Model, m.ModelInfo.Mode)
		}
		c.ok.Store(true)
		return nil
	}
	c.ok.Store(false)
	return fmt.Errorf("EMBEDDING_MODEL %q is not offered by LiteLLM", c.Model)
}

// Embed returns one vector per text, in order, batching as needed.
func (c *Client) Embed(ctx context.Context, texts []string) ([][]float32, error) {
	out := make([][]float32, 0, len(texts))
	for start := 0; start < len(texts); start += BatchSize {
		end := min(start+BatchSize, len(texts))
		vecs, err := c.embedBatch(ctx, texts[start:end])
		if err != nil {
			return nil, err
		}
		out = append(out, vecs...)
	}
	return out, nil
}

func (c *Client) embedBatch(ctx context.Context, texts []string) ([][]float32, error) {
	select {
	case c.sem <- struct{}{}:
	case <-ctx.Done():
		return nil, ctx.Err()
	}
	defer func() { <-c.sem }()

	body, _ := json.Marshal(map[string]any{"model": c.Model, "input": texts})
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/v1/embeddings", bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.Key)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.HTTP.Do(req)
	if err != nil {
		c.ok.Store(false)
		return nil, fmt.Errorf("%w: %v", ErrUnavailable, err)
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 256<<20))
	if err != nil {
		c.ok.Store(false)
		return nil, fmt.Errorf("%w: %v", ErrUnavailable, err)
	}
	if resp.StatusCode != http.StatusOK {
		c.ok.Store(false)
		return nil, fmt.Errorf("%w: LiteLLM answered HTTP %d: %s", ErrUnavailable, resp.StatusCode, truncate(string(data), 300))
	}
	var parsed struct {
		Data []struct {
			Index     int       `json:"index"`
			Embedding []float32 `json:"embedding"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &parsed); err != nil {
		c.ok.Store(false)
		return nil, fmt.Errorf("%w: bad embeddings answer: %v", ErrUnavailable, err)
	}
	if len(parsed.Data) != len(texts) {
		c.ok.Store(false)
		return nil, fmt.Errorf("%w: asked for %d embeddings, got %d", ErrUnavailable, len(texts), len(parsed.Data))
	}
	vecs := make([][]float32, len(texts))
	for _, d := range parsed.Data {
		if d.Index < 0 || d.Index >= len(texts) || len(d.Embedding) == 0 {
			c.ok.Store(false)
			return nil, fmt.Errorf("%w: malformed embedding at index %d", ErrUnavailable, d.Index)
		}
		vecs[d.Index] = d.Embedding
	}
	c.ok.Store(true)
	return vecs, nil
}

func truncate(s string, n int) string {
	if len(s) <= n {
		return s
	}
	return s[:n] + "…"
}
