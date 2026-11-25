/**
 * Drafts and sending, for whichever account a message is sent from.
 *
 * A draft lives in the From account's Drafts folder and is replaced on
 * each save (JMAP emails are immutable). Sending creates the message,
 * submits it and moves it to Sent in one request.
 */
import * as nc from '../api/nextcloud'
import type { Identity, Invocation } from '../jmap/types'
import { toEmailCreate, type Draft } from './compose'
import { account, client, connectedAccounts, splitRef } from './state'
import { ensureRoleMailbox, forgetDraft, roleMailbox, setKeyword, setOrThrow } from './store'

/** Every identity of every connected account, for the From menu. */
export function allIdentities(): { acct: string, identity: Identity }[] {
	return connectedAccounts().flatMap((a) => a.identities.map((identity) => ({ acct: a.id, identity })))
}

export function identityFor(acct: string, id: string | null): Identity | null {
	const list = account(acct)?.identities ?? []
	return list.find((i) => i.id === id) ?? list[0] ?? null
}

/** The account's own addresses, to leave out of reply-all. */
export function ownAddresses(acct: string): string[] {
	const a = account(acct)
	return a ? [...a.identities.map((i) => i.email), a.username] : []
}

export async function upload(acct: string, file: Blob, type: string) {
	return client(acct).upload(file, type)
}

/**
 * Blobs belong to one account. When a forward or a draft moves to another
 * From account, its attachments are copied over: downloaded from the old
 * account and uploaded to the new one, in the browser.
 */
async function bringAttachments(draft: Draft) {
	for (const a of draft.attachments) {
		if (a.mode !== 'attach' || !a.blobId || !a.acct || a.acct === draft.account) continue
		const source = client(a.acct)
		const url = await source.blobObjectUrl(a.blobId, a.name, a.type)
		const data = await (await fetch(url)).blob()
		const uploaded = await upload(draft.account, data, a.type)
		a.blobId = uploaded.blobId
		a.acct = draft.account
	}
}

/** Save or replace the server copy of a draft; returns where it now lives. */
export async function saveDraft(draft: Draft): Promise<{ id: string, acct: string }> {
	const identity = identityFor(draft.account, draft.identityId)
	const drafts = roleMailbox(draft.account, 'drafts')
	if (!identity || !drafts) throw new Error('No identity or Drafts folder to save to.')
	await bringAttachments(draft)
	const sameAccount = draft.savedId && draft.savedAccount === draft.account
	const r = await setOrThrow(draft.account, {
		create: { d: toEmailCreate(draft, identity, drafts.id, { $draft: true }) },
		...(sameAccount ? { destroy: [draft.savedId] } : {}),
	})
	if (draft.savedId && draft.savedAccount && !sameAccount) {
		// The From account changed: the old copy goes from the old account.
		await setOrThrow(draft.savedAccount, { destroy: [draft.savedId] }).catch(() => undefined)
	}
	return { id: r.s.args.created.d.id as string, acct: draft.account }
}

export async function discardDraft(draft: Draft) {
	if (draft.savedId && draft.savedAccount) {
		await setOrThrow(draft.savedAccount, { destroy: [draft.savedId] })
		forgetDraft(draft.savedAccount, draft.savedId)
	}
}

/** What the sent message answers, to flag the original. */
export interface Answering { ref: string, kind: 'reply' | 'forward' }

/**
 * How far ahead this account's server can hold a message (FUTURERELEASE,
 * RFC 4865), in seconds; 0 when it cannot.
 */
export function maxSendDelay(acct: string): number {
	try {
		const c = client(acct)
		const caps = (c.session.accounts[c.accountId] as unknown as { accountCapabilities?: Record<string, Record<string, unknown>> }).accountCapabilities ?? {}
		const sub = caps['urn:ietf:params:jmap:submission'] as { maxDelayedSend?: number, submissionExtensions?: Record<string, unknown> } | undefined
		return sub?.submissionExtensions && 'FUTURERELEASE' in sub.submissionExtensions ? Number(sub.maxDelayedSend ?? 0) : 0
	} catch {
		return 0
	}
}

/** Every recipient once, for the SMTP envelope of a held message. */
export function envelopeRecipients(draft: Pick<Draft, 'to' | 'cc' | 'bcc'>): { email: string }[] {
	const seen = new Set<string>()
	return [...draft.to, ...draft.cc, ...draft.bcc].filter((a) => {
		const key = a.email.toLowerCase()
		if (seen.has(key)) return false
		seen.add(key)
		return true
	}).map((a) => ({ email: a.email }))
}

export interface SentInfo { emailId: string, submissionId: string }

/**
 * Send in one request: create the message in Drafts, submit it, and on
 * success move it to Sent and clear the draft flag (RFC 8621 7.5).
 *
 * With sendAt the mail server holds the message until then (HOLDUNTIL), so
 * it goes out with every browser closed; meanwhile it waits in Scheduled,
 * and the Nextcloud side files it under Sent once it went.
 */
export async function send(draft: Draft, answering: Answering | null, sendAt: Date | null = null): Promise<SentInfo> {
	const acct = draft.account
	const identity = identityFor(acct, draft.identityId)
	const drafts = roleMailbox(acct, 'drafts')
	const sent = roleMailbox(acct, 'sent')
	if (!identity) throw new Error('This mailbox has no sending identity.')
	if (!drafts || !sent) throw new Error('This mailbox has no Drafts or Sent folder.')
	if (draft.to.length + draft.cc.length + draft.bcc.length === 0) throw new Error('Add a recipient.')
	await bringAttachments(draft)
	const target = sendAt ? await ensureRoleMailbox(acct, 'scheduled', 'Scheduled') : sent.id
	const c = client(acct)
	const accountId = c.accountId
	const sameAccount = draft.savedId && draft.savedAccount === acct
	const submission: Record<string, unknown> = { identityId: identity.id, emailId: '#draft' }
	if (sendAt) {
		submission.envelope = {
			mailFrom: { email: identity.email, parameters: { HOLDUNTIL: sendAt.toISOString().replace(/\.\d{3}Z$/, 'Z') } },
			rcptTo: envelopeRecipients(draft),
		}
	}
	const calls: Invocation[] = [
		['Email/set', {
			accountId,
			create: { draft: toEmailCreate(draft, identity, drafts.id, { $draft: true }) },
			...(sameAccount ? { destroy: [draft.savedId] } : {}),
		}, 'e'],
		['EmailSubmission/set', {
			accountId,
			create: { sub: submission },
			onSuccessUpdateEmail: { '#sub': { [`mailboxIds/${drafts.id}`]: null, [`mailboxIds/${target}`]: true, 'keywords/$draft': null } },
		}, 's'],
	]
	const r = await c.request(calls)
	const notCreated = r.e.args.notCreated?.draft ?? r.s.args.notCreated?.sub
	if (notCreated) throw new Error(notCreated.description || notCreated.type || 'The mail server did not accept the message.')
	const info: SentInfo = { emailId: r.e.args.created.draft.id as string, submissionId: r.s.args.created.sub.id as string }
	if (draft.savedId && draft.savedAccount && !sameAccount) {
		await setOrThrow(draft.savedAccount, { destroy: [draft.savedId] }).catch(() => undefined)
	}
	if (draft.savedId && draft.savedAccount) forgetDraft(draft.savedAccount, draft.savedId)
	if (answering && account(splitRef(answering.ref).acct)?.connected) {
		void setKeyword([answering.ref], answering.kind === 'forward' ? '$forwarded' : '$answered', true)
	}
	return info
}

/**
 * Take back a scheduled message before it goes: cancel the hold and put
 * the message back in Drafts.
 */
export async function cancelScheduled(acct: string, submissionId: string, emailId: string) {
	const c = client(acct)
	const drafts = roleMailbox(acct, 'drafts')
	const scheduled = roleMailbox(acct, 'scheduled')
	if (!drafts) throw new Error('This mailbox has no Drafts folder.')
	const r = await c.request([
		['EmailSubmission/set', { accountId: c.accountId, update: { [submissionId]: { undoStatus: 'canceled' } } }, 'u'],
	])
	const refused = r.u.args.notUpdated?.[submissionId]
	if (refused) throw new Error(refused.description || 'It has already been sent.')
	await setOrThrow(acct, { update: { [emailId]: { ...(scheduled ? { [`mailboxIds/${scheduled.id}`]: null } : {}), [`mailboxIds/${drafts.id}`]: true, 'keywords/$draft': true } } })
	// The filing job has nothing left to do.
	const jobs = await nc.mailJobs(acct).catch(() => [])
	for (const j of jobs) if (j.kind === 'scheduled' && j.data.submissionId === submissionId) await nc.removeJob(j.id).catch(() => undefined)
}

/** The pending hold of a message in Scheduled, if any. */
export async function pendingSubmission(acct: string, emailId: string): Promise<{ id: string, sendAt: string } | null> {
	const c = client(acct)
	const r = await c.request([
		['EmailSubmission/query', { accountId: c.accountId, filter: { emailIds: [emailId], undoStatus: 'pending' } }, 'q'],
		['EmailSubmission/get', { accountId: c.accountId, '#ids': { resultOf: 'q', name: 'EmailSubmission/query', path: '/ids' }, properties: ['sendAt', 'undoStatus'] }, 'g'],
	])
	const sub = r.g.args.list?.[0]
	return sub ? { id: sub.id as string, sendAt: sub.sendAt as string } : null
}
