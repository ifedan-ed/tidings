/**
 * Small toast notices. The app has its own instead of @nextcloud/dialogs'
 * toasts because importing those pulls a large icon set into the first
 * screen's bundle. A toast can carry one action (Undo).
 */
import { reactive } from 'vue'

export interface Toast {
	id: number
	kind: 'error' | 'success' | 'info'
	text: string
	action?: { label: string, run: () => void }
}

export const toasts = reactive<Toast[]>([])
let next = 0

function push(kind: Toast['kind'], text: string, ms: number, action?: Toast['action']): number {
	const id = ++next
	toasts.push({ id, kind, text, action })
	setTimeout(() => dismiss(id), ms)
	return id
}

export function dismiss(id: number) {
	const i = toasts.findIndex((t) => t.id === id)
	if (i !== -1) toasts.splice(i, 1)
}

export const showError = (text: string) => push('error', text, 7000)
export const showSuccess = (text: string) => push('success', text, 2500)
/** A notice with one action, e.g. "Sending" with Undo. Returns its id. */
export const showAction = (text: string, label: string, run: () => void, ms: number) => push('info', text, ms, { label, run })
