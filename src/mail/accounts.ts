/**
 * Starting the page and keeping every account live.
 *
 * Each connected account gets its own JMAP client and its own live update
 * stream (push, with polling only as a fallback, see jmap/push.ts). One
 * account failing (expired sign-in, server down) never stops the others.
 */
import { startIndexStatus } from '../search/indexStatus'
import { JmapClient } from '../jmap/client'
import { startLive, type StateChange } from '../jmap/push'
import type { Identity, Mailbox, Session } from '../jmap/types'
import * as nc from '../api/nextcloud'
import {
	account, connectedAccounts, handleError, newAccount, runtimes, state, type MailAccount, type View,
} from './state'
import { withLocalRoles } from './mailboxes'
import { dropAccountRows, onArrivals, openEmail, openHome, openMailbox, refreshAccount, roleMailbox, showPreloaded, useFirstScreen } from './store'
import { notifyArrivals } from './notifications'
import { composeFromMailto } from './composer'

/** The page's initial state, as PageController.php provides it. */
export interface Boot {
	configured: boolean
	mainServer: string
	error: string
	semanticAvailable: boolean
	semanticEnabled: boolean
	contactsAvailable: boolean
	linkThresholdBytes: number
	accounts: nc.AccountInfo[]
	/** "all", an account id, or empty: the view that was open last. */
	view: string
	/** Inboxes the server loaded while rendering the page, by account. */
	firstScreens: Record<string, FirstScreen>
}

/** JMAP responses (arguments by call id) as FirstScreenService.php returns them. */
export interface FirstScreen {
	inboxId: string
	m: Record<string, any>
	q: Record<string, any>
	t: Record<string, any>
	e: Record<string, any>
}

/** Several state changes arrive together for one new mail; one refresh. */
const DEBOUNCE_MS = 250
const timers = new Map<string, ReturnType<typeof setTimeout>>()

export async function boot(initial: Boot): Promise<void> {
	state.configured = initial.configured
	state.mainServer = initial.mainServer
	state.error = initial.error
	state.semanticAvailable = initial.semanticAvailable
	state.semanticEnabled = initial.semanticEnabled
	state.contactsAvailable = initial.contactsAvailable
	state.linkThresholdBytes = initial.linkThresholdBytes
	state.accounts = initial.accounts.map(newAccount)
	// A mailto: link handed over by the browser (Tidings as the default
	// mail handler), opened once the accounts are ready.
	const mailto = new URLSearchParams(location.search).get('mailto')
	// A result of Nextcloud's search bar: ?open=<account>:<email id>.
	const openRef = new URLSearchParams(location.search).get('open')
	// The sign-in redirect leaves ?account= or ?connectError= behind.
	if (location.search) history.replaceState(history.state, '', location.pathname + location.hash)
	onArrivals(notifyArrivals)
	startIndexStatus()

	for (const info of initial.accounts) {
		if (info.connected && info.session) startClient(info)
	}
	const live = connectedAccounts()
	const firstScreens = initial.firstScreens ?? {}
	for (const a of live) {
		const first = firstScreens[a.id]
		if (first) {
			a.mailboxes = withLocalRoles(first.m.list as Mailbox[])
			useFirstScreen(a.id, first)
		}
	}

	// Draw at once when the page brought what the opening view needs.
	const wanted: View | null = pickView(initial.view)
	const preloaded = wanted && (wanted.kind === 'unified' && wanted.role === 'inbox'
		? live.every((a) => firstScreens[a.id])
		: wanted.kind === 'mailbox' && !!firstScreens[wanted.account])
	if (wanted && preloaded) {
		showPreloaded(wanted)
		state.booted = true
	}

	// Folders and identities of every account; then the opening view if
	// it was not preloaded.
	await Promise.all(live.map((a) => loadAccount(a, !firstScreens[a.id])))
	if (!preloaded) {
		await openHome(initial.view === 'all' ? null : initial.view || null)
		state.booted = true
	}
	for (const a of connectedAccounts()) follow(a)
	if (mailto && connectedAccounts().length) composeFromMailto(mailto)
	if (openRef && account(openRef.split(':')[0])?.connected) void openEmail(openRef)
	document.addEventListener('visibilitychange', () => { if (!document.hidden) nudgeAll() })
	window.addEventListener('online', nudgeAll)
}

function pickView(view: string): View | null {
	const live = connectedAccounts()
	if (live.length === 0) return null
	if (view === 'all' && live.length > 1) return { kind: 'unified', role: 'inbox' }
	const a = live.find((x) => x.id === view) ?? (live.length > 1 ? null : live[0])
	if (!a) return { kind: 'unified', role: 'inbox' }
	const inbox = roleMailbox(a.id, 'inbox')
	return inbox ? { kind: 'mailbox', account: a.id, mailboxId: inbox.id } : null
}

function startClient(info: nc.AccountInfo) {
	const a = account(info.id)
	if (!a || !info.session) return
	const proxied = info.auth !== 'oauth'
	const client = new JmapClient(
		{ accessToken: info.token?.accessToken ?? '', expiresAt: info.token?.expiresAt ?? Number.MAX_SAFE_INTEGER, session: info.session as Session },
		async () => {
			const fresh = await nc.fetchAccount(info.id)
			if (!fresh.session) throw new Error(fresh.error || 'Not connected.')
			return { accessToken: fresh.token?.accessToken ?? '', expiresAt: fresh.token?.expiresAt ?? Number.MAX_SAFE_INTEGER, session: fresh.session }
		},
		undefined,
		proxied ? 'proxied' : 'direct',
	)
	runtimes.set(info.id, { client, live: null, emailState: null })
	a.connected = true
	a.needsSignIn = false
	a.error = ''
	a.username = info.session.username || a.username
}

/** Folders (unless preloaded) and sending identities, in one request. */
async function loadAccount(a: MailAccount, withMailboxes: boolean) {
	const rt = runtimes.get(a.id)
	if (!rt) return
	try {
		const accountId = rt.client.accountId
		const calls: [string, Record<string, unknown>, string][] = [['Identity/get', { accountId }, 'i']]
		if (withMailboxes) calls.unshift(['Mailbox/get', { accountId }, 'm'])
		const r = await rt.client.request(calls, ['i'])
		if (r.m) a.mailboxes = withLocalRoles(r.m.args.list as Mailbox[])
		if (r.i && r.i.name !== 'error') a.identities = r.i.args.list as Identity[]
	} catch (e) {
		handleError(e, a.id, true)
		if (!a.needsSignIn) a.error = e instanceof Error ? e.message : String(e)
	}
}

/** Start the account's live updates. */
function follow(a: MailAccount) {
	const rt = runtimes.get(a.id)
	if (!rt || rt.live) return
	rt.live = startLive(rt.client, ['Email', 'Mailbox', 'Thread'], (changed) => onChange(a.id, changed), {
		onMode: (mode) => { a.live = mode },
	})
}

function onChange(acct: string, changed: StateChange | null) {
	const rt = runtimes.get(acct)
	if (!rt) return
	// A push event names the JMAP accounts that changed; another of the
	// session's accounts (a shared mailbox) is not shown here.
	if (changed && !changed[rt.client.accountId]) return
	const pending = timers.get(acct)
	if (pending) clearTimeout(pending)
	timers.set(acct, setTimeout(() => {
		timers.delete(acct)
		void refreshAccount(acct)
	}, DEBOUNCE_MS))
}

function nudgeAll() {
	for (const rt of runtimes.values()) rt.live?.nudge()
}

/** Add an account that was just created with a password or token. */
export async function adoptAccount(info: nc.AccountInfo) {
	const existing = account(info.id)
	if (existing) {
		runtimes.get(info.id)?.live?.stop()
		runtimes.delete(info.id)
		Object.assign(existing, newAccount(info))
	} else {
		state.accounts = [...state.accounts, newAccount(info)]
	}
	if (!info.connected || !info.session) return
	startClient(info)
	const a = account(info.id)!
	await loadAccount(a, true)
	follow(a)
	const inbox = roleMailbox(a.id, 'inbox')
	if (inbox) await openMailbox(a.id, inbox.id)
}

/** Remove an account: revoke and forget it on the server, then here. */
export async function removeAccount(id: string) {
	await nc.removeAccount(id)
	runtimes.get(id)?.live?.stop()
	runtimes.delete(id)
	state.accounts = state.accounts.filter((a) => a.id !== id)
	const view = state.view
	const wasHere = view && ((view.kind === 'mailbox' && view.account === id) || (view.kind === 'search' && view.scope === id))
	dropAccountRows(id)
	if (wasHere || view?.kind === 'unified') await openHome()
}

/** Unread mail in every inbox, for the page title. */
export function inboxUnread(): number {
	let n = 0
	for (const a of connectedAccounts()) n += roleMailbox(a.id, 'inbox')?.unreadEmails ?? 0
	return n
}

export function teardown() {
	for (const rt of runtimes.values()) rt.live?.stop()
}
