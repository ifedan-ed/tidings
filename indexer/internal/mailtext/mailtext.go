// Package mailtext turns a mail into the text chunks that get embedded.
//
// What goes into a vector decides what search by meaning finds, so this is
// where quality is won: quoted replies are dropped (otherwise every reply
// in a thread matches the first message), whitespace is collapsed, long
// bodies are split at paragraph or sentence boundaries, and every chunk
// repeats the subject and correspondents so that a chunk from the middle of
// a long mail still knows what the mail is about.
package mailtext

import (
	"crypto/sha1"
	"fmt"
	"html"
	"regexp"
	"strings"
	"unicode/utf8"
)

// Limits for chunking. bge-m3 handles 8k tokens, but shorter chunks give
// sharper matches; six chunks of ~1500 characters cover ~9k characters of
// body, which is the part of a mail that matters for finding it.
const (
	ChunkSize    = 1500
	ChunkOverlap = 200
	MaxChunks    = 6
	minBreak     = 1000 // do not break a chunk earlier than this
)

// Address is a mail address with an optional display name.
type Address struct {
	Name  string
	Email string
}

func (a Address) String() string {
	if a.Name == "" {
		return a.Email
	}
	return a.Name + " <" + a.Email + ">"
}

// Mail is the subset of a JMAP Email that is embedded.
type Mail struct {
	Subject    string
	From       []Address
	To         []Address
	Cc         []Address
	Body       string // plain text, or HTML when BodyIsHTML
	BodyIsHTML bool
}

// Header is the prefix repeated on every chunk.
func Header(m Mail) string {
	var b strings.Builder
	b.WriteString("Subject: " + oneLine(m.Subject) + "\n")
	if len(m.From) > 0 {
		b.WriteString("From: " + joinAddrs(m.From) + "\n")
	}
	if len(m.To) > 0 {
		b.WriteString("To: " + joinAddrs(m.To) + "\n")
	}
	if len(m.Cc) > 0 {
		b.WriteString("Cc: " + joinAddrs(m.Cc) + "\n")
	}
	return b.String() + "\n"
}

// Chunks returns the texts to embed for a mail, or nil when the mail has
// no text at all (no subject and no body).
func Chunks(m Mail) []string {
	body := m.Body
	if m.BodyIsHTML {
		body = HTMLToText(body)
	}
	body = Clean(StripQuoted(body))
	if body == "" && strings.TrimSpace(m.Subject) == "" {
		return nil
	}
	header := Header(m)
	if body == "" {
		return []string{strings.TrimRight(header, "\n")}
	}
	parts := Split(body, ChunkSize, ChunkOverlap, MaxChunks)
	out := make([]string, len(parts))
	for i, p := range parts {
		out[i] = header + p
	}
	return out
}

// replyIntro matches the line mail clients put above a quoted original,
// in the languages seen most often. Everything from there on is the old
// message and is dropped.
var replyIntro = regexp.MustCompile(`(?i)^\s*(on\s.{1,200}\swrote:|am\s.{1,200}\sschrieb.{0,40}:|le\s.{1,200}\sa\s[ée]crit\s?:|el\s.{1,200}\sescribi[oó]:|-{2,}\s*original message\s*-{2,}|-{2,}\s*forwarded message\s*-{2,}|_{5,})\s*$`)

// StripQuoted removes ">" quoted lines and cuts at a reply introduction.
// A forwarded message is cut too: its text belongs to the original sender
// and would otherwise dominate the forward's vector.
func StripQuoted(text string) string {
	lines := strings.Split(strings.ReplaceAll(text, "\r\n", "\n"), "\n")
	kept := lines[:0]
	for _, line := range lines {
		trimmed := strings.TrimSpace(line)
		if replyIntro.MatchString(trimmed) {
			break
		}
		if strings.HasPrefix(trimmed, ">") {
			continue
		}
		kept = append(kept, line)
	}
	return strings.Join(kept, "\n")
}

var (
	spaces     = regexp.MustCompile(`[ \t\f\v\x{00a0}]+`)
	blankLines = regexp.MustCompile(`\n\s*\n+`)
)

// Clean collapses runs of spaces, keeps paragraph breaks as one blank line
// and trims every line.
func Clean(text string) string {
	text = strings.ReplaceAll(text, "\r\n", "\n")
	text = spaces.ReplaceAllString(text, " ")
	lines := strings.Split(text, "\n")
	for i, l := range lines {
		lines[i] = strings.TrimSpace(l)
	}
	text = strings.Join(lines, "\n")
	text = blankLines.ReplaceAllString(text, "\n\n")
	return strings.TrimSpace(text)
}

var (
	dropBlocks = regexp.MustCompile(`(?is)<(script|style|head|title)\b.*?</(script|style|head|title)\s*>`)
	blockTags  = regexp.MustCompile(`(?i)<\s*(br|/p|/div|/tr|/li|/h[1-6]|/table|/blockquote)\b[^>]*>`)
	quoteBlock = regexp.MustCompile(`(?is)<blockquote\b.*?</blockquote\s*>`)
	anyTag     = regexp.MustCompile(`(?s)<[^>]*>`)
	comments   = regexp.MustCompile(`(?s)<!--.*?-->`)
)

// HTMLToText is a deliberately small HTML-to-text conversion: enough to get
// the words of an HTML-only mail for embedding. Quoted blocks are dropped
// for the same reason as ">" lines in plain text.
func HTMLToText(s string) string {
	s = comments.ReplaceAllString(s, " ")
	s = dropBlocks.ReplaceAllString(s, " ")
	s = quoteBlock.ReplaceAllString(s, "\n")
	s = blockTags.ReplaceAllString(s, "\n")
	s = anyTag.ReplaceAllString(s, " ")
	return html.UnescapeString(s)
}

// Split cuts text into at most max chunks of about size runes, preferring
// to end a chunk at a paragraph break, then a sentence end, then a line
// break, then a space, and starting the next chunk overlap runes earlier so
// a thought cut in two is still whole in one of the chunks.
func Split(text string, size, overlap, max int) []string {
	r := []rune(text)
	if len(r) <= size {
		return []string{text}
	}
	var out []string
	start := 0
	for start < len(r) && len(out) < max {
		end := start + size
		if end >= len(r) {
			out = append(out, strings.TrimSpace(string(r[start:])))
			break
		}
		end = breakPoint(r, start+minBreakFor(size), end)
		out = append(out, strings.TrimSpace(string(r[start:end])))
		next := end - overlap
		if next <= start {
			next = end
		}
		// Begin the overlap at a word boundary, not mid-word.
		for next < end && r[next] != ' ' && r[next] != '\n' {
			next++
		}
		start = next
	}
	return out
}

func minBreakFor(size int) int {
	if size <= minBreak {
		return size / 2
	}
	return minBreak
}

// breakPoint finds the best place to end a chunk in r[lo:hi], returning
// the exclusive end index.
func breakPoint(r []rune, lo, hi int) int {
	window := string(r[lo:hi])
	for _, sep := range []string{"\n\n", ". ", "! ", "? ", "\n", " "} {
		if i := strings.LastIndex(window, sep); i >= 0 {
			// i is a byte offset into window; convert to runes.
			return lo + utf8.RuneCountInString(window[:i]) + utf8.RuneCountInString(sep)
		}
	}
	return hi
}

func joinAddrs(as []Address) string {
	parts := make([]string, 0, len(as))
	for _, a := range as {
		parts = append(parts, a.String())
	}
	return strings.Join(parts, ", ")
}

func oneLine(s string) string { return strings.Join(strings.Fields(s), " ") }

// pointNamespace is a fixed, random UUID. Changing it would orphan every
// stored point, so it never changes.
var pointNamespace = [16]byte{0x6b, 0x2f, 0x0d, 0x51, 0x93, 0x4e, 0x4c, 0x1a, 0x8f, 0x37, 0x20, 0xb5, 0xd1, 0x7c, 0x44, 0x09}

// PointID is the Qdrant point id of one chunk: a UUIDv5 of user, email id
// and chunk number. Deterministic ids make re-indexing idempotent (an
// upsert overwrites instead of duplicating).
func PointID(user, emailID string, chunk int) string {
	h := sha1.New()
	h.Write(pointNamespace[:])
	fmt.Fprintf(h, "%s\x00%s\x00%d", user, emailID, chunk)
	sum := h.Sum(nil)
	var u [16]byte
	copy(u[:], sum[:16])
	u[6] = (u[6] & 0x0f) | 0x50 // version 5
	u[8] = (u[8] & 0x3f) | 0x80 // RFC 4122 variant
	return fmt.Sprintf("%x-%x-%x-%x-%x", u[0:4], u[4:6], u[6:8], u[8:10], u[10:16])
}
