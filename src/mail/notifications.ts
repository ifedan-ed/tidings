/**
 * Desktop notifications for new mail.
 *
 * - Off until the browser grants permission. The app never asks on page
 *   load: it offers a "Turn on" bar the first time new mail arrives while
 *   the page is open (the moment the feature is useful), and the switch in
 *   Settings asks too. Both are user clicks, which browsers require.
 * - The switch is per browser (stored locally), because the permission is
 *   per browser as well.
 * - One notification per message; when more than a few arrive together
 *   they become one. Each carries the message reference as its tag, so a
 *   second open tab replaces the notification instead of doubling it.
 * - Clicking a notification brings the tab forward and opens the message.
 */
import { reactive } from 'vue'
import type { Email } from '../jmap/types'
import { displayName } from './address'
import { shouldNotify, planNotifications } from './notify'
import { account, connectedAccounts, refOf, threadRefOf } from './state'
import { openMailbox, openThread, openUnified, roleMailbox, viewMailboxFor } from './store'

const KEY_ON = 'tidings:notifications'
const KEY_ASKED = 'tidings:notifications-asked'

const supported = typeof window !== 'undefined' && 'Notification' in window

function read(key: string): string | null {
	try { return localStorage.getItem(key) } catch { return null }
}
function write(key: string, value: string) {
	try { localStorage.setItem(key, value) } catch { /* private mode */ }
}

export const notifications = reactive({
	supported,
	permission: (supported ? Notification.permission : 'denied') as NotificationPermission,
	/** The user's switch in Settings (on unless turned off). */
	enabled: read(KEY_ON) !== 'off',
	/** The "Turn on" bar above the list. */
	offer: false,
})

/** Whether notifications will actually be shown. */
export function active(): boolean {
	return notifications.supported && notifications.enabled && notifications.permission === 'granted'
}

/** Ask the browser (must run from a click). */
export async function askPermission(): Promise<void> {
	if (!notifications.supported) return
	write(KEY_ASKED, '1')
	notifications.offer = false
	try {
		notifications.permission = await Notification.requestPermission()
	} catch {
		notifications.permission = Notification.permission
	}
}

export async function setEnabled(on: boolean) {
	notifications.enabled = on
	write(KEY_ON, on ? 'on' : 'off')
	if (on && notifications.permission === 'default') await askPermission()
	if (!on) notifications.offer = false
}

export function dismissOffer() {
	write(KEY_ASKED, '1')
	notifications.offer = false
}

/** The mailbox on screen for this account, when the tab is in front. */
function inView(acct: string): string | null {
	if (document.visibilityState !== 'visible' || !document.hasFocus()) return null
	return viewMailboxFor(acct)
}

/** Called with the mail that just arrived in an account (from Email/changes). */
export function notifyArrivals(acct: string, created: Email[]) {
	const a = account(acct)
	if (!a || created.length === 0 || !notifications.supported || !notifications.enabled) return
	const own = new Set([a.username, ...a.identities.map((i) => i.email)].map((s) => s.toLowerCase()))
	const quiet = new Set(['junk', 'trash', 'sent', 'drafts'].map((r) => roleMailbox(acct, r)?.id).filter((x): x is string => !!x))
	const fresh = created.filter((e) => shouldNotify(e, { own, quiet, inView: inView(acct) }))
	if (fresh.length === 0) return
	if (notifications.permission === 'default') {
		// The moment to offer it: new mail just came in.
		if (read(KEY_ASKED) !== '1') notifications.offer = true
		return
	}
	if (!active()) return
	const plan = planNotifications(fresh)
	if (!plan) return
	if (plan.kind === 'each') {
		for (const e of plan.emails) {
			const n = new Notification(displayName(e.from?.[0]) || 'New message', {
				body: [e.subject || '(no subject)', e.preview].filter(Boolean).join('\n').slice(0, 240),
				tag: `tidings:${refOf(e)}`,
			})
			n.onclick = () => {
				window.focus()
				void openThread(threadRefOf(e))
				n.close()
			}
		}
	} else {
		const senders = [...new Set(plan.emails.map((e) => displayName(e.from?.[0])))].slice(0, 4)
		const n = new Notification(`${plan.emails.length} new messages`, {
			body: senders.join(', '),
			tag: `tidings:group:${acct}`,
		})
		n.onclick = () => {
			window.focus()
			const inbox = roleMailbox(acct, 'inbox')
			if (connectedAccounts().length > 1) void openUnified('inbox')
			else if (inbox) void openMailbox(acct, inbox.id)
			n.close()
		}
	}
}
