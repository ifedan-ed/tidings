// Package config reads the indexer's settings from the environment.
//
// Every setting is required. There are deliberately no defaults: a missing
// model name or URL must stop the service at start-up with a clear message,
// not send mail text to some guessed endpoint.
package config

import (
	"errors"
	"fmt"
	"net/url"
	"os"
	"strings"
)

// Config holds the validated settings.
type Config struct {
	NextcloudURL     string // base URL of Nextcloud, e.g. https://cloud.example.com
	IndexerSecret    string // shared with the Nextcloud app, sent as a Bearer token both ways
	LiteLLMURL       string // base URL of the LiteLLM proxy
	LiteLLMKey       string
	EmbeddingModel   string // the LiteLLM model name; must be an embedding model
	QdrantURL        string
	QdrantAPIKey     string
	QdrantCollection string
	DataDir          string // where the bbolt state file lives
	ListenAddr       string // e.g. ":8080"
}

// MinSecretLength guards against a short, guessable shared secret.
const MinSecretLength = 32

// Load reads Config from a lookup function (os.LookupEnv in production,
// a map in tests) and reports every problem at once.
func Load(lookup func(string) (string, bool)) (Config, error) {
	var problems []string
	get := func(name string) string {
		v, ok := lookup(name)
		v = strings.TrimSpace(v)
		if !ok || v == "" {
			problems = append(problems, name+" is not set")
		}
		return v
	}
	c := Config{
		NextcloudURL:     strings.TrimRight(get("NEXTCLOUD_URL"), "/"),
		IndexerSecret:    get("INDEXER_SECRET"),
		LiteLLMURL:       strings.TrimRight(get("LITELLM_URL"), "/"),
		LiteLLMKey:       get("LITELLM_KEY"),
		EmbeddingModel:   get("EMBEDDING_MODEL"),
		QdrantURL:        strings.TrimRight(get("QDRANT_URL"), "/"),
		QdrantAPIKey:     get("QDRANT_API_KEY"),
		QdrantCollection: get("QDRANT_COLLECTION"),
		DataDir:          get("DATA_DIR"),
		ListenAddr:       get("LISTEN_ADDR"),
	}
	for name, v := range map[string]string{"NEXTCLOUD_URL": c.NextcloudURL, "LITELLM_URL": c.LiteLLMURL, "QDRANT_URL": c.QdrantURL} {
		if v == "" {
			continue
		}
		u, err := url.Parse(v)
		if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
			problems = append(problems, name+" must be a full http(s) URL")
		}
	}
	if c.IndexerSecret != "" && len(c.IndexerSecret) < MinSecretLength {
		problems = append(problems, fmt.Sprintf("INDEXER_SECRET must be at least %d characters", MinSecretLength))
	}
	if c.ListenAddr != "" && !strings.Contains(c.ListenAddr, ":") {
		problems = append(problems, "LISTEN_ADDR must look like :8080 or host:8080")
	}
	if len(problems) > 0 {
		return Config{}, errors.New("configuration: " + strings.Join(sorted(problems), "; "))
	}
	return c, nil
}

// FromEnv is Load over the process environment.
func FromEnv() (Config, error) { return Load(os.LookupEnv) }

// sorted keeps error messages stable (map iteration above is random).
func sorted(s []string) []string {
	for i := 1; i < len(s); i++ {
		for j := i; j > 0 && s[j] < s[j-1]; j-- {
			s[j], s[j-1] = s[j-1], s[j]
		}
	}
	return s
}
