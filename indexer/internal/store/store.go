// Package store keeps the indexer's own state in a bbolt file: per mailbox
// (one account of one user, named by mailbox.Mailbox.Key), which JMAP
// account was indexed, the JMAP Email state to resume from, the
// backfill cursor, and the set of email ids that have vectors.
//
// The id set makes the status count exact (destroyed mail is subtracted
// only if it had been indexed) and lets an interrupted backfill skip mail
// already done. No mail content is stored here.
package store

import (
	"encoding/json"
	"errors"
	"time"

	bolt "go.etcd.io/bbolt"
)

var usersBucket = []byte("users")

const (
	metaKey     = "meta"
	emailBucket = "emails"
)

// Meta is a user's indexing state.
type Meta struct {
	AccountID    string    `json:"accountId"`
	Username     string    `json:"username"`
	EmailState   string    `json:"emailState"`   // JMAP state that changes are read from
	BackfillDone bool      `json:"backfillDone"` // the full listing has been embedded
	Anchor       string    `json:"anchor"`       // last email id of the backfill, newest first
	Total        int       `json:"total"`        // emails in the mailbox, from the last query
	LastSyncAt   time.Time `json:"lastSyncAt"`
	LastError    string    `json:"lastError"`
}

// Store wraps the bbolt database.
type Store struct{ db *bolt.DB }

// Open opens or creates the state file.
func Open(path string) (*Store, error) {
	db, err := bolt.Open(path, 0o600, &bolt.Options{Timeout: 5 * time.Second})
	if err != nil {
		return nil, err
	}
	err = db.Update(func(tx *bolt.Tx) error {
		_, err := tx.CreateBucketIfNotExists(usersBucket)
		return err
	})
	if err != nil {
		db.Close()
		return nil, err
	}
	return &Store{db: db}, nil
}

// Close closes the file.
func (s *Store) Close() error { return s.db.Close() }

func userBucket(tx *bolt.Tx, user string, create bool) (*bolt.Bucket, error) {
	root := tx.Bucket(usersBucket)
	if create {
		b, err := root.CreateBucketIfNotExists([]byte(user))
		if err != nil {
			return nil, err
		}
		_, err = b.CreateBucketIfNotExists([]byte(emailBucket))
		return b, err
	}
	return root.Bucket([]byte(user)), nil
}

// Meta returns the user's state; ok is false for an unknown user.
func (s *Store) Meta(user string) (m Meta, ok bool, err error) {
	err = s.db.View(func(tx *bolt.Tx) error {
		b, _ := userBucket(tx, user, false)
		if b == nil {
			return nil
		}
		raw := b.Get([]byte(metaKey))
		if raw == nil {
			return nil
		}
		ok = true
		return json.Unmarshal(raw, &m)
	})
	return m, ok, err
}

// UpdateMeta applies fn to the user's state and saves it.
func (s *Store) UpdateMeta(user string, fn func(*Meta)) error {
	return s.db.Update(func(tx *bolt.Tx) error {
		b, err := userBucket(tx, user, true)
		if err != nil {
			return err
		}
		var m Meta
		if raw := b.Get([]byte(metaKey)); raw != nil {
			if err := json.Unmarshal(raw, &m); err != nil {
				return err
			}
		}
		fn(&m)
		raw, err := json.Marshal(m)
		if err != nil {
			return err
		}
		return b.Put([]byte(metaKey), raw)
	})
}

// MarkIndexed records email ids that now have vectors.
func (s *Store) MarkIndexed(user string, ids []string) error {
	return s.db.Update(func(tx *bolt.Tx) error {
		b, err := userBucket(tx, user, true)
		if err != nil {
			return err
		}
		e := b.Bucket([]byte(emailBucket))
		for _, id := range ids {
			if err := e.Put([]byte(id), []byte{1}); err != nil {
				return err
			}
		}
		return nil
	})
}

// Unmark removes ids from the indexed set.
func (s *Store) Unmark(user string, ids []string) error {
	return s.db.Update(func(tx *bolt.Tx) error {
		b, _ := userBucket(tx, user, false)
		if b == nil {
			return nil
		}
		e := b.Bucket([]byte(emailBucket))
		for _, id := range ids {
			if err := e.Delete([]byte(id)); err != nil {
				return err
			}
		}
		return nil
	})
}

// Indexed reports which of ids already have vectors.
func (s *Store) Indexed(user string, ids []string) (map[string]bool, error) {
	out := make(map[string]bool, len(ids))
	err := s.db.View(func(tx *bolt.Tx) error {
		b, _ := userBucket(tx, user, false)
		if b == nil {
			return nil
		}
		e := b.Bucket([]byte(emailBucket))
		for _, id := range ids {
			if e.Get([]byte(id)) != nil {
				out[id] = true
			}
		}
		return nil
	})
	return out, err
}

// Count returns how many emails of user are indexed.
func (s *Store) Count(user string) (int, error) {
	n := 0
	err := s.db.View(func(tx *bolt.Tx) error {
		b, _ := userBucket(tx, user, false)
		if b == nil {
			return nil
		}
		n = b.Bucket([]byte(emailBucket)).Stats().KeyN
		return nil
	})
	return n, err
}

// Delete forgets the user entirely.
func (s *Store) Delete(user string) error {
	return s.db.Update(func(tx *bolt.Tx) error {
		err := tx.Bucket(usersBucket).DeleteBucket([]byte(user))
		if errors.Is(err, bolt.ErrBucketNotFound) {
			return nil
		}
		return err
	})
}

// Keys lists every mailbox key with state.
func (s *Store) Keys() ([]string, error) {
	var users []string
	err := s.db.View(func(tx *bolt.Tx) error {
		return tx.Bucket(usersBucket).ForEachBucket(func(k []byte) error {
			users = append(users, string(k))
			return nil
		})
	})
	return users, err
}
