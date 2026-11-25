/**
 * Several mailboxes in one Nextcloud account: a second mailbox on the same
 * server (OAuth), one added by another address of that server (found from
 * the address, OAuth), one with a password (through the app's proxy, kept
 * up to date by polling), the unified inbox, answering from the right
 * account, and search by meaning per account.
 */
import { expect, test, type Page } from '@playwright/test'
import { expectNoListOverlap, openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { mainHost, signInAtMailServer } from './support/nextcloud'
import { deliver, findMail } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

const section = (page: Page, user: string) => page.locator(`.tg-side__account[data-account="${user}"]`)

async function openAddAccount(page: Page) {
	await page.locator('.tg-side').getByRole('button', { name: 'Add account' }).click()
	const dialog = page.getByRole('dialog', { name: 'Add account' })
	await expect(dialog).toBeVisible()
	return dialog
}

async function removeAccount(page: Page, user: string) {
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	const item = page.locator('.tg-set__account', { hasText: user })
	await item.getByRole('button', { name: 'Remove' }).click()
	await item.getByRole('button', { name: 'Remove?' }).click()
	await expect(item).toHaveCount(0)
	await page.getByRole('dialog', { name: 'Settings' }).getByRole('button', { name: 'Close' }).click()
}

test('a second mailbox on the same server, through its sign-in page', async ({ page }, info) => {
	await openApp(page)
	const dialog = await openAddAccount(page)
	await shot(page, info, 'add-account')
	await dialog.getByRole('link', { name: mainHost() }).click()
	// The browser is still signed in to the first mailbox there; the app
	// asks for the sign-in form, so another login can be used.
	await signInAtMailServer(page, env('MAIL_USER2'), env('MAIL_PASS2'))
	await expect(section(page, env('MAIL_USER2'))).toBeVisible()
	await expect(section(page, env('MAIL_USER'))).toBeVisible()
	await expect(page.locator('.tg-side__unified')).toBeVisible()
	// The new mailbox opens, with its own mail.
	await expect(page.locator('.tg-list__subtitle')).toHaveText(env('MAIL_USER2'))
	await expect(page.locator('.tg-row').first()).toBeVisible()
})

test('a mailbox added by another address of the server, with OAuth', async ({ page }) => {
	await openApp(page)
	const dialog = await openAddAccount(page)
	await dialog.getByRole('button', { name: 'Other server' }).click()
	await dialog.getByLabel('Email or server').fill('jmap.example.com')
	await dialog.getByRole('button', { name: 'Continue' }).click()
	await expect(dialog.locator('.tg-addacct__server')).toHaveText('jmap.example.com')
	await dialog.getByRole('link', { name: 'Sign in' }).click()
	await signInAtMailServer(page, env('MAIL_USER3'), env('MAIL_PASS3'))
	await expect(section(page, env('MAIL_USER3'))).toBeVisible()
	await expect(row(page, /^Garden party on Saturday$/)).toBeVisible()
	await removeAccount(page, env('MAIL_USER3'))
	await expect(section(page, env('MAIL_USER3'))).toHaveCount(0)
})

test('a mailbox with a password, kept up to date by polling', async ({ page }, info) => {
	await openApp(page)
	const dialog = await openAddAccount(page)
	await dialog.getByRole('button', { name: 'Other server' }).click()
	await dialog.getByLabel('Email or server').fill(mainHost())
	await dialog.getByRole('button', { name: 'Continue' }).click()
	await dialog.getByRole('button', { name: 'Password or token' }).click()
	// A wrong password is refused before anything is stored.
	await dialog.getByLabel('Username').fill(env('MAIL_USER3'))
	await dialog.getByLabel('Password', { exact: true }).fill('not-the-password')
	await dialog.getByRole('button', { name: 'Add' }).click()
	await expect(dialog.locator('.tg-addacct__error')).toBeVisible()
	await dialog.getByLabel('Password', { exact: true }).fill(env('MAIL_PASS3'))
	await shot(page, info, 'add-account-password')
	await dialog.getByRole('button', { name: 'Add' }).click()
	await expect(dialog).toHaveCount(0)
	await expect(section(page, env('MAIL_USER3'))).toBeVisible()
	await expect(row(page, /^Garden party on Saturday$/)).toBeVisible()
	// No push through the proxy: this account polls, the others stay on push.
	await expect(page.locator('.tg')).toHaveAttribute('data-live', /poll/)
	await expect(page.locator('.tg')).toHaveAttribute('data-live', /push/)
	// New mail still arrives by itself.
	const subject = unique('Seed swap at the allotments')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER3'), subject, body: 'Bring spare seeds; tomatoes and beans especially.' })
	await expect(row(page, subject)).toBeVisible({ timeout: 45_000 })
})

test('the unified inbox mixes every account, newest first', async ({ page }, info) => {
	await openApp(page)
	await page.locator('.tg-side__unified').click()
	await expect(page.locator('.tg-list__name')).toHaveText('All inboxes')
	await expect(row(page, /^Garden party on Saturday$/)).toBeVisible()
	await expect(row(page, 'Your booking LOS-LHR is confirmed')).toBeVisible()
	await expect(row(page, /^Garden party on Saturday$/).locator('.tg-row__acct')).toHaveAttribute('title', env('MAIL_USER3'))
	// Dates never go up as the list goes down.
	const dates = await page.locator('.tg-row time').evaluateAll((els) => els.map((e) => Date.parse(e.getAttribute('datetime') ?? '')))
	expect(dates.every((d, i) => i === 0 || d <= dates[i - 1])).toBe(true)
	// Scrolling to the end loads more, still in order.
	const before = await page.locator('.tg-row').count()
	await page.locator('.tg-list__scroll').evaluate((el) => el.scrollTo(0, el.scrollHeight))
	await expect.poll(() => page.locator('.tg-row').count()).toBeGreaterThan(before)
	await page.locator('.tg-list__scroll').evaluate((el) => el.scrollTo(0, 0))
	await expectNoListOverlap(page)
	await row(page, /^Garden party on Saturday$/).click()
	// Opening a conversation keeps its row clear of anything above it.
	await expectNoListOverlap(page)
	await expect(page.locator('.tg-reader__acct')).toContainText(env('MAIL_USER3'))
	await shot(page, info, 'unified')
})

test('answering from the unified inbox uses the mailbox the mail came to', async ({ page }) => {
	await openApp(page)
	await page.locator('.tg-side__unified').click()
	await row(page, /^Garden party on Saturday$/).click()
	await page.locator('.tg-reader__reply').getByRole('button', { name: 'Reply', exact: true }).click()
	const from = page.getByLabel('From')
	await expect(from.locator('option:checked')).toContainText(env('MAIL_USER3'))
	// Answer to a test mailbox, never to the fictional sender.
	await page.locator('.tg-compose .tg-rcpt__chip').first().getByRole('button').click()
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER'))
	await to.press('Enter')
	await page.locator('.tg-editor__prose p').first().click()
	await page.keyboard.type('Count us in.')
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible({ timeout: 15_000 })
	// It went out from the third mailbox (through the proxy), and arrives in
	// the first one, where push brings it into the unified list.
	await expect(row(page, 'Re: Garden party on Saturday')).toBeVisible({ timeout: 30_000 })
	const [got] = await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: 'Re: Garden party on Saturday' })
	expect(got.from[0].email).toBe(env('MAIL_USER3'))
	expect(await findMail({ user: env('MAIL_USER3'), pass: env('MAIL_PASS3'), subject: 'Re: Garden party on Saturday', role: 'sent' })).toHaveLength(1)
})

test('combined Sent, Drafts, Archive, Junk and Trash across accounts', async ({ page }, info) => {
	await openApp(page)
	for (const name of ['All Sent', 'All Drafts', 'All Archive', 'All Junk', 'All Trash']) {
		await expect(page.locator('.tg-side__combined').getByRole('button', { name })).toBeVisible()
	}
	await page.locator('.tg-side__combined').getByRole('button', { name: 'All Sent' }).click()
	await expect(page.locator('.tg-list__name')).toHaveText('All Sent')
	// Sent mail of the second and third mailboxes, side by side.
	await expect(row(page, 'Re: Garden party on Saturday').locator('.tg-row__acct')).toHaveAttribute('title', env('MAIL_USER3'))
	await expect(row(page, 'Seed swap at the allotments').locator('.tg-row__acct')).toHaveAttribute('title', env('MAIL_USER2'))
	await expectNoListOverlap(page)
	await shot(page, info, 'combined-sent')
	// A draft in one account shows in All Drafts and opens in the composer.
	await page.locator('.tg-side__compose').click()
	const subject = unique('Draft in the third mailbox')
	const from = page.getByLabel('From')
	await from.selectOption((await from.locator('option', { hasText: env('MAIL_USER3') }).first().getAttribute('value'))!)
	await page.getByLabel('Subject').fill(subject)
	await expect(page.locator('.tg-compose__status')).toHaveText('Saved', { timeout: 15_000 })
	await page.locator('.tg-compose').getByRole('button', { name: 'Close' }).click()
	await page.locator('.tg-side__combined').getByRole('button', { name: 'All Drafts' }).click()
	const draft = row(page, subject)
	await expect(draft).toBeVisible({ timeout: 15_000 })
	await draft.click()
	await expect(page.getByLabel('Subject')).toHaveValue(subject)
	await page.locator('.tg-compose').getByRole('button', { name: 'Discard' }).click()
	await expect(draft).toHaveCount(0, { timeout: 15_000 })
})

test('search by meaning works per account', async ({ page }, info) => {
	test.setTimeout(300_000)
	await openApp(page)
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	const toggle = page.getByRole('switch', { name: 'Search by meaning' })
	if ((await toggle.getAttribute('aria-checked')) !== 'true') await toggle.click()
	await expect(toggle).toHaveAttribute('aria-checked', 'true')
	// Every account indexed in full.
	await expect(page.locator('.tg-set__progress li')).toHaveCount(3, { timeout: 60_000 })
	for (const count of await page.locator('.tg-set__count').all()) {
		await expect(count).toHaveText('Indexed', { timeout: 240_000 })
	}
	await shot(page, info, 'settings-accounts')
	await page.getByRole('dialog', { name: 'Settings' }).getByRole('button', { name: 'Close' }).click()

	// Across all accounts: an outdoor get-together shares no words with
	// "Garden party ... barbecue ... salad", yet it is found, in mailbox 3.
	await page.locator('.tg-side__unified').click()
	await page.locator('.tg-search input').fill('outdoor get-together with grilled food')
	await expect(page.locator('.tg-list__name')).toHaveText('Search')
	await expect(page.locator('.tg-row').first().locator('.tg-row__subject')).toHaveText(/^Garden party on Saturday$/, { timeout: 20_000 })
	await expect(page.locator('.tg-row').first().locator('.tg-row__meaning')).toBeVisible()
	await shot(page, info, 'search-all-accounts')

	// Within the first mailbox only: mailbox 3's mail is not found.
	await page.locator('.tg-search input').fill('')
	await section(page, env('MAIL_USER')).locator('.tg-side__item', { hasText: 'Inbox' }).click()
	await page.locator('.tg-search input').fill('outdoor get-together with grilled food')
	await expect(page.locator('.tg-list__subtitle')).toHaveText(env('MAIL_USER'))
	await expect(page.locator('.tg-row').first()).toBeVisible({ timeout: 20_000 })
	await expect(row(page, /^Garden party on Saturday$/)).toHaveCount(0)
	await expect(page.locator('.tg-row').first().locator('.tg-row__acct')).toHaveCount(0)
})

test('removing the extra mailboxes leaves the first one as it was', async ({ page }) => {
	await openApp(page)
	await removeAccount(page, env('MAIL_USER3'))
	await removeAccount(page, env('MAIL_USER2'))
	await expect(page.locator('.tg-side__unified')).toHaveCount(0)
	await expect(section(page, env('MAIL_USER'))).toBeVisible()
	await expect(page.locator('.tg-row').first()).toBeVisible()
})
