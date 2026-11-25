package embed

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

func fakeLiteLLM(t *testing.T, calls *atomic.Int32) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/model/info":
			w.Write([]byte(`{"data":[{"model_name":"bge","model_info":{"mode":"embedding"}},{"model_name":"chat","model_info":{"mode":"chat"}}]}`))
		case "/v1/embeddings":
			calls.Add(1)
			var req struct {
				Model string   `json:"model"`
				Input []string `json:"input"`
			}
			json.NewDecoder(r.Body).Decode(&req)
			if req.Model != "bge" {
				w.WriteHeader(400)
				return
			}
			type d struct {
				Index     int       `json:"index"`
				Embedding []float32 `json:"embedding"`
			}
			var out []d
			// Reverse order to prove the client sorts by index.
			for i := len(req.Input) - 1; i >= 0; i-- {
				out = append(out, d{i, []float32{float32(len(req.Input[i])), 1}})
			}
			json.NewEncoder(w).Encode(map[string]any{"data": out})
		}
	}))
}

func TestCheckModel(t *testing.T) {
	var calls atomic.Int32
	srv := fakeLiteLLM(t, &calls)
	defer srv.Close()
	if err := New(srv.URL, "k", "bge", 2).CheckModel(context.Background()); err != nil {
		t.Fatal(err)
	}
	if err := New(srv.URL, "k", "chat", 2).CheckModel(context.Background()); err == nil || !strings.Contains(err.Error(), "not an embedding model") {
		t.Fatalf("got %v", err)
	}
	if err := New(srv.URL, "k", "missing", 2).CheckModel(context.Background()); err == nil || !strings.Contains(err.Error(), "not offered") {
		t.Fatalf("got %v", err)
	}
}

func TestEmbedBatchesAndKeepsOrder(t *testing.T) {
	var calls atomic.Int32
	srv := fakeLiteLLM(t, &calls)
	defer srv.Close()
	c := New(srv.URL, "k", "bge", 2)
	texts := make([]string, 70)
	for i := range texts {
		texts[i] = strings.Repeat("x", i+1)
	}
	vecs, err := c.Embed(context.Background(), texts)
	if err != nil {
		t.Fatal(err)
	}
	if calls.Load() != 3 {
		t.Fatalf("want 3 batched calls, got %d", calls.Load())
	}
	for i, v := range vecs {
		if int(v[0]) != i+1 {
			t.Fatalf("order broken at %d", i)
		}
	}
	if !c.Healthy() {
		t.Fatal("should be healthy")
	}
}

func TestEmbedFailureIsUnavailable(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(502) }))
	defer srv.Close()
	c := New(srv.URL, "k", "bge", 1)
	_, err := c.Embed(context.Background(), []string{"a"})
	if !errors.Is(err, ErrUnavailable) || c.Healthy() {
		t.Fatalf("got %v", err)
	}
}
