/**
 * Out of office, rules, blocked senders, unsubscribe and print, on the live
 * stack. Mail really goes between the test mailboxes; what the server did
 * is read back over JMAP.
 */
import { expect, test, type Page } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { deliver, findMail, resetFilters, sieveScripts } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

const me = () => ({ user: env('MAIL_USER'), pass: env('MAIL_PASS') })
const two = () => ({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2') })
const three = () => ({ user: env('MAIL_USER3'), pass: env('MAIL_PASS3') })

test.beforeAll(async () => resetFilters(me()))
test.afterAll(async () => { if (!process.env.E2E_KEEP_FILTERS) await resetFilters(me()) })

async function settings(page: Page) {
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	return page.getByRole('dialog')
}

/** Mail to me from a test mailbox, and wait until it is in one of my folders. */
async function mailMe(from: { user: string, pass: string }, subject: string, role: string, headers: Record<string, string> = {}) {
	await deliver({ fromUser: from.user, fromPass: from.pass, to: env('MAIL_USER'), subject, body: 'Hello.', headers })
	await expect.poll(async () => (await findMail({ ...me(), subject, role })).length, { timeout: 60_000 }).toBe(1)
}

test('out of office keeps answering after a rule is added; rules file new mail', async ({ page }, info) => {
	test.setTimeout(240_000)
	const away = unique('Away until Monday')
	await openApp(page)
	let dialog = await settings(page)
	await dialog.getByRole('button', { name: 'Out of office' }).click()
	await dialog.getByRole('switch', { name: 'Out of office' }).click()
	await dialog.getByLabel('Subject').fill(away)
	// The server answers each sender once per message text (Sieve vacation
	// handle), so every run needs its own text.
	await dialog.getByLabel('Message').fill(`I am away and will answer on Monday. (${away.split(' ').pop()})`)
	await shot(page, info, 'out-of-office')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Out of office is on' })).toBeVisible()
	await page.keyboard.press('Escape')

	// A rule: mail from the third mailbox goes to Archive, read.
	dialog = await settings(page)
	await dialog.getByRole('button', { name: 'Rules' }).click()
	await dialog.getByRole('button', { name: 'Add rule' }).click()
	await dialog.getByLabel('When').selectOption('from')
	await dialog.getByLabel('contains').fill(env('MAIL_USER3'))
	await dialog.getByLabel('Move to').selectOption({ label: 'Archive' })
	await dialog.getByLabel('Mark as read').check()
	await dialog.getByRole('button', { name: 'Add rule' }).click()
	await expect(dialog.locator('.tg-rules__item')).toContainText(env('MAIL_USER3'))
	await shot(page, info, 'rules')
	await page.keyboard.press('Escape')

	// The rule files the mail, and out of office still answers (both senders).
	const filed = unique('Filed by a rule')
	await mailMe(three(), filed, 'archive')
	expect((await findMail({ ...me(), subject: filed, role: 'archive' }))[0].keywords.$seen).toBe(true)
	await expect.poll(async () => (await findMail({ ...three(), subject: away })).length, { timeout: 60_000 }).toBe(1)
	await mailMe(two(), unique('Are you there'), 'inbox')
	await expect.poll(async () => (await findMail({ ...two(), subject: away })).length, { timeout: 60_000 }).toBe(1)

	// Reading the settings back shows both as saved.
	dialog = await settings(page)
	await dialog.getByRole('button', { name: 'Out of office' }).click()
	await expect(dialog.getByRole('switch', { name: 'Out of office' })).toHaveAttribute('aria-checked', 'true')
	await dialog.getByRole('switch', { name: 'Out of office' }).click()
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Out of office is off' })).toBeVisible()
	await page.keyboard.press('Escape')
	dialog = await settings(page)
	await dialog.getByRole('button', { name: 'Rules' }).click()
	await dialog.getByRole('button', { name: /Remove rule/ }).click()
	await expect(dialog.locator('.tg-rules__item')).toHaveCount(0)
})

test('block a sender: their mail goes to Junk, now and later; unblock', async ({ page }, info) => {
	test.setTimeout(180_000)
	const before = unique('Buy now')
	await mailMe(three(), before, 'inbox')
	await openApp(page)
	await row(page, before).click({ timeout: 30_000 })
	await page.locator('.tg-card').last().getByRole('button', { name: 'More' }).click()
	await page.getByRole('menuitem', { name: 'Block sender' }).click()
	await expect(page.getByRole('dialog', { name: 'Block sender' })).toContainText(env('MAIL_USER3'))
	await shot(page, info, 'block-sender')
	await page.getByRole('dialog', { name: 'Block sender' }).getByRole('button', { name: 'Block' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Blocked' })).toBeVisible()
	await expect(row(page, before)).toHaveCount(0)
	expect(await sieveScripts(me())).toContain('*tidings')
	await expect.poll(async () => (await findMail({ ...me(), subject: before, role: 'junk' })).length).toBe(1)
	const after = unique('Buy now again')
	await mailMe(three(), after, 'junk')
	const dialog = await settings(page)
	await dialog.getByRole('button', { name: 'Rules' }).click()
	await dialog.getByRole('button', { name: 'Unblock' }).click()
	await expect(dialog.getByText('None')).toBeVisible()
	await page.keyboard.press('Escape')
	// Nothing left to filter: the script is gone, so mail is delivered as
	// before. (Checked on the server: one more test mail right away would
	// run into the server's sending rate limit.)
	expect((await sieveScripts(me())).filter((n) => n.includes('tidings'))).toEqual([])
})

test('unsubscribe: one-click is posted by the server; mailto sends the request', async ({ page }, info) => {
	test.setTimeout(180_000)
	const news = unique('Weekly news')
	// One-click target: any https page that accepts a POST.
	await mailMe(two(), news, 'inbox', { 'List-Unsubscribe': `<${env('NC_URL')}/status.php>`, 'List-Unsubscribe-Post': 'List-Unsubscribe=One-Click' })
	await openApp(page)
	await row(page, news).click({ timeout: 30_000 })
	await page.locator('.tg-card__details', { hasText: 'Unsubscribe' }).click()
	await shot(page, info, 'unsubscribe')
	await page.getByRole('dialog', { name: 'Unsubscribe' }).getByRole('button', { name: 'Unsubscribe' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Unsubscribed' })).toBeVisible()
	await expect(page.locator('.tg-card__details', { hasText: 'Unsubscribed' })).toBeDisabled()

	const digest = unique('Daily digest')
	await mailMe(two(), digest, 'inbox', { 'List-Unsubscribe': `<mailto:${env('MAIL_USER3')}?subject=leave-${digest.split(' ').pop()}>` })
	await row(page, digest).click({ timeout: 30_000 })
	await page.locator('.tg-card__details', { hasText: 'Unsubscribe' }).click()
	await page.getByRole('dialog', { name: 'Unsubscribe' }).getByRole('button', { name: 'Unsubscribe' }).click()
	await expect.poll(async () => (await findMail({ ...three(), subject: `leave-${digest.split(' ').pop()}` })).length, { timeout: 60_000 }).toBe(1)
})

test('print a conversation: a clean page with headers and text', async ({ page, browser }, info) => {
	const subject = unique('Minutes of the meeting')
	await mailMe(two(), subject, 'inbox')
	await openApp(page)
	await row(page, subject).click({ timeout: 30_000 })
	// The browser's dialog cannot be driven; the page it would print is checked instead.
	await page.getByRole('button', { name: 'Print' }).click()
	const frame = page.locator('#tg-print')
	await expect(frame).toHaveCount(1)
	const html = await frame.getAttribute('srcdoc')
	expect(html).toContain(subject)
	expect(html).toContain('Hello.')
	expect(html).toContain(env('MAIL_USER2'))
	const view = await browser.newPage()
	await view.setContent(html!)
	await view.emulateMedia({ media: 'print' })
	await view.screenshot({ path: `e2e/screenshots/${info.project.name}-print.png` })
	await view.close()
})
