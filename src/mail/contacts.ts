/**
 * Which senders are already in the user's Nextcloud Contacts, looked up in
 * batches and remembered for the page's lifetime.
 */
import { reactive } from 'vue'
import * as nc from '../api/nextcloud'

export const known = reactive(new Map<string, boolean>())
const pending = new Set<string>()

export async function checkKnown(addresses: string[]) {
	const ask = [...new Set(addresses.map((a) => a.toLowerCase()))].filter((a) => !known.has(a) && !pending.has(a))
	if (ask.length === 0) return
	ask.forEach((a) => pending.add(a))
	try {
		const result = await nc.lookupContacts(ask)
		for (const a of ask) known.set(a, !!result[a])
	} catch {
		// Without an answer the "save contact" button just stays hidden.
	} finally {
		ask.forEach((a) => pending.delete(a))
	}
}

export async function saveContact(name: string, email: string) {
	await nc.createContact(name, email)
	known.set(email.toLowerCase(), true)
}
