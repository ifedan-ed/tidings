/**
 * Time to a usable inbox and to an open message, Tidings against Nextcloud
 * Mail, same user, same mailbox, same browser. Each figure is the median of
 * several page loads with a warm browser cache, as for someone who uses mail
 * every day. Needs a Nextcloud Mail account for the test user on the same
 * mailbox. Results go to test-results/perf.json.
 *
 *   npx playwright test --project perf
 */
import { test, type Page } from '@playwright/test'
import { mkdirSync, writeFileSync } from 'node:fs'
import { hideWizard } from './support/app'

const RUNS = Number(process.env.PERF_RUNS ?? 7)

interface App {
	name: string
	url: string
	row: string
	/** JS expression: is this text visible in the reader? */
	/** In-page check: is this text visible in the reader? */
	readerHas: (text: string) => boolean
}

const apps: App[] = [
	{
		name: 'Tidings',
		url: '/apps/tidings/',
		row: '.tg-row',
		readerHas: (t) => [...document.querySelectorAll<HTMLIFrameElement>('.tg-frame__iframe')].some((f) => (f.contentDocument?.body?.innerText ?? '').includes(t)),
	},
	{
		name: 'Nextcloud Mail',
		url: '/apps/mail/',
		row: '.list-item--multiline',
		readerHas: (t) => ((document.querySelector('#message-container') as HTMLElement | null)?.innerText ?? '').includes(t),
	},
]

const median = (xs: number[]) => [...xs].sort((a, b) => a - b)[Math.floor(xs.length / 2)]

/** ms from navigation start until the first list row is in the DOM and visible. */
async function timeInbox(page: Page, app: App): Promise<number> {
	await page.goto(app.url, { waitUntil: 'commit' })
	return page.evaluate((sel) => new Promise<number>((resolve, reject) => {
		const give = setTimeout(() => reject(new Error('no list row within 30 s')), 30_000)
		const check = () => {
			// Some lists keep hidden rows (Nextcloud Mail's priority
			// sections); the first visible one counts.
			const el = [...document.querySelectorAll<HTMLElement>(sel)].find((e) => e.offsetParent !== null)
			if (el) {
				clearTimeout(give)
				resolve(performance.now())
			} else requestAnimationFrame(check)
		}
		check()
	}), app.row)
}

/** ms from clicking a row until the message text shows in the reader. */
async function timeOpen(page: Page, app: App, subject: string, bodyText: string): Promise<number> {
	const row = page.locator(`${app.row}:visible`, { hasText: subject }).first()
	await row.scrollIntoViewIfNeeded({ timeout: 30_000 })
	// The check runs in the page; pass it as source so it can poll each frame.
	return page.evaluate(({ sel, subject, has, text }) => new Promise<number>((resolve, reject) => {
		// eslint-disable-next-line no-new-func
		const visible = new Function('t', `return (${has})(t)`) as (t: string) => boolean
		const target = [...document.querySelectorAll<HTMLElement>(sel)].find((el) => el.offsetParent !== null && el.innerText.includes(subject)) as HTMLElement
		const anchor = (target.querySelector('a') as HTMLElement | null) ?? target
		const give = setTimeout(() => reject(new Error('message did not open within 30 s')), 30_000)
		const t0 = performance.now()
		anchor.click()
		const check = () => {
			if (visible(text)) {
				clearTimeout(give)
				resolve(performance.now() - t0)
			} else requestAnimationFrame(check)
		}
		check()
	}), { sel: app.row, subject, has: app.readerHas.toString(), text: bodyText })
}

test('Tidings vs Nextcloud Mail', async ({ context }) => {
	test.setTimeout(15 * 60_000)
	const results: Record<string, Record<string, number[]>> = {}
	for (const app of apps) {
		// One untimed load first so both start with a warm browser cache.
		const warm = await context.newPage()
		await hideWizard(warm)
		await warm.goto(app.url)
		await warm.locator(`${app.row}:visible`).first().waitFor({ timeout: 60_000 })
		await warm.close()
		const r: Record<string, number[]> = { inbox: [], openTop: [], openDeeper: [] }
		for (let i = 0; i < RUNS; i++) {
			// A fresh tab per run, as when someone opens mail.
			const page = await context.newPage()
			await hideWizard(page)
			r.inbox.push(await timeInbox(page, app))
			// A recent message, and one further down the list.
			r.openTop.push(await timeOpen(page, app, 'Your booking LOS-LHR is confirmed', 'Flight SW 412 departs Lagos'))
			r.openDeeper.push(await timeOpen(page, app, 'Report cards for Year 4', 'Tobi did very well'))
			await page.close()
		}
		results[app.name] = r
	}
	const page = await context.newPage()
	await hideWizard(page)
	// Request cost: one Nextcloud PHP round trip (the app's token route) against
	// the whole first-screen JMAP request sent straight to the mail server.
	// Measured inside the page; the token never leaves the browser.
	await page.goto('/apps/tidings/')
	await page.locator('.tg-row').first().waitFor()
	results.requests = await page.evaluate(async (runs) => {
		const php: number[] = []
		const jmap: number[] = []
		const token = (window as unknown as { OC: { requestToken: string } }).OC.requestToken
		for (let i = 0; i < runs; i++) {
			let t0 = performance.now()
			const r = await fetch('/apps/tidings/api/token', { headers: { requesttoken: token } })
			const { accessToken, session } = await r.json()
			php.push(performance.now() - t0)
			const accountId = session.primaryAccounts['urn:ietf:params:jmap:mail']
			const using = ['urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail']
			const headers = { Authorization: `Bearer ${accessToken}`, 'Content-Type': 'application/json' }
			const inbox = (await (await fetch(session.apiUrl, { method: 'POST', headers, body: JSON.stringify({ using, methodCalls: [['Mailbox/query', { accountId, filter: { role: 'inbox' } }, 'm']] }) })).json()).methodResponses[0][1].ids[0]
			t0 = performance.now()
			await (await fetch(session.apiUrl, { method: 'POST', headers, body: JSON.stringify({ using, methodCalls: [
				['Mailbox/get', { accountId }, 'm'],
				['Email/query', { accountId, filter: { inMailbox: inbox }, sort: [{ property: 'receivedAt', isAscending: false }], collapseThreads: true, limit: 50, calculateTotal: true }, 'q'],
				['Email/get', { accountId, '#ids': { resultOf: 'q', name: 'Email/query', path: '/ids' }, properties: ['threadId'] }, 't0'],
				['Thread/get', { accountId, '#ids': { resultOf: 't0', name: 'Email/get', path: '/list/*/threadId' } }, 't'],
				['Email/get', { accountId, '#ids': { resultOf: 't', name: 'Thread/get', path: '/list/*/emailIds' }, properties: ['id', 'threadId', 'mailboxIds', 'keywords', 'from', 'to', 'subject', 'receivedAt', 'preview', 'hasAttachment', 'size'] }, 'e'],
			] }) })).json()
			jmap.push(performance.now() - t0)
		}
		return { phpTokenRoute: php, jmapFirstScreen: jmap }
	}, RUNS)
	const summary = Object.fromEntries(Object.entries(results).map(([name, r]) => [name, Object.fromEntries(Object.entries(r).map(([k, v]) => [k, Math.round(median(v))]))]))
	console.log(JSON.stringify(summary, null, 1))
	mkdirSync('test-results', { recursive: true })
	writeFileSync('test-results/perf.json', JSON.stringify({ runs: RUNS, median: summary, raw: results }, null, 1))
})
