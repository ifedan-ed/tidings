// Package mailbox names the unit the indexer works on: one mail account of
// one Nextcloud user. A user can connect several accounts (on one mail
// server or on several), and each is indexed, searched and deleted on its
// own, so two accounts never share state, vectors or progress.
package mailbox

import "strings"

// sep cannot appear in a Nextcloud user id or in the app's account ids
// (hex), so a key always splits back into the same pair.
const sep = "\x00"

// Mailbox is one account of one Nextcloud user.
type Mailbox struct {
	User    string `json:"user"`
	Account string `json:"account"`
}

// Key is the mailbox's id in the state file and in Qdrant point ids.
func (m Mailbox) Key() string {
	if m.Account == "" {
		return m.User
	}
	return m.User + sep + m.Account
}

// Legacy reports a mailbox of the first version, which had one account
// per user and no account id. Such state is only ever deleted.
func (m Mailbox) Legacy() bool { return m.Account == "" }

// String is the form used in logs.
func (m Mailbox) String() string {
	if m.Account == "" {
		return m.User
	}
	return m.User + "/" + m.Account
}

// Parse turns a Key back into a Mailbox. A key without the separator is
// a legacy one: the whole key is the user.
func Parse(key string) Mailbox {
	user, account, _ := strings.Cut(key, sep)
	return Mailbox{User: user, Account: account}
}
