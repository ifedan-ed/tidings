/**
 * Building outgoing mail as JMAP objects. Pure functions, so the exact wire
 * format is covered by unit tests.
 */
import type { Email, EmailAddress, Identity } from '../jmap/types'
import { baseSubject, fileSize, longDate } from '../util/format'
import { displayName, formatAddress } from './address'
import { escapeHtml } from './html'

export interface ComposeAttachment {
	/** Local key for the UI list. */
	key: string
	name: string
	type: string
	size: number
	/** Set once uploaded as a blob (attached). */
	blobId?: string
	/** The account whose server holds blobId. */
	acct?: string
	/** Set once shared from Nextcloud (sent as a link). */
	link?: string
	mode: 'attach' | 'link'
	/** tooBig: over a server limit; waits for the switch to a link (or Send does it). */
	state: 'uploading' | 'ready' | 'error' | 'tooBig'
	/** The limit it breaks, in bytes, when tooBig. */
	limit?: number
	progress?: number
	error?: string
	/** Nextcloud path, when the file came from Files. */
	path?: string
	/** The local file, until it is uploaded. */
	file?: File
}

export interface Draft {
	/** The account the message is sent from. */
	account: string
	identityId: string | null
	to: EmailAddress[]
	cc: EmailAddress[]
	bcc: EmailAddress[]
	subject: string
	/** Rich text from the editor. */
	html: string
	/** Plain text alternative, derived from the editor. */
	text: string
	attachments: ComposeAttachment[]
	inReplyTo: string[] | null
	references: string[] | null
	/** The draft email currently saved on the server, replaced on each save. */
	savedId: string | null
	/** The account savedId lives in (the From account may change after a save). */
	savedAccount: string | null
	/** "Remind me if no reply" by this time (ms), set after sending. */
	remindAt: number | null
}

export function emptyDraft(account: string, identity: Identity | null): Draft {
	return {
		account, identityId: identity?.id ?? null, to: [], cc: [], bcc: [], subject: '', html: '', text: '',
		attachments: [], inReplyTo: null, references: null, savedId: null, savedAccount: null, remindAt: null,
	}
}

/**
 * The identity to answer from: the one the original was addressed to, so
 * a reply to a message sent to an alias comes from that alias. Otherwise
 * the account's own address, otherwise the first identity.
 */
export function pickIdentity(identities: Identity[], original: Email | null, username: string): Identity | null {
	const lower = (s: string) => s.toLowerCase()
	if (original) {
		const addressed = new Set([...(original.to ?? []), ...(original.cc ?? []), ...(original.bcc ?? [])].map((a) => lower(a.email)))
		const hit = identities.find((i) => addressed.has(lower(i.email)))
		if (hit) return hit
	}
	return identities.find((i) => lower(i.email) === lower(username)) ?? identities[0] ?? null
}

/**
 * The identity's signature as editor HTML, after the usual "-- " line
 * (RFC 3676 4.3), or empty when it has none. The HTML signature is used
 * as is; a text signature is escaped and its line breaks kept.
 */
export function signatureHtml(identity: Identity | null): string {
	const html = identity?.htmlSignature?.trim()
	const text = identity?.textSignature?.trim()
	if (!html && !text) return ''
	const body = html || escapeHtml(text!).replace(/\n/g, '<br>')
	return `<p>-- <br>${body}</p>`
}

/** Swap one identity's signature for another's in the editor HTML. */
export function swapSignature(html: string, from: Identity | null, to: Identity | null): string {
	const old = signatureHtml(from)
	const next = signatureHtml(to)
	if (old && html.includes(old)) return html.replace(old, next)
	if (!next) return html
	// No signature yet: it goes before a quoted original, or at the end.
	const quote = html.search(/<p>On .*? wrote:<\/p><blockquote>|<p>---------- Forwarded message/)
	return quote === -1 ? html + next : html.slice(0, quote) + next + html.slice(quote)
}

/** The share-link block appended to the message for files sent as links. */
export function linksBlock(links: ComposeAttachment[]): { html: string, text: string } {
	if (links.length === 0) return { html: '', text: '' }
	// Plain blocks rather than a table: readers treat table layouts as a
	// designed newsletter, and a short list of links needs no layout.
	const items = links.map((a) => `<div style="margin:4px 0"><a href="${escapeHtml(a.link ?? '')}">${escapeHtml(a.name)}</a> (${fileSize(a.size)})</div>`).join('')
	return {
		html: `<div style="margin-top:16px">${items}</div>`,
		text: '\n\n' + links.map((a) => `${a.name} (${fileSize(a.size)}): ${a.link}`).join('\n'),
	}
}

/**
 * The Email object for Email/set create. Attachments that went out as
 * links appear in the body, not as parts.
 */
export function toEmailCreate(draft: Draft, identity: Identity, mailboxId: string, extraKeywords: Record<string, boolean> = {}): Record<string, unknown> {
	const attached = draft.attachments.filter((a) => a.mode === 'attach' && a.blobId)
	const linked = draft.attachments.filter((a) => a.mode === 'link' && a.link)
	const block = linksBlock(linked)
	const email: Record<string, unknown> = {
		mailboxIds: { [mailboxId]: true },
		keywords: { $seen: true, ...extraKeywords },
		from: [{ name: identity.name || null, email: identity.email }],
		to: draft.to,
		subject: draft.subject,
		bodyValues: {
			text: { value: draft.text + block.text },
			html: { value: `<!doctype html><html><body>${draft.html}${block.html}</body></html>` },
		},
		textBody: [{ partId: 'text', type: 'text/plain' }],
		htmlBody: [{ partId: 'html', type: 'text/html' }],
		attachments: attached.map((a) => ({ blobId: a.blobId, type: a.type || 'application/octet-stream', name: a.name, disposition: 'attachment' })),
	}
	if (draft.cc.length) email.cc = draft.cc
	if (draft.bcc.length) email.bcc = draft.bcc
	if (identity.replyTo?.length) email.replyTo = identity.replyTo
	if (draft.inReplyTo?.length) email.inReplyTo = draft.inReplyTo
	if (draft.references?.length) email.references = draft.references
	return email
}

export type ReplyKind = 'reply' | 'replyAll' | 'forward'

/** Prefill for reply, reply-all or forward. `self` excludes our own addresses. */
export function replyDraft(kind: ReplyKind, original: Email, bodyText: string, identity: Identity | null, self: string[]): Draft {
	const draft = emptyDraft(original.acct, identity)
	const mine = new Set(self.map((s) => s.toLowerCase()))
	const notMine = (a: EmailAddress) => !mine.has(a.email.toLowerCase())
	const subject = baseSubject(original.subject)
	const signature = signatureHtml(identity)
	if (kind === 'forward') {
		draft.subject = `Fwd: ${subject}`
		const header = [
			'---------- Forwarded message ----------',
			`From: ${(original.from ?? []).map(formatAddress).join(', ')}`,
			`Date: ${longDate(original.receivedAt)}`,
			`Subject: ${original.subject ?? ''}`,
			`To: ${(original.to ?? []).map(formatAddress).join(', ')}`,
		]
		draft.html = `<p></p>${signature}<p>${header.map(escapeHtml).join('<br>')}</p>${textToParagraphs(bodyText)}`
		draft.attachments = (original.attachments ?? [])
			.filter((p) => p.blobId && p.disposition !== 'inline')
			.map((p, i) => ({ key: `fwd-${i}`, name: p.name ?? 'attachment', type: p.type, size: p.size, blobId: p.blobId!, acct: original.acct, mode: 'attach', state: 'ready' }))
	} else {
		draft.subject = `Re: ${subject}`
		const replyTo = original.replyTo?.length ? original.replyTo : (original.from ?? [])
		draft.to = replyTo.filter(notMine)
		// Answering one's own sent message goes to its recipients, as in
		// other mail apps; only a note to oneself is answered to oneself.
		if (draft.to.length === 0) draft.to = (original.to ?? []).filter(notMine)
		if (draft.to.length === 0) draft.to = [...(original.to ?? [])]
		if (kind === 'replyAll') {
			const seen = new Set(draft.to.map((a) => a.email.toLowerCase()))
			const add = (list: EmailAddress[] | null | undefined, into: EmailAddress[]) => {
				for (const a of list ?? []) {
					const key = a.email.toLowerCase()
					if (!seen.has(key) && notMine(a)) { seen.add(key); into.push(a) }
				}
			}
			add(original.to, draft.to)
			add(original.cc, draft.cc)
		}
		const who = displayName(original.from?.[0])
		draft.html = `<p></p>${signature}<p>On ${escapeHtml(longDate(original.receivedAt))}, ${escapeHtml(who)} wrote:</p><blockquote>${textToParagraphs(bodyText)}</blockquote>`
		draft.inReplyTo = original.messageId ?? null
		draft.references = [...(original.references ?? []), ...(original.messageId ?? [])]
	}
	return draft
}

function textToParagraphs(text: string): string {
	return text.trim().split(/\n{2,}/).map((p) => `<p>${escapeHtml(p).replace(/\n/g, '<br>')}</p>`).join('')
}
