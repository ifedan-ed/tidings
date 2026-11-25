package config

import (
	"strings"
	"testing"
)

func full() map[string]string {
	return map[string]string{
		"NEXTCLOUD_URL":     "https://cloud.example.com/",
		"INDEXER_SECRET":    strings.Repeat("s", 40),
		"LITELLM_URL":       "http://litellm:4000",
		"LITELLM_KEY":       "k",
		"EMBEDDING_MODEL":   "cloudflare-bge-m3",
		"QDRANT_URL":        "http://qdrant:6333",
		"QDRANT_API_KEY":    "q",
		"QDRANT_COLLECTION": "tidings_mail",
		"DATA_DIR":          "/data",
		"LISTEN_ADDR":       ":8080",
	}
}

func lookup(m map[string]string) func(string) (string, bool) {
	return func(k string) (string, bool) { v, ok := m[k]; return v, ok }
}

func TestLoadValid(t *testing.T) {
	c, err := Load(lookup(full()))
	if err != nil {
		t.Fatal(err)
	}
	if c.NextcloudURL != "https://cloud.example.com" {
		t.Fatalf("trailing slash not trimmed: %q", c.NextcloudURL)
	}
}

func TestLoadReportsEveryMissingValue(t *testing.T) {
	m := full()
	delete(m, "EMBEDDING_MODEL")
	m["QDRANT_URL"] = " "
	_, err := Load(lookup(m))
	if err == nil || !strings.Contains(err.Error(), "EMBEDDING_MODEL is not set") || !strings.Contains(err.Error(), "QDRANT_URL is not set") {
		t.Fatalf("got %v", err)
	}
}

func TestLoadRejectsBadValues(t *testing.T) {
	m := full()
	m["INDEXER_SECRET"] = "short"
	m["LITELLM_URL"] = "litellm:4000"
	m["LISTEN_ADDR"] = "8080"
	_, err := Load(lookup(m))
	for _, want := range []string{"INDEXER_SECRET must", "LITELLM_URL must", "LISTEN_ADDR must"} {
		if err == nil || !strings.Contains(err.Error(), want) {
			t.Fatalf("want %q in %v", want, err)
		}
	}
}
