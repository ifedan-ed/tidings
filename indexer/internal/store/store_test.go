package store

import (
	"path/filepath"
	"testing"
)

func TestStore(t *testing.T) {
	s, err := Open(filepath.Join(t.TempDir(), "state.db"))
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	if _, ok, _ := s.Meta("dan"); ok {
		t.Fatal("unknown user should not exist")
	}
	if err := s.UpdateMeta("dan", func(m *Meta) { m.AccountID = "a"; m.EmailState = "s1" }); err != nil {
		t.Fatal(err)
	}
	m, ok, err := s.Meta("dan")
	if err != nil || !ok || m.AccountID != "a" || m.EmailState != "s1" {
		t.Fatalf("%+v %v %v", m, ok, err)
	}
	s.MarkIndexed("dan", []string{"e1", "e2", "e3"})
	s.Unmark("dan", []string{"e2", "nope"})
	if n, _ := s.Count("dan"); n != 2 {
		t.Fatalf("count %d", n)
	}
	got, _ := s.Indexed("dan", []string{"e1", "e2"})
	if !got["e1"] || got["e2"] {
		t.Fatalf("%v", got)
	}
	users, _ := s.Keys()
	if len(users) != 1 || users[0] != "dan" {
		t.Fatalf("%v", users)
	}
	if err := s.Delete("dan"); err != nil {
		t.Fatal(err)
	}
	if err := s.Delete("dan"); err != nil {
		t.Fatal("deleting twice must be fine")
	}
	if n, _ := s.Count("dan"); n != 0 {
		t.Fatal("not deleted")
	}
}
