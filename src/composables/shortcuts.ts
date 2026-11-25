/**
 * Keyboard shortcuts, in the style most mail apps share. The list below is
 * also what the shortcuts dialog shows, so the two cannot drift apart.
 */
import { onBeforeUnmount, onMounted } from 'vue'
import { archive, canSnooze, markJunk, snoozing, markRead, markUnread, stepSelection, toggleFlag, trash } from '../mail/actions'
import { compose, composer, replyTo } from '../mail/composer'
import { state } from '../mail/state'
import { closeThread, currentRole, threadEmails } from '../mail/store'

export const SHORTCUTS: { keys: string[], label: string }[] = [
	{ keys: ['c'], label: 'New message' },
	{ keys: ['/'], label: 'Search' },
	{ keys: ['j'], label: 'Next conversation' },
	{ keys: ['k'], label: 'Previous conversation' },
	{ keys: ['r'], label: 'Reply' },
	{ keys: ['a'], label: 'Reply all' },
	{ keys: ['f'], label: 'Forward' },
	{ keys: ['e'], label: 'Archive' },
	{ keys: ['#'], label: 'Delete' },
	{ keys: ['!'], label: 'Junk' },
	{ keys: ['b'], label: 'Snooze' },
	{ keys: ['s'], label: 'Star' },
	{ keys: ['u'], label: 'Mark unread' },
	{ keys: ['Shift', 'i'], label: 'Mark read' },
	{ keys: ['Esc'], label: 'Close' },
	{ keys: ['Ctrl', 'Enter'], label: 'Send' },
	{ keys: ['?'], label: 'Shortcuts' },
]

function typing(target: EventTarget | null): boolean {
	const el = target as HTMLElement | null
	return !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))
}

export function useShortcuts(hooks: { help: () => void }) {
	const onKey = (e: KeyboardEvent) => {
		if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target) || composer.open) return
		// Dialogs handle their own keys.
		if (document.querySelector('.tg-dialog')) return
		const thread = state.selectedThread
		const latest = thread ? threadEmails(thread).at(-1) : undefined
		const actions: Record<string, () => void> = {
			c: () => compose(),
			'/': () => document.querySelector<HTMLInputElement>('.tg-search input')?.focus(),
			j: () => stepSelection(1),
			k: () => stepSelection(-1),
			ArrowDown: () => stepSelection(1),
			ArrowUp: () => stepSelection(-1),
			Escape: () => closeThread(),
			'?': () => hooks.help(),
			...(thread ? {
				e: () => archive(thread),
				'#': () => trash(thread),
				Delete: () => trash(thread),
				'!': () => markJunk(thread),
				s: () => toggleFlag(thread),
				u: () => markUnread(thread),
				I: () => markRead(thread),
				b: () => { if (canSnooze(currentRole())) snoozing.thread = thread },
			} : {}),
			...(latest ? {
				r: () => replyTo('reply', latest),
				a: () => replyTo('replyAll', latest),
				f: () => replyTo('forward', latest),
			} : {}),
		}
		const action = actions[e.key]
		if (action) {
			e.preventDefault()
			action()
		}
	}
	onMounted(() => window.addEventListener('keydown', onKey))
	onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
}
