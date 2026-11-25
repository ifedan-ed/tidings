/**
 * Direct WebDAV/CardDAV/OCS calls for test setup and for checking results
 * where they land (a saved contact must really be in Nextcloud Contacts).
 */
import { request as playwrightRequest, type APIRequestContext } from '@playwright/test'
import { env } from './env'

/**
 * A request context without the browser's cookies: with a Nextcloud session
 * cookie, DAV and OCS calls are treated as browser requests and need a CSRF
 * token; with Basic auth alone they do not.
 */
let shared: APIRequestContext | null = null
async function client(): Promise<APIRequestContext> {
	shared ??= await playwrightRequest.newContext({ storageState: { cookies: [], origins: [] } })
	return shared
}

const auth = () => 'Basic ' + Buffer.from(`${env('NC_USER')}:${env('NC_PASS')}`).toString('base64')
const base = () => env('NC_URL')

export async function putFile(path: string, body: Buffer, type: string) {
	const request = await client()
	const r = await request.put(`${base()}/remote.php/dav/files/${env('NC_USER')}/${encodeURI(path)}`, {
		headers: { Authorization: auth(), 'Content-Type': type }, data: body,
	})
	if (r.status() >= 300) throw new Error(`PUT ${path}: ${r.status()}`)
}

export async function deletePath(path: string) {
	const request = await client()
	await request.delete(`${base()}/remote.php/dav/files/${env('NC_USER')}/${encodeURI(path)}`, { headers: { Authorization: auth() } })
}

const book = () => `${base()}/remote.php/dav/addressbooks/users/${env('NC_USER')}/contacts`

export async function putContact(uid: string, name: string, email: string) {
	const vcard = ['BEGIN:VCARD', 'VERSION:3.0', `UID:${uid}`, `FN:${name}`, `EMAIL;TYPE=HOME:${email}`, 'END:VCARD', ''].join('\r\n')
	const request = await client()
	const r = await request.put(`${book()}/${uid}.vcf`, { headers: { Authorization: auth(), 'Content-Type': 'text/vcard' }, data: vcard })
	if (r.status() >= 300) throw new Error(`PUT contact: ${r.status()}`)
}

/** All vCards in the default address book, as raw text. */
export async function allContacts(): Promise<string> {
	const request = await client()
	const r = await request.fetch(book(), {
		method: 'REPORT',
		headers: { Authorization: auth(), Depth: '1', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:prop><c:address-data/></d:prop></c:addressbook-query>',
	})
	return r.text()
}

/** Delete every contact whose vCard mentions `needle`. */
export async function deleteContactsMatching(needle: string) {
	const request = await client()
	const xml = await allContacts()
	const responses = xml.split('<d:response>').slice(1)
	for (const part of responses) {
		if (!part.includes(needle)) continue
		const href = part.match(/<d:href>([^<]+)<\/d:href>/)?.[1]
		if (href) await request.delete(`${base()}${href}`, { headers: { Authorization: auth() } })
	}
}

/** Switch the user's Nextcloud theme (theming app's OCS API). */
export async function setTheme(theme: 'dark' | 'light' | 'default') {
	const request = await client()
	const ocs = { Authorization: auth(), 'OCS-APIRequest': 'true', Accept: 'application/json' }
	for (const t of ['dark', 'light']) {
		await request.delete(`${base()}/ocs/v2.php/apps/theming/api/v1/theme/${t}`, { headers: ocs })
	}
	if (theme !== 'default') {
		const r = await request.put(`${base()}/ocs/v2.php/apps/theming/api/v1/theme/${theme}/enable`, { headers: ocs })
		if (r.status() >= 300) throw new Error(`theme: ${r.status()}`)
	}
}

const calHome = () => `${base()}/remote.php/dav/calendars/${env('NC_USER')}/`

/** The user's calendar paths (PROPFIND on the calendar home; this also creates the default calendar). */
async function calendarPaths(): Promise<string[]> {
	const request = await client()
	const r = await request.fetch(calHome(), {
		method: 'PROPFIND',
		headers: { Authorization: auth(), Depth: '1', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:resourcetype/></d:prop></d:propfind>',
	})
	const xml = await r.text()
	return [...xml.matchAll(/<d:response><d:href>([^<]+)<\/d:href>[\s\S]*?<\/d:response>/g)]
		.filter((m) => m[0].includes('<cal:calendar/>') || m[0].includes(':calendar/>'))
		.map((m) => m[1])
		.filter((h) => !h.includes('contact_birthdays'))
}

/** The stored iCalendar text of the event with this UID, or null. */
export async function findEvent(uid: string): Promise<string | null> {
	const request = await client()
	for (const path of await calendarPaths()) {
		const r = await request.fetch(`${base()}${path}`, {
			method: 'REPORT',
			headers: { Authorization: auth(), Depth: '1', 'Content-Type': 'application/xml' },
			data: `<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:prop-filter name="UID"><c:text-match collation="i;octet">${uid}</c:text-match></c:prop-filter></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>`,
		})
		const xml = await r.text()
		const m = xml.match(/<cal:calendar-data[^>]*>([\s\S]*?)<\/cal:calendar-data>/)
		if (m) return m[1].replace(/&#13;/g, '\r').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')
	}
	return null
}

/** Put an event straight into the user's first calendar (test set-up). */
export async function putEvent(uid: string, ics: string) {
	const [first] = await calendarPaths()
	const request = await client()
	const r = await request.put(`${base()}${first}${uid}.ics`, { headers: { Authorization: auth(), 'Content-Type': 'text/calendar' }, data: ics })
	if (r.status() >= 300) throw new Error(`PUT event: ${r.status()}`)
}

export async function deleteEvent(uid: string) {
	const [first] = await calendarPaths()
	const request = await client()
	await request.delete(`${base()}${first}${uid}.ics`, { headers: { Authorization: auth() } })
}

/** The stored event whose SUMMARY is exactly this, or null. */
export async function findEventBySummary(summary: string): Promise<string | null> {
	const request = await client()
	for (const path of await calendarPaths()) {
		const r = await request.fetch(`${base()}${path}`, {
			method: 'REPORT',
			headers: { Authorization: auth(), Depth: '1', 'Content-Type': 'application/xml' },
			data: `<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:prop-filter name="SUMMARY"><c:text-match collation="i;octet">${summary}</c:text-match></c:prop-filter></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>`,
		})
		const m = (await r.text()).match(/<cal:calendar-data[^>]*>([\s\S]*?)<\/cal:calendar-data>/)
		if (m) return m[1].replace(/&#13;/g, '\r').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')
	}
	return null
}
