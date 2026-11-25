package mailbox

import "testing"

func TestKeyRoundTrip(t *testing.T) {
	for _, m := range []Mailbox{{"dan", "a1b2"}, {"user with spaces", "ff00"}, {"legacy", ""}} {
		if got := Parse(m.Key()); got != m {
			t.Fatalf("round trip of %+v gave %+v", m, got)
		}
	}
	if !Parse("dan").Legacy() || Parse(Mailbox{"dan", "x"}.Key()).Legacy() {
		t.Fatal("legacy detection")
	}
	if (Mailbox{"dan", "a"}).Key() == (Mailbox{"dan", "b"}).Key() {
		t.Fatal("two accounts of one user must not share a key")
	}
}
