/**
 * Writing mail end to end: drafts that save themselves and reopen, Undo,
 * reply all and forward with an attachment. What arrives is checked in the
 * receiving mailbox itself, over JMAP.
 */
import { expect, test } from '@playwright/test'
import { frameText, hideWizard, openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { deliver, findMail } from './support/seed.mjs'
import { deletePath, putFile } from './support/dav'

test.describe.configure({ mode: 'serial' })

const folder = (page: import('@playwright/test').Page, name: string) => page.locator('.tg-side__item', { hasText: name }).first()

test('a draft saves itself, reopens from Drafts, and sending moves it to Sent', async ({ page }, info) => {
	const subject = unique('Budget for the trip')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER2'))
	await to.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-editor__prose').click()
	await page.keyboard.type('Flights, two nights, and a little for food.')
	await expect(page.locator('.tg-compose__status')).toHaveText('Saved', { timeout: 15_000 })
	await shot(page, info, 'compose-saved')
	await page.locator('.tg-compose').getByRole('button', { name: 'Close' }).click()
	await folder(page, 'Drafts').click()
	const draftRow = row(page, subject)
	await expect(draftRow).toBeVisible()
	await draftRow.click()
	await expect(page.getByLabel('Subject')).toHaveValue(subject)
	await expect(page.locator('.tg-editor__prose')).toContainText('a little for food')
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sending' })).toBeVisible()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible({ timeout: 15_000 })
	// Gone from Drafts, in Sent, and really received.
	await expect(draftRow).toHaveCount(0, { timeout: 15_000 })
	await folder(page, 'Sent').click()
	await expect(row(page, subject)).toBeVisible()
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject })).length, { timeout: 30_000 }).toBe(1)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'drafts' })).toHaveLength(0)
})

test('Undo brings the message back before it goes', async ({ page }) => {
	const subject = unique('Not yet')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER2'))
	await to.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-compose__send').click()
	await page.locator('.tg-toast').getByRole('button', { name: 'Undo' }).click()
	await expect(page.getByLabel('Subject')).toHaveValue(subject)
	await page.locator('.tg-compose').getByRole('button', { name: 'Discard' }).click()
	await expect(page.locator('.tg-compose')).toHaveCount(0)
	await page.waitForTimeout(6000)
	expect(await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject })).toHaveLength(0)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'drafts' })).toHaveLength(0)
})

test('reply all and forward with the attachment', async ({ page }, info) => {
	const subject = unique('Minutes of the committee')
	await deliver({
		fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), cc: [env('MAIL_USER3')], subject,
		body: 'Hello both,\n\nthe minutes are attached. Comments by Friday please.',
		attachment: { name: 'minutes.txt', type: 'text/plain', data: 'Item 1: budget approved.\nItem 2: next meeting in January.\n' },
	})
	await openApp(page)
	const r = row(page, subject)
	await expect(r).toBeVisible({ timeout: 20_000 })
	await r.click()
	await expect(page.locator('.tg-att', { hasText: 'minutes.txt' })).toBeVisible()
	expect(await frameText(page)).toContain('Comments by Friday')

	// Reply all: the sender in To, the other recipient in Cc, never me.
	await page.locator('.tg-reader__reply').getByRole('button', { name: 'Reply all' }).click()
	const compose = page.locator('.tg-compose')
	await expect(compose.locator('.tg-rcpt', { hasText: 'To' }).locator('.tg-rcpt__chip')).toHaveAttribute('title', env('MAIL_USER2'))
	await expect(compose.locator('.tg-rcpt', { hasText: 'Cc' }).locator('.tg-rcpt__chip')).toHaveAttribute('title', env('MAIL_USER3'))
	await expect(compose.locator('.tg-rcpt__chip', { hasText: env('MAIL_USER') })).toHaveCount(0)
	await expect(page.getByLabel('Subject')).toHaveValue(`Re: ${subject}`)
	// The first line, above the quote.
	await page.locator('.tg-editor__prose p').first().click()
	await page.keyboard.type('Looks right to me.')
	await shot(page, info, 'compose-reply-all')
	await page.keyboard.press('Control+Enter')
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible({ timeout: 15_000 })
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject: `Re: ${subject}` })).length, { timeout: 30_000 }).toBe(1)
	const [reply] = await findMail({ user: env('MAIL_USER3'), pass: env('MAIL_PASS3'), subject: `Re: ${subject}` })
	expect(reply.inReplyTo?.length).toBe(1)
	// The original shows it was answered.
	await expect(r.locator('.tg-row__replied')).toBeVisible({ timeout: 15_000 })

	// Forward the original (the reply is now the newest message of the
	// conversation): from its own menu. The attachment goes along.
	const original = page.locator('.tg-card').first()
	if (!(await original.evaluate((el) => el.classList.contains('is-expanded')))) await original.locator('.tg-card__head').click()
	await original.getByRole('button', { name: 'More' }).click()
	await page.getByRole('menuitem', { name: 'Forward' }).click()
	await expect(page.locator('.tg-file', { hasText: 'minutes.txt' })).toHaveClass(/is-ready/)
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER2'))
	await to.press('Enter')
	await shot(page, info, 'compose-forward')
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible({ timeout: 15_000 })
	await expect.poll(async () => {
		const [fwd] = await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject: `Fwd: ${subject}` })
		return fwd ? fwd.attachments.map((a: { name: string }) => a.name) : []
	}, { timeout: 30_000 }).toEqual(['minutes.txt'])
})

test('keyboard shortcuts open, list and close', async ({ page }, info) => {
	await openApp(page)
	await page.keyboard.press('?')
	const dialog = page.getByRole('dialog', { name: 'Keyboard shortcuts' })
	await expect(dialog).toBeVisible()
	await expect(dialog).toContainText('Archive')
	await shot(page, info, 'shortcuts')
	await page.keyboard.press('Escape')
	await expect(dialog).toHaveCount(0)
	// j opens the first conversation, c opens the composer.
	await page.keyboard.press('j')
	await expect(page.locator('.tg-reader__subject')).toBeVisible()
	await page.keyboard.press('c')
	await expect(page.locator('.tg-compose')).toBeVisible()
	await page.keyboard.press('Escape')
	await expect(page.locator('.tg-compose')).toHaveCount(0)
})

test('a mailto: link opens the composer filled in', async ({ page }, info) => {
	const link = 'mailto:' + env('MAIL_USER2') + '?cc=' + encodeURIComponent(env('MAIL_USER3')) + '&subject=' + encodeURIComponent('Dinner on Friday') + '&body=' + encodeURIComponent('Shall we book for seven?\r\nI can drive.')
	await hideWizard(page)
	await page.goto('/apps/tidings/?mailto=' + encodeURIComponent(link))
	const compose = page.locator('.tg-compose')
	await expect(compose).toBeVisible({ timeout: 20_000 })
	await expect(compose.locator('.tg-rcpt', { hasText: 'To' }).locator('.tg-rcpt__chip')).toHaveAttribute('title', env('MAIL_USER2'))
	await expect(compose.locator('.tg-rcpt', { hasText: 'Cc' }).locator('.tg-rcpt__chip')).toHaveAttribute('title', env('MAIL_USER3'))
	await expect(page.getByLabel('Subject')).toHaveValue('Dinner on Friday')
	await expect(page.locator('.tg-editor__prose')).toContainText('Shall we book for seven?')
	await expect(page.locator('.tg-editor__prose')).toContainText('I can drive.')
	// The link is not left in the address bar.
	expect(page.url()).not.toContain('mailto')
	await shot(page, info, 'compose-mailto')
	await compose.getByRole('button', { name: 'Discard' }).click()
})

test('Settings offers Tidings for email links', async ({ page }, info) => {
	await page.addInitScript(() => {
		const calls: string[][] = []
		Object.defineProperty(navigator, 'registerProtocolHandler', { value: (scheme: string, url: string) => calls.push([scheme, url]), configurable: true })
		Object.assign(window, { __handlers: calls })
		localStorage.removeItem('tidings:mailto-handler')
	})
	await openApp(page)
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	const dialog = page.getByRole('dialog', { name: 'Settings' })
	await dialog.getByRole('button', { name: 'Use Tidings' }).click()
	await expect(dialog).toContainText('Asked the browser')
	const [[scheme, url]] = await page.evaluate(() => (window as any).__handlers)
	expect(scheme).toBe('mailto')
	expect(url).toMatch(/^https:\/\/[^/]+\/apps\/tidings\/\?mailto=%s$/)
	await shot(page, info, 'settings-links')
})

test('a file over the server limit offers a share link and Send still works', async ({ page }, info) => {
	test.setTimeout(180_000)
	// Over inbuxa's 50 MB per-message attachment limit.
	await putFile('Big lecture notes.pdf', Buffer.alloc(51 * 1000 * 1000, 7), 'application/pdf')
	const subject = unique('Lecture notes')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	// The limit is on the button before anything is picked.
	await expect(page.locator('.tg-compose').getByRole('button', { name: 'Nextcloud' })).toHaveAttribute('title', /up to \d+ MB/)
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER2'))
	await to.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-compose').getByRole('button', { name: 'Nextcloud' }).click()
	const picker = page.getByRole('dialog', { name: /Attach from Nextcloud/ })
	await picker.getByText('Big lecture notes.pdf', { exact: false }).first().click()
	await picker.getByRole('button', { name: 'Attach' }).click()
	// Not uploaded and refused: shown at once as too big, with the limit.
	const chip = page.locator('.tg-file', { hasText: 'Big lecture notes.pdf' })
	await expect(chip).toHaveClass(/is-tooBig/)
	await expect(chip).toContainText(/over the \d+ MB limit/)
	await expect(chip.getByRole('button', { name: 'Send as link' })).toBeVisible()
	await expect(page.locator('.tg-compose__send')).toBeEnabled()
	await shot(page, info, 'compose-too-big')
	// Send without pressing the link button: the file goes as a link.
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible({ timeout: 60_000 })
	await expect.poll(async () => {
		const [got] = await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject })
		return got ? `${got.hasAttachment}|${got.preview}` : ''
	}, { timeout: 30_000 }).toMatch(/^false\|[\s\S]*Big lecture notes\.pdf[\s\S]*\/s\//)
	await deletePath('Big lecture notes.pdf')
	await deletePath('Mail attachments')
})

test('"Send as link" switches the file in one click', async ({ page }) => {
	await putFile('Big lecture notes 2.pdf', Buffer.alloc(51 * 1000 * 1000, 7), 'application/pdf')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	await page.locator('.tg-compose').getByRole('button', { name: 'Nextcloud' }).click()
	const picker = page.getByRole('dialog', { name: /Attach from Nextcloud/ })
	await picker.getByText('Big lecture notes 2.pdf', { exact: false }).first().click()
	await picker.getByRole('button', { name: 'Attach' }).click()
	const chip = page.locator('.tg-file', { hasText: 'Big lecture notes 2.pdf' })
	await chip.getByRole('button', { name: 'Send as link' }).click()
	await expect(chip).toHaveClass(/is-link/)
	await expect(chip).toHaveClass(/is-ready/, { timeout: 30_000 })
	await page.locator('.tg-compose').getByRole('button', { name: 'Discard' }).click()
	await deletePath('Big lecture notes 2.pdf')
})
