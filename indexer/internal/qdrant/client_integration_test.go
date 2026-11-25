package qdrant

// Runs against a real Qdrant when QDRANT_TEST_URL is set, e.g. by
// scripts/test-qdrant.sh, which starts a throwaway container.

import (
	"context"
	"os"
	"testing"

	"github.com/ifedan-ed/tidings/indexer/internal/mailbox"
	"github.com/ifedan-ed/tidings/indexer/internal/mailtext"
)

func realClient(t *testing.T) *Client {
	url := os.Getenv("QDRANT_TEST_URL")
	if url == "" {
		t.Skip("QDRANT_TEST_URL not set")
	}
	c := New(url, os.Getenv("QDRANT_TEST_KEY"), "tidings_test")
	ctx := context.Background()
	_ = c.DropCollection(ctx)
	t.Cleanup(func() { _ = c.DropCollection(context.Background()) })
	return c
}

func vec(x, y, z float32) []float32 { return []float32{x, y, z} }

func TestQdrantRoundTrip(t *testing.T) {
	c := realClient(t)
	ctx := context.Background()
	if err := c.EnsureCollection(ctx, 3); err != nil {
		t.Fatal(err)
	}
	// Idempotent.
	if err := c.EnsureCollection(ctx, 3); err != nil {
		t.Fatal(err)
	}
	if err := c.EnsureCollection(ctx, 4); err == nil {
		t.Fatal("size mismatch must fail")
	}
	danWork := mailbox.Mailbox{User: "dan", Account: "a1"}
	danHome := mailbox.Mailbox{User: "dan", Account: "b2"}
	ann := mailbox.Mailbox{User: "ann", Account: "a1"}
	legacy := mailbox.Mailbox{User: "dan"}
	point := func(m mailbox.Mailbox, email string, chunk int, v []float32) Point {
		return Point{ID: mailtext.PointID(m.Key(), email, chunk), Vector: v, User: m.User, Account: m.Account, EmailID: email, Chunk: chunk}
	}
	pts := []Point{
		point(danWork, "A", 0, vec(1, 0, 0)),
		point(danWork, "A", 1, vec(0.9, 0.1, 0)),
		point(danWork, "B", 0, vec(0, 1, 0)),
		// The same email id in another account of the same user: a
		// different mail, and it must stay a separate hit.
		point(danHome, "A", 0, vec(0.95, 0.05, 0)),
		point(ann, "C", 0, vec(1, 0, 0)),
		// A point from the first version, without an account.
		point(legacy, "OLD", 0, vec(1, 0, 0)),
	}
	if err := c.Upsert(ctx, pts); err != nil {
		t.Fatal(err)
	}
	hits, err := c.Search(ctx, "dan", []string{"a1", "b2"}, vec(1, 0, 0), 10)
	if err != nil {
		t.Fatal(err)
	}
	if len(hits) != 3 || hits[0] != (Hit{Account: "a1", EmailID: "A", Score: hits[0].Score}) || hits[1].Account != "b2" || hits[1].EmailID != "A" || hits[2].EmailID != "B" {
		t.Fatalf("want a1/A, b2/A, a1/B; one per mail; never ann's or legacy points: %+v", hits)
	}
	only, err := c.Search(ctx, "dan", []string{"b2"}, vec(1, 0, 0), 10)
	if err != nil || len(only) != 1 || only[0].Account != "b2" {
		t.Fatalf("searching one account must stay in it: %+v %v", only, err)
	}
	if err := c.DeleteEmails(ctx, danWork, []string{"A"}); err != nil {
		t.Fatal(err)
	}
	if n, _ := c.Count(ctx, danWork); n != 1 {
		t.Fatalf("want 1 point left in a1, got %d", n)
	}
	if n, _ := c.Count(ctx, danHome); n != 1 {
		t.Fatalf("deleting a1/A must not touch b2/A, got %d", n)
	}
	if err := c.DeleteMailbox(ctx, legacy); err != nil {
		t.Fatal(err)
	}
	if n, _ := c.Count(ctx, legacy); n != 0 {
		t.Fatalf("legacy points should be gone, got %d", n)
	}
	if n, _ := c.Count(ctx, danHome); n != 1 {
		t.Fatalf("deleting legacy points must leave accounts alone, got %d", n)
	}
	if err := c.DeleteMailbox(ctx, danHome); err != nil {
		t.Fatal(err)
	}
	if n, _ := c.Count(ctx, danWork); n != 1 {
		t.Fatalf("deleting b2 must leave a1, got %d", n)
	}
	if err := c.DeleteUser(ctx, "dan"); err != nil {
		t.Fatal(err)
	}
	if n, _ := c.Count(ctx, danWork); n != 0 {
		t.Fatalf("dan should be empty, got %d", n)
	}
	if n, _ := c.Count(ctx, ann); n != 1 {
		t.Fatalf("ann must be untouched, got %d", n)
	}
}

func TestQdrantWrongKeyIsUnavailable(t *testing.T) {
	if os.Getenv("QDRANT_TEST_URL") == "" || os.Getenv("QDRANT_TEST_KEY") == "" {
		t.Skip("needs a keyed Qdrant")
	}
	c := New(os.Getenv("QDRANT_TEST_URL"), "wrong", "tidings_test")
	if err := c.Ping(context.Background()); err == nil || c.Healthy() {
		t.Fatal("wrong key must be reported")
	}
}

func TestQdrantSimilar(t *testing.T) {
	c := realClient(t)
	ctx := context.Background()
	if err := c.EnsureCollection(ctx, 3); err != nil {
		t.Fatal(err)
	}
	dan := mailbox.Mailbox{User: "dan", Account: "a1"}
	ann := mailbox.Mailbox{User: "ann", Account: "a1"}
	point := func(m mailbox.Mailbox, email string, chunk int, v []float32) Point {
		return Point{ID: mailtext.PointID(m.Key(), email, chunk), Vector: v, User: m.User, Account: m.Account, EmailID: email, Chunk: chunk}
	}
	if err := c.Upsert(ctx, []Point{
		// A long mail in two chunks: matched on both (their average).
		point(dan, "TRIP", 0, vec(1, 0, 0)),
		point(dan, "TRIP", 1, vec(0, 1, 0)),
		point(dan, "BOTH", 0, vec(0.7, 0.7, 0)),
		point(dan, "FIRST", 0, vec(1, 0, 0.2)),
		point(dan, "OTHER", 0, vec(0, 0, 1)),
		point(ann, "ANNS", 0, vec(0.7, 0.7, 0)),
	}); err != nil {
		t.Fatal(err)
	}
	hits, err := c.Similar(ctx, "dan", []string{"a1"}, "a1", "TRIP", 10)
	if err != nil {
		t.Fatal(err)
	}
	if len(hits) != 3 || hits[0].EmailID != "BOTH" {
		t.Fatalf("want BOTH first (closest to the average), never TRIP itself or ann's mail: %+v", hits)
	}
	for _, h := range hits {
		if h.EmailID == "TRIP" || h.EmailID == "ANNS" {
			t.Fatalf("leak: %+v", hits)
		}
	}
	if _, err := c.Similar(ctx, "dan", []string{"a1"}, "a1", "MISSING", 5); err != ErrNotIndexed {
		t.Fatalf("want ErrNotIndexed, got %v", err)
	}
}
