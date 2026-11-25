/**
 * Actions on whole conversations, shared by the list row buttons, the reader
 * toolbar and keyboard shortcuts. A conversation is named by its thread
 * reference, which carries its account.
 */
import { reactive } from 'vue'
import * as nc from '../api/nextcloud'
import { showAction } from '../util/toast'
import { emails, handleError, refOf, splitRef, state, threadRefOf } from './state'
import { currentRole, destroyThreads, ensureRoleMailbox, moveThreads, openThread, refreshAccount, setKeyword, threadEmails, viewMailboxFor } from './store'
import { whenText } from './when'

/** The conversation whose snooze time is being picked (toolbar or "b"). */
export const snoozing = reactive({ thread: null as string | null })

/** Folders a conversation can be snoozed from. */
export function canSnooze(role: string | null): boolean {
	return !['snoozed', 'scheduled', 'drafts', 'trash'].includes(role ?? '')
}

export function threadOfRow(ref: string): string | null {
	const e = emails.get(ref)
	return e ? threadRefOf(e) : null
}

export function isThreadUnread(threadRef: string): boolean {
	return threadEmails(threadRef).some((e) => !e.keywords.$seen)
}

export function isThreadFlagged(threadRef: string): boolean {
	return threadEmails(threadRef).some((e) => e.keywords.$flagged)
}

export async function archive(threadRef: string) {
	try {
		await moveThreads([threadRef], await ensureRoleMailbox(splitRef(threadRef).acct, 'archive', 'Archive'))
	} catch (e) {
		handleError(e, splitRef(threadRef).acct)
	}
}

/** Move to Trash, or delete for good when already in Trash. */
export function trash(threadRef: string) {
	const acct = splitRef(threadRef).acct
	if (currentRole() === 'trash') {
		void destroyThreads([threadRef])
		return
	}
	void ensureRoleMailbox(acct, 'trash', 'Trash').then((id) => moveThreads([threadRef], id), (e) => handleError(e, acct))
}

export function markJunk(threadRef: string) {
	const acct = splitRef(threadRef).acct
	void ensureRoleMailbox(acct, 'junk', 'Junk').then((id) => moveThreads([threadRef], id), (e) => handleError(e, acct))
}

export function toggleRead(threadRef: string) {
	const members = threadEmails(threadRef)
	const unread = members.some((e) => !e.keywords.$seen)
	void setKeyword(members.map(refOf), '$seen', unread)
}

export function markRead(threadRef: string) {
	const unread = threadEmails(threadRef).filter((e) => !e.keywords.$seen)
	if (unread.length) void setKeyword(unread.map(refOf), '$seen', true)
}

export function markUnread(threadRef: string) {
	const members = threadEmails(threadRef)
	// Like most mail apps: only the newest message becomes unread.
	const last = members[members.length - 1]
	if (last) void setKeyword([refOf(last)], '$seen', false)
}

export function toggleFlag(threadRef: string) {
	const members = threadEmails(threadRef)
	const flagged = members.some((e) => e.keywords.$flagged)
	// Flag the newest message; unflag every flagged one.
	const refs = flagged ? members.filter((e) => e.keywords.$flagged).map(refOf) : [members[members.length - 1]].filter(Boolean).map((e) => refOf(e!))
	void setKeyword(refs, '$flagged', !flagged)
}

/** Select the row `step` away from the open one (j/k). */
export function stepSelection(step: number) {
	const rows = state.list.map((ref) => threadOfRow(ref)).filter((t): t is string => !!t)
	if (rows.length === 0) return
	const i = state.selectedThread ? rows.indexOf(state.selectedThread) : -1
	const next = rows[Math.min(rows.length - 1, Math.max(0, i + step))]
	if (next) void openThread(next)
}

/** Position of the open conversation in the list, for the reader's "3 of 50". */
export function selectionPosition(): { index: number, count: number } | null {
	if (!state.selectedThread) return null
	const rows = state.list.map((ref) => threadOfRow(ref))
	const index = rows.indexOf(state.selectedThread)
	return index === -1 ? null : { index, count: rows.length }
}

/**
 * Snooze: the conversation leaves the folder for Snoozed until the time,
 * then the server brings it back to the Inbox, unread, on top. Only the
 * messages in the current folder move (a Sent copy stays in Sent).
 */
export async function snooze(threadRef: string, until: Date) {
	const acct = splitRef(threadRef).acct
	const from = viewMailboxFor(acct)
	const ids = threadEmails(threadRef).filter((e) => from === null || e.mailboxIds[from]).map((e) => e.id)
	try {
		const snoozedId = await ensureRoleMailbox(acct, 'snoozed', 'Snoozed')
		// The job first: if it cannot be registered nothing moves.
		const job = await nc.addSnooze(acct, ids, snoozedId, until)
		await moveThreads([threadRef], snoozedId)
		showAction(`Snoozed until ${whenText(until)}`, 'Undo', () => void unsnooze(acct, job.id, threadRef), 6000)
	} catch (e) {
		handleError(e, acct)
	}
}

/** Bring a snoozed conversation back now (the server does the move). */
export async function unsnooze(acct: string, jobId: number | null, threadRef: string) {
	try {
		if (jobId !== null) {
			await nc.runJob(jobId)
		} else {
			// No job (it was removed): move it back by hand.
			await moveThreads([threadRef], await ensureRoleMailbox(acct, 'inbox', 'Inbox'))
		}
		await refreshAccount(acct)
	} catch (e) {
		handleError(e, acct)
	}
}

/** The snooze job holding a message, if any. */
export async function snoozeOf(acct: string, emailId: string): Promise<nc.MailJob | null> {
	const jobs = await nc.mailJobs(acct)
	return jobs.find((j) => j.kind === 'snooze' && (j.data.emailIds as string[] | undefined)?.includes(emailId)) ?? null
}
