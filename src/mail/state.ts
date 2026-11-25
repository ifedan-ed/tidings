/**
 * The page's mail state, shared by every module and component.
 *
 * Several accounts live side by side. JMAP ids are only unique within one
 * account, so everything cached is keyed by a reference that names the
 * account too: `<account>:<email id>` for emails, `<account>:<thread id>`
 * for threads. Emails are kept once in a cache and lists hold references
 * only, so a flag change shows everywhere at once.
 *
 * Per-account objects that must not be reactive (the JMAP client, the live
 * update handle) are kept in `runtimes`, outside Vue's reach.
 */
import { reactive, shallowReactive } from 'vue'
import type { Email, Identity, Mailbox } from '../jmap/types'
import type { JmapClient } from '../jmap/client'
import type { LiveHandle, LiveMode } from '../jmap/push'
import type { AuthKind } from '../api/nextcloud'
import { NotConnectedError } from '../jmap/errors'
import { hueOf } from './address'
import * as nc from '../api/nextcloud'

/** One connected (or formerly connected) mailbox. */
export interface MailAccount {
	id: string
	server: string
	auth: AuthKind
	username: string
	connected: boolean
	/** Why it is not working; empty when it is. */
	error: string
	/** The sign-in is gone; the user has to sign in again. */
	needsSignIn: boolean
	/** Colour of the account in the unified inbox and the sidebar. */
	hue: number
	mailboxes: Mailbox[]
	identities: Identity[]
	/** How new mail reaches the page: push, polling, or not yet connected. */
	live: LiveMode | 'off'
}

export type View =
	| { kind: 'mailbox', account: string, mailboxId: string }
	/** One role (inbox, sent, drafts, archive, junk, trash) across every account. */
	| { kind: 'unified', role: string }
	/** A search; with `similar`, mail like that message (its reference) instead of a typed query. */
	| { kind: 'search', query: string, scope: string | 'all', similar?: string, label?: string }

export interface SearchInfo {
	/** References found by meaning only (for the small marker on rows). */
	meaning: Set<string>
	/** Set when search by meaning failed; shown above the results. */
	meaningError: string | null
	meaningUsed: boolean
}

export const state = reactive({
	booted: false,
	configured: false,
	/** The admin's mail server, offered first when adding an account. */
	mainServer: '',
	/** A sign-in error passed back to the page. */
	error: '',
	accounts: [] as MailAccount[],
	view: null as View | null,
	/** One email reference per conversation row. */
	list: [] as string[],
	total: null as number | null,
	listLoading: false,
	listError: '',
	/** The open conversation, as a thread reference. */
	selectedThread: null as string | null,
	threadLoading: false,
	search: { meaning: new Set<string>(), meaningError: null, meaningUsed: false } as SearchInfo,
	/** Rows that arrived while the page was open, highlighted for a moment. */
	fresh: new Set<string>(),
	semanticEnabled: false,
	semanticAvailable: false,
	linkThresholdBytes: 10 * 1024 * 1024,
	contactsAvailable: true,
})

/** Email cache by reference. Entries are replaced, never mutated. */
export const emails = shallowReactive(new Map<string, Email>())
/** Thread reference -> email references, oldest first. */
export const threads = shallowReactive(new Map<string, string[]>())

export interface Runtime {
	client: JmapClient
	live: LiveHandle | null
	/** Email state the cache is at, for Email/changes. */
	emailState: string | null
}
export const runtimes = new Map<string, Runtime>()

export const refOf = (e: { acct: string, id: string }) => `${e.acct}:${e.id}`
export const threadRefOf = (e: { acct: string, threadId: string }) => `${e.acct}:${e.threadId}`
/** The account and the bare JMAP id of a reference. */
export function splitRef(ref: string): { acct: string, id: string } {
	const i = ref.indexOf(':')
	return { acct: ref.slice(0, i), id: ref.slice(i + 1) }
}

export function account(id: string): MailAccount | undefined {
	return state.accounts.find((a) => a.id === id)
}

export function connectedAccounts(): MailAccount[] {
	return state.accounts.filter((a) => a.connected)
}

/** The JMAP client of an account; throws if it is not connected. */
export function client(acct: string): JmapClient {
	const rt = runtimes.get(acct)
	if (!rt) throw new NotConnectedError('This account is not connected.')
	return rt.client
}

export function newAccount(info: nc.AccountInfo): MailAccount {
	return {
		id: info.id, server: info.server, auth: info.auth, username: info.username,
		connected: false, error: info.error, needsSignIn: !!info.needsSignIn,
		hue: hueOf(info.username || info.id), mailboxes: [], identities: [], live: 'off',
	}
}

const storageKey = (acct: string, suffix: string) => `tidings:${account(acct)?.username ?? acct}:${suffix}`

/** Small per-browser conveniences; storage may be unavailable. */
export function remember(acct: string, key: string, value: string) {
	try { localStorage.setItem(storageKey(acct, key), value) } catch { /* private mode */ }
}
export function recall(acct: string, key: string): string | null {
	try { return localStorage.getItem(storageKey(acct, key)) } catch { return null }
}

export function errorText(e: unknown): string {
	return e instanceof Error ? e.message : nc.messageOf(e)
}

let toast: ((message: string) => void) | null = null
export function onError(fn: (message: string) => void) { toast = fn }

/**
 * A lost sign-in marks that account (it shows "sign in again"; the other
 * accounts keep working); other errors are shown as a toast.
 */
export function handleError(e: unknown, acct: string | null = null, quiet = false) {
	if (e instanceof NotConnectedError || nc.codeOf(e) === 'not_connected') {
		const a = acct ? account(acct) : undefined
		if (a) {
			runtimes.get(a.id)?.live?.stop()
			runtimes.delete(a.id)
			a.connected = false
			a.needsSignIn = true
			a.live = 'off'
			a.error = errorText(e)
		}
		if (!quiet) toast?.(a ? `${a.username}: ${errorText(e)}` : errorText(e))
		return
	}
	if (!quiet) toast?.(errorText(e))
}
