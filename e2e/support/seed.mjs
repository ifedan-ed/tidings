/**
 * Fill a test mailbox over JMAP. Usage:
 *   JMAP_URL=https://mail.example.com JMAP_USER=... JMAP_PASS=... node e2e/support/seed.mjs [--wipe] [--filler N]
 * Stores mail with Email/set (no SMTP, nothing leaves the server).
 */
import { topics, filler } from './corpus.mjs'

const base = process.env.JMAP_URL
const args = process.argv.slice(2)
const fillerCount = args.includes('--filler') ? Number(args[args.indexOf('--filler') + 1]) : 0
const basic = (user, pass) => 'Basic ' + Buffer.from(`${user}:${pass}`).toString('base64')

async function call(session, calls, auth, extra = []) {
	const r = await fetch(session.apiUrl, {
		method: 'POST',
		headers: { Authorization: auth, 'Content-Type': 'application/json' },
		body: JSON.stringify({ using: ['urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail', ...extra], methodCalls: calls }),
	})
	if (!r.ok) throw new Error(`HTTP ${r.status}`)
	return (await r.json()).methodResponses
}

/**
 * Seed one mailbox. `mail` replaces the default corpus (topics and
 * filler), for mailboxes that need their own distinct mail.
 */
export async function seed({ wipe = false, fillerN = 0, user = process.env.JMAP_USER, pass = process.env.JMAP_PASS, mail = null } = {}) {
	const auth = basic(user, pass)
	const session = await (await fetch(`${base}/.well-known/jmap`, { headers: { Authorization: auth } })).json()
	const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
	const [[, mb]] = await call(session, [['Mailbox/get', { accountId }, 'm']], auth)
	const inbox = mb.list.find((m) => m.role === 'inbox')
	if (wipe) {
		const [[, q]] = await call(session, [['Email/query', { accountId, limit: 5000 }, 'q']], auth)
		if (q.ids.length) await call(session, [['Email/set', { accountId, destroy: q.ids }, 'd']], auth)
	}
	const all = mail ?? [...topics, ...filler(fillerN)]
	const now = Date.now()
	const create = {}
	all.forEach((t, i) => {
		// Spread over the last weeks; topics newest, filler older.
		const at = new Date(now - (i * 7 + (t.filler ? 2000 : 0)) * 3600_000 / 4).toISOString().replace(/\.\d+Z$/, 'Z')
		const textValue = `${t.body}\n\n-- \n${t.from[0]}`
		const email = {
			mailboxIds: { [inbox.id]: true },
			keywords: i % 3 === 0 ? {} : { $seen: true },
			from: [{ name: t.from[0], email: t.from[1] }],
			to: [{ name: null, email: user }],
			subject: t.subject,
			receivedAt: at,
			sentAt: at,
			bodyValues: { t: { value: textValue } },
			textBody: [{ partId: 't', type: 'text/plain' }],
		}
		if (t.html) {
			email.bodyValues.h = { value: `<table width="600" style="background:#fff8f0;font-family:Georgia,serif" cellpadding="24"><tr><td><img src="https://images.example.com/header.png" width="552" alt="Kitchen Notes"><h1 style="color:#b3541e">${t.subject}</h1><p>${t.body}</p><p style="color:#888">You receive this because you subscribed.</p></td></tr></table>` }
			email.htmlBody = [{ partId: 'h', type: 'text/html' }]
		}
		create[`c${i}`] = email
	})
	// Email/set takes at most maxObjectsInSet per call; 200 is well below it.
	const entries = Object.entries(create)
	for (let i = 0; i < entries.length; i += 200) {
		const [[, r]] = await call(session, [['Email/set', { accountId, create: Object.fromEntries(entries.slice(i, i + 200)) }, 's']], auth)
		if (r.notCreated && Object.keys(r.notCreated).length) throw new Error(JSON.stringify(Object.values(r.notCreated)[0]))
	}
	return all.length
}

if (import.meta.url === `file://${process.argv[1]}`) {
	seed({ wipe: args.includes('--wipe'), fillerN: fillerCount }).then((n) => console.log(`seeded ${n}`), (e) => { console.error(e.message); process.exit(1) })
}

/**
 * Send a real message from one test mailbox to another (JMAP submission),
 * to see new mail arrive in the app as it would from outside.
 */
export async function deliver({ fromUser, fromPass, to, cc = [], subject, body, attachment = null, html = null, inReplyTo = null, headers = {} }) {
	const auth = basic(fromUser, fromPass)
	const session = await (await fetch(`${base}/.well-known/jmap`, { headers: { Authorization: auth } })).json()
	const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
	const using = ['urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail', 'urn:ietf:params:jmap:submission']
	const r = await fetch(session.apiUrl, {
		method: 'POST',
		headers: { Authorization: auth, 'Content-Type': 'application/json' },
		body: JSON.stringify({ using, methodCalls: [
			['Mailbox/get', { accountId }, 'm'],
			['Identity/get', { accountId }, 'i'],
		] }),
	})
	const [[, mb], [, ids]] = (await r.json()).methodResponses
	const drafts = mb.list.find((m) => m.role === 'drafts')
	const sent = mb.list.find((m) => m.role === 'sent')
	const identity = ids.list[0]
	const attachments = []
	if (attachment) {
		const up = await fetch(session.uploadUrl.replace('{accountId}', accountId), { method: 'POST', headers: { Authorization: auth, 'Content-Type': attachment.type }, body: attachment.data })
		const blob = await up.json()
		attachments.push({ blobId: blob.blobId, type: attachment.type, name: attachment.name, disposition: 'attachment' })
	}
	const s = await fetch(session.apiUrl, {
		method: 'POST',
		headers: { Authorization: auth, 'Content-Type': 'application/json' },
		body: JSON.stringify({ using, methodCalls: [
			['Email/set', { accountId, create: { d: {
				mailboxIds: { [drafts.id]: true }, keywords: { $seen: true, $draft: true },
				from: [{ name: identity.name || null, email: identity.email }], to: [{ name: null, email: to }], subject,
				...(cc.length ? { cc: cc.map((email) => ({ name: null, email })) } : {}),
				...(inReplyTo ? { inReplyTo: [inReplyTo], references: [inReplyTo] } : {}),
				// Extra raw headers, e.g. { 'List-Unsubscribe': '<mailto:...>' }.
				...Object.fromEntries(Object.entries(headers).map(([name, value]) => [`header:${name}:asRaw`, ` ${value}`])),
				bodyValues: { t: { value: body }, ...(html ? { h: { value: html } } : {}) }, textBody: [{ partId: 't', type: 'text/plain' }],
				...(html ? { htmlBody: [{ partId: 'h', type: 'text/html' }] } : {}), attachments,
			} } }, 'e'],
			['EmailSubmission/set', { accountId, create: { s: { identityId: identity.id, emailId: '#d' } },
				onSuccessUpdateEmail: { '#s': { [`mailboxIds/${drafts.id}`]: null, [`mailboxIds/${sent.id}`]: true, 'keywords/$draft': null } } }, 'x'],
		] }),
	})
	const out = (await s.json()).methodResponses
	const failed = out.find(([name, args]) => name === 'error' || (args.notCreated && Object.keys(args.notCreated).length))
	if (failed) throw new Error(JSON.stringify(failed))
}

/** Recent emails in a mailbox's inbox (or the folder with `role`) whose subject contains `subject`. */
export async function findMail({ user, pass, subject, role = 'inbox' }) {
	const auth = basic(user, pass)
	const session = await (await fetch(`${base}/.well-known/jmap`, { headers: { Authorization: auth } })).json()
	const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
	const [[, mb]] = await call(session, [['Mailbox/get', { accountId }, 'm']], auth)
	const box = mb.list.find((m) => m.role === role)
	if (!box) return []
	const out = await call(session, [
		// The server's subject filter is a word search ("Re:" does not
		// match), so the newest mail is listed and matched here.
		['Email/query', { accountId, filter: { inMailbox: box.id }, sort: [{ property: 'receivedAt', isAscending: false }], limit: 200 }, 'q'],
		['Email/get', { accountId, '#ids': { resultOf: 'q', name: 'Email/query', path: '/ids' }, properties: ['subject', 'from', 'to', 'cc', 'keywords', 'hasAttachment', 'attachments', 'inReplyTo', 'preview', 'messageId', 'mailboxIds', 'receivedAt'] }, 'g'],
	], auth)
	return out[1][1].list.filter((e) => (e.subject ?? '').includes(subject))
}

/**
 * Leave a test mailbox without filters: Sieve scripts removed and out of
 * office off.
 */
export async function resetFilters({ user, pass }) {
	const auth = basic(user, pass)
	const session = await (await fetch(`${base}/.well-known/jmap`, { headers: { Authorization: auth } })).json()
	const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
	const extra = ['urn:ietf:params:jmap:sieve', 'urn:ietf:params:jmap:vacationresponse']
	await call(session, [['VacationResponse/set', { accountId, update: { singleton: { isEnabled: false } } }, 'v']], auth, extra)
	const [[, got]] = await call(session, [['SieveScript/get', { accountId }, 's']], auth, extra)
	const ours = got.list.filter((s) => s.name !== 'vacation').map((s) => s.id)
	// An active script cannot be destroyed: switch it off first.
	await call(session, [['SieveScript/set', { accountId, onSuccessDeactivateScript: true }, 'a']], auth, extra)
	if (ours.length) await call(session, [['SieveScript/set', { accountId, destroy: ours }, 'd']], auth, extra)
}

/** Names of the Sieve scripts of a mailbox, active ones marked with "*". */
export async function sieveScripts({ user, pass }) {
	const auth = basic(user, pass)
	const session = await (await fetch(`${base}/.well-known/jmap`, { headers: { Authorization: auth } })).json()
	const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
	const [[, got]] = await call(session, [['SieveScript/get', { accountId }, 's']], auth, ['urn:ietf:params:jmap:sieve'])
	return got.list.map((s) => (s.isActive ? `*${s.name}` : s.name))
}
