package mailtext

import (
	"regexp"
	"strings"
	"testing"
	"unicode/utf8"
)

func TestStripQuoted(t *testing.T) {
	in := "Thanks, see you Tuesday.\n\nOn Mon, 3 Nov 2026 at 10:00, Ann <ann@example.com> wrote:\n> Shall we meet?\n> Ann"
	got := Clean(StripQuoted(in))
	if got != "Thanks, see you Tuesday." {
		t.Fatalf("got %q", got)
	}
	in = "Top\n> quoted\nmiddle\n-----Original Message-----\nold"
	if got := Clean(StripQuoted(in)); got != "Top\nmiddle" {
		t.Fatalf("got %q", got)
	}
}

func TestClean(t *testing.T) {
	got := Clean("  a   b \r\n\r\n\r\n\n c\t\td  ")
	if got != "a b\n\nc d" {
		t.Fatalf("got %q", got)
	}
}

func TestHTMLToText(t *testing.T) {
	in := `<html><head><style>p{}</style></head><body><p>Hello&nbsp;<b>there</b></p><blockquote>old stuff</blockquote><div>Bye &amp; thanks</div><script>x()</script></body></html>`
	got := Clean(HTMLToText(in))
	if got != "Hello there\n\nBye & thanks" {
		t.Fatalf("got %q", got)
	}
}

func TestSplitShortTextIsOneChunk(t *testing.T) {
	if got := Split("short", 1500, 200, 6); len(got) != 1 || got[0] != "short" {
		t.Fatalf("got %v", got)
	}
}

func TestSplitPrefersSentencesAndOverlaps(t *testing.T) {
	sentence := "The quick brown fox jumps over the lazy dog near the riverbank. "
	text := strings.Repeat(sentence, 60) // ~3800 runes
	chunks := Split(text, 1500, 200, 6)
	if len(chunks) < 3 {
		t.Fatalf("want >=3 chunks, got %d", len(chunks))
	}
	for i, c := range chunks {
		if utf8.RuneCountInString(c) > 1500 {
			t.Fatalf("chunk %d too long", i)
		}
		if i < len(chunks)-1 && !strings.HasSuffix(c, ".") {
			t.Fatalf("chunk %d does not end at a sentence: %q", i, c[len(c)-20:])
		}
	}
	// Overlap: the start of chunk 2 appears at the end of chunk 1.
	head := chunks[1][:40]
	if !strings.Contains(chunks[0], head) {
		t.Fatalf("no overlap between chunk 0 and 1")
	}
}

func TestSplitIsRuneSafeAndCapped(t *testing.T) {
	text := strings.Repeat("Привет мир, это письмо. ", 2000)
	chunks := Split(text, 1500, 200, 6)
	if len(chunks) != 6 {
		t.Fatalf("want cap of 6, got %d", len(chunks))
	}
	for _, c := range chunks {
		if !utf8.ValidString(c) {
			t.Fatal("invalid utf8 in chunk")
		}
	}
}

func TestSplitWithoutSpaces(t *testing.T) {
	chunks := Split(strings.Repeat("x", 4000), 1500, 200, 6)
	if len(chunks) < 3 || utf8.RuneCountInString(chunks[0]) != 1500 {
		t.Fatalf("got %d chunks", len(chunks))
	}
}

func TestChunksCarryHeader(t *testing.T) {
	m := Mail{Subject: "Flight  to Lagos", From: []Address{{Name: "Air", Email: "no-reply@air.example"}}, To: []Address{{Email: "me@example.com"}}, Body: strings.Repeat("Your booking is confirmed. ", 120)}
	chunks := Chunks(m)
	if len(chunks) < 2 {
		t.Fatalf("want several chunks, got %d", len(chunks))
	}
	for _, c := range chunks {
		if !strings.HasPrefix(c, "Subject: Flight to Lagos\nFrom: Air <no-reply@air.example>\nTo: me@example.com\n\n") {
			t.Fatalf("missing header: %q", c[:80])
		}
	}
}

func TestChunksEmptyMail(t *testing.T) {
	if Chunks(Mail{}) != nil {
		t.Fatal("empty mail should give no chunks")
	}
	if got := Chunks(Mail{Subject: "Only a subject"}); len(got) != 1 || got[0] != "Subject: Only a subject" {
		t.Fatalf("got %q", got)
	}
}

func TestPointID(t *testing.T) {
	a := PointID("dan", "M1", 0)
	if a != PointID("dan", "M1", 0) {
		t.Fatal("not deterministic")
	}
	if a == PointID("dan", "M1", 1) || a == PointID("ann", "M1", 0) {
		t.Fatal("collision")
	}
	// "dan"+"M1" must not equal "da"+"nM1": the separator prevents it.
	if PointID("dan", "M1", 0) == PointID("da", "nM1", 0) {
		t.Fatal("separator missing")
	}
	if !regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`).MatchString(a) {
		t.Fatalf("not a v5 uuid: %s", a)
	}
}
