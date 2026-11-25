/**
 * Which compose window is open. Kept outside the Composer component so the
 * component's code can load lazily on first use.
 */
import { reactive, toRaw } from 'vue'
import type { Email } from '../jmap/types'
import { dismiss, showAction, showError, showSuccess } from '../util/toast'
import { emptyDraft, pickIdentity, replyDraft, signatureHtml, type Draft, type ReplyKind } from './compose'
import { account, connectedAccounts, errorText, refOf, splitRef, state } from './state'
import { viewAccount } from './store'
import * as nc from '../api/nextcloud'
import { cancelScheduled, identityFor, ownAddresses, send, type Answering, type SentInfo } from './outgoing'
import { whenText } from './when'
import { escapeHtml, prepareText } from './html'
import { parseMailto } from './mailto'

export const composer = reactive({
	open: false,
	draft: emptyDraft('', null) as Draft,
	/** The email being answered or forwarded, to flag it after sending. */
	answering: null as Answering | null,
	/** Bumped on every open so the editor remounts with the new content. */
	generation: 0,
})

function open(draft: Draft, answering: Answering | null) {
	composer.draft = draft
	composer.answering = answering
	composer.open = true
	composer.generation++
}

/** The account a new message comes from: the one in view, or the open conversation's, or the first. */
export function defaultAccount(): string {
	const inView = viewAccount()
	if (inView && account(inView)?.connected) return inView
	if (state.selectedThread) {
		const { acct } = splitRef(state.selectedThread)
		if (account(acct)?.connected) return acct
	}
	return connectedAccounts()[0]?.id ?? ''
}

export function compose(to: { name: string | null, email: string }[] = []) {
	const acct = defaultAccount()
	const a = account(acct)
	const identity = pickIdentity(a?.identities ?? [], null, a?.username ?? '')
	const draft = emptyDraft(acct, identity)
	draft.to = to
	const signature = signatureHtml(identity)
	if (signature) draft.html = `<p></p>${signature}`
	open(draft, null)
}

/**
 * Open the composer from a mailto: link: recipients, subject and body as
 * the link gives them, the body above the signature.
 */
export function composeFromMailto(link: string): boolean {
	const fields = parseMailto(link)
	if (!fields) return false
	compose(fields.to)
	const d = composer.draft
	d.cc = fields.cc
	d.bcc = fields.bcc
	d.subject = fields.subject
	if (fields.body) {
		const body = fields.body.split(/\n{2,}/).map((p) => `<p>${escapeHtml(p).replace(/\n/g, '<br>')}</p>`).join('')
		d.html = body + d.html.replace(/^<p><\/p>/, '')
	}
	composer.generation++
	return true
}

/** The text of a message for quoting: its plain part, or the HTML as text. */
export function bodyTextOf(email: Email): string {
	const textPart = email.textBody?.[0]?.partId
	const value = textPart ? email.bodyValues?.[textPart]?.value : undefined
	if (value) return value
	const htmlPart = email.htmlBody?.[0]?.partId
	const html = htmlPart ? email.bodyValues?.[htmlPart]?.value ?? '' : ''
	const doc = new DOMParser().parseFromString(html, 'text/html')
	return doc.body.innerText || doc.body.textContent || email.preview
}

export function replyTo(kind: ReplyKind, email: Email) {
	const a = account(email.acct)
	const identity = pickIdentity(a?.identities ?? [], email, a?.username ?? '')
	const draft = replyDraft(kind, email, bodyTextOf(email), identity, ownAddresses(email.acct))
	open(draft, { ref: refOf(email), kind: kind === 'forward' ? 'forward' : 'reply' })
}

/** Re-open a saved draft from a Drafts folder. */
export function editDraft(email: Email) {
	const draft = emptyDraft(email.acct, identityFor(email.acct, null))
	const fromAddress = email.from?.[0]?.email.toLowerCase()
	draft.identityId = account(email.acct)?.identities.find((i) => i.email.toLowerCase() === fromAddress)?.id ?? draft.identityId
	draft.to = email.to ?? []
	draft.cc = email.cc ?? []
	draft.bcc = email.bcc ?? []
	draft.subject = email.subject ?? ''
	const htmlPart = email.htmlBody?.[0]?.partId
	const html = htmlPart ? email.bodyValues?.[htmlPart]?.value : undefined
	draft.html = html
		? new DOMParser().parseFromString(html, 'text/html').body.innerHTML
		: prepareText(bodyTextOf(email)).html
	draft.attachments = (email.attachments ?? []).filter((p) => p.blobId).map((p, i) => ({
		key: `d-${i}`, name: p.name ?? 'attachment', type: p.type, size: p.size, blobId: p.blobId!, acct: email.acct, mode: 'attach', state: 'ready',
	}))
	draft.inReplyTo = email.inReplyTo ?? null
	draft.references = email.references ?? null
	draft.savedId = email.id
	draft.savedAccount = email.acct
	open(draft, null)
}

/** How long "Undo" is offered after Send. */
export const UNDO_MS = 5000
let pending = 0

/**
 * Send after a short pause in which the user can still take it back, as
 * mature mail apps do. The composer closes at once; Undo reopens it as it
 * was. The draft is already saved on the server, so closing the tab during
 * the pause leaves it in Drafts rather than losing it.
 */
export function sendWithUndo(draft: Draft, answering: Answering | null) {
	const copy = detach(draft)
	composer.open = false
	pending++
	let toastId = 0
	const timer = setTimeout(async () => {
		dismiss(toastId)
		try {
			const info = await send(copy, answering)
			showSuccess('Sent')
			await setReminder(copy, info)
		} catch (e) {
			showError(errorText(e))
			open(copy, answering)
		} finally {
			pending--
		}
	}, UNDO_MS)
	toastId = showAction('Sending', 'Undo', () => {
		clearTimeout(timer)
		pending--
		open(copy, answering)
	}, UNDO_MS)
}

/** A plain copy that later edits in a new compose window cannot touch. */
function detach(draft: Draft): Draft {
	return { ...toRaw(draft), attachments: toRaw(draft.attachments).map((a) => ({ ...toRaw(a) })) }
}

async function setReminder(draft: Draft, info: SentInfo) {
	if (!draft.remindAt) return
	try {
		await nc.addReminder(draft.account, info.emailId, new Date(draft.remindAt))
	} catch (e) {
		showError(`The reminder was not set: ${errorText(e)}`)
	}
}

/**
 * Send later: the mail server holds the message until the chosen time, so
 * it goes out with the browser closed. Undo (or Cancel in Scheduled) takes
 * it back to the composer.
 */
export async function sendLater(draft: Draft, answering: Answering | null, at: Date) {
	const copy = detach(draft)
	composer.open = false
	let info: SentInfo
	try {
		info = await send(copy, answering, at)
	} catch (e) {
		showError(errorText(e))
		open(copy, answering)
		return
	}
	try {
		await nc.addScheduled(copy.account, info.emailId, info.submissionId, at)
	} catch (e) {
		showError(`Scheduled, but it may stay in Scheduled after sending: ${errorText(e)}`)
	}
	await setReminder(copy, info)
	showAction(`Scheduled for ${whenText(at)}`, 'Undo', async () => {
		try {
			await cancelScheduled(copy.account, info.submissionId, info.emailId)
			copy.savedId = info.emailId
			copy.savedAccount = copy.account
			open(copy, answering)
		} catch (e) {
			showError(errorText(e))
		}
	}, 8000)
}

// Leaving the page while a message waits for its Undo pause would drop it
// back to Drafts; ask first.
window.addEventListener('beforeunload', (e) => {
	if (pending > 0) e.preventDefault()
})
