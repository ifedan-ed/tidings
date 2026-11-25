/**
 * The main flows at desktop width against the live app: reading, sending,
 * contacts, files, share links, search by meaning, themes.
 */
import { expect, test } from '@playwright/test'
import { frameText, openApp, row, shot, unique } from './support/app'
import { allContacts, deleteContactsMatching, deletePath, putContact, putFile, setTheme } from './support/dav'
import { env } from './support/env'
import { mainHost, signInAtMailServer } from './support/nextcloud'

test.describe.configure({ mode: 'serial' })

test('inbox lists the mailbox and opens a message', async ({ page }, info) => {
	await openApp(page)
	await expect(page.locator('.tg-side__item.is-active')).toContainText('Inbox')
	await expect(page.locator('.tg-list__name')).toHaveText('Inbox')
	await shot(page, info, 'inbox')
	await row(page, 'Your booking LOS-LHR is confirmed').click()
	await expect(page.locator('.tg-reader__subject')).toHaveText('Your booking LOS-LHR is confirmed')
	expect(await frameText(page)).toContain('Flight SW 412 departs Lagos')
	await shot(page, info, 'read')
})

test('HTML mail renders with remote images held back until asked', async ({ page }, info) => {
	await openApp(page)
	await row(page, 'This week: jollof rice three ways').click()
	await expect(page.getByText('Images hidden')).toBeVisible()
	expect(await frameText(page)).toContain('jollof')
	await shot(page, info, 'read-html')
	await page.getByRole('button', { name: 'Show' }).click()
	await expect(page.getByText('Images hidden')).toHaveCount(0)
})

test('marks read and unread, stars and archives', async ({ page }) => {
	await openApp(page)
	const r = row(page, 'Your November electricity bill')
	await r.click()
	await expect(r).not.toHaveClass(/is-unread/)
	const starButton = page.locator('.tg-reader__tools').getByRole('button', { name: 'Star' })
	const star = r.locator('.tg-row__star')
	// Start from "not starred" whatever an earlier run left behind.
	if (await star.isVisible()) {
		await starButton.click()
		await expect(star).toHaveCount(0)
	}
	await starButton.click()
	await expect(star).toBeVisible()
	await page.locator('.tg-reader__tools').getByRole('button', { name: 'Mark as unread' }).click()
	await expect(r).toHaveClass(/is-unread/)
	await r.click()
	await page.locator('.tg-reader__tools').getByRole('button', { name: 'Archive' }).click()
	await expect(r).toHaveCount(0)
	await page.locator('.tg-side__item', { hasText: 'Archive' }).click()
	await expect(row(page, 'Your November electricity bill')).toBeVisible()
	// Put it back for later runs.
	await row(page, 'Your November electricity bill').click()
	await page.locator('.tg-reader__tools').getByRole('button', { name: 'Move to' }).click()
	await page.getByRole('menuitem', { name: 'Inbox' }).click()
	await expect(row(page, 'Your November electricity bill')).toHaveCount(0)
})

test('saves a sender to Nextcloud Contacts', async ({ page }) => {
	await deleteContactsMatching('kemi.adeyemi@example.com')
	await openApp(page)
	await row(page, 'Invoice 2026-114').click()
	const save = page.getByRole('button', { name: 'Save to Contacts' })
	await expect(save).toBeVisible()
	await save.click()
	await expect(page.getByText('Saved to Contacts')).toBeVisible()
	await expect(page.getByLabel('In Contacts')).toBeVisible()
	// It is really there, in the user's own address book.
	await expect.poll(async () => allContacts()).toContain('kemi.adeyemi@example.com')
})

test('sends to the test mailbox with contact autocomplete and a file from Nextcloud', async ({ page }, info) => {
	await putContact('tidings-e2e-zainab', 'Zainab Musa', env('MAIL_USER2'))
	const pdf = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n')
	await putFile('Quarterly report.pdf', pdf, 'application/pdf')
	const subject = unique('Quarterly numbers')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill('Zain')
	// The suggestion comes from Nextcloud Contacts: no mail from Zainab is loaded.
	const suggestion = page.getByRole('option', { name: /Zainab Musa/ })
	await expect(suggestion).toBeVisible()
	await shot(page, info, 'compose-autocomplete')
	await suggestion.click()
	await to.fill(env('MAIL_USER'))
	await to.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-editor__prose').click()
	await page.keyboard.type('Here are the numbers for the quarter.')
	// Nextcloud is a button of its own in the composer, not behind a menu.
	await page.locator('.tg-compose').getByRole('button', { name: 'Nextcloud' }).click()
	const picker = page.getByRole('dialog', { name: /Attach from Nextcloud/ })
	await expect(picker).toBeVisible()
	await picker.getByText('Quarterly report.pdf', { exact: false }).first().click()
	await shot(page, info, 'filepicker')
	await picker.getByRole('button', { name: 'Attach' }).click()
	const chip = page.locator('.tg-file', { hasText: 'Quarterly report.pdf' })
	await expect(chip).toHaveClass(/is-ready/)
	await expect(chip).toHaveClass(/is-attach/)
	await shot(page, info, 'compose')
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible()
	// Push brings it into the inbox without a reload.
	const received = row(page, subject)
	await expect(received).toBeVisible({ timeout: 30_000 })
	await received.click()
	await expect(page.locator('.tg-att', { hasText: 'Quarterly report.pdf' }).first()).toBeVisible()
	expect(await frameText(page)).toContain('Here are the numbers for the quarter.')
	await shot(page, info, 'read-attachment')
	await page.locator('.tg-side__item', { hasText: 'Sent' }).click()
	await expect(row(page, subject)).toBeVisible()
	await deleteContactsMatching('tidings-e2e-zainab')
	await deletePath('Quarterly report.pdf')
})

test('sends a large file as a Nextcloud share link', async ({ page, request }, info) => {
	const subject = unique('Holiday video')
	await openApp(page)
	await page.locator('.tg-side__compose').click()
	const to = page.getByRole('combobox', { name: 'To' })
	await to.fill(env('MAIL_USER'))
	await to.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-editor__prose').click()
	await page.keyboard.type('Too big to attach, so here is a link.')
	// 12 MB: over the default 10 MB link threshold.
	await page.locator('.tg-compose input[type=file]').setInputFiles({ name: 'holiday.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(12 * 1024 * 1024, 7) })
	const chip = page.locator('.tg-file', { hasText: 'holiday.mp4' })
	await expect(chip).toHaveClass(/is-link/)
	await expect(chip).toHaveClass(/is-ready/, { timeout: 60_000 })
	await shot(page, info, 'compose-link')
	await page.locator('.tg-compose__send').click()
	await expect(page.locator('.tg-toast', { hasText: 'Sent' })).toBeVisible()
	const received = row(page, subject)
	await expect(received).toBeVisible({ timeout: 30_000 })
	await received.click()
	const text = await frameText(page)
	expect(text).toContain('holiday.mp4')
	const href = await page.locator('.tg-frame__iframe').last().evaluate((f) => (f as HTMLIFrameElement).contentDocument?.querySelector('a[href*="/s/"]')?.getAttribute('href') ?? '')
	expect(href).toMatch(/\/s\/[A-Za-z0-9]+$/)
	// The link really serves the file to anyone holding it.
	const share = await request.get(href)
	expect(share.status()).toBe(200)
	await shot(page, info, 'read-link')
	await deletePath('Mail attachments')
})

test('search by meaning finds mail that shares no words with the query', async ({ page }, info) => {
	// A freshly seeded mailbox is indexed from scratch first.
	test.setTimeout(300_000)
	await openApp(page)
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	const toggle = page.getByRole('switch', { name: 'Search by meaning' })
	if ((await toggle.getAttribute('aria-checked')) !== 'true') await toggle.click()
	await expect(toggle).toHaveAttribute('aria-checked', 'true')
	// Wait until the seeded mail is indexed.
	await expect(page.locator('.tg-set__count').first()).toHaveText('Indexed', { timeout: 180_000 })
	await shot(page, info, 'settings')
	// Escape closes the dialog.
	await page.keyboard.press('Escape')
	await expect(page.getByRole('dialog', { name: 'Settings' })).toHaveCount(0)
	await page.locator('.tg-search input').fill('someone tried to get into my account')
	await expect(page.locator('.tg-list__name')).toHaveText('Search')
	const top = page.locator('.tg-row .tg-row__subject')
	await expect(top.first()).toBeVisible()
	const subjects = (await top.allTextContents()).slice(0, 3).join(' | ')
	expect(subjects).toMatch(/New sign-in from Chrome on Windows|Password reset requested/)
	await expect(page.locator('.tg-row').first().locator('.tg-row__meaning')).toBeVisible()
	await shot(page, info, 'search-meaning')
	await page.locator('.tg-search input').fill('medical checkup')
	await expect(top.first()).toHaveText(/Appointment on Thursday|laboratory results/)
})

test('dark theme', async ({ page }, info) => {
	await setTheme('dark')
	try {
		await openApp(page)
		await shot(page, info, 'dark-inbox')
		await row(page, 'Your booking LOS-LHR is confirmed').click()
		expect(await frameText(page)).toContain('Flight SW 412')
		await shot(page, info, 'dark-read')
		await row(page, 'Soups for the rainy season').click()
		await page.getByRole('button', { name: 'Show' }).click()
		await shot(page, info, 'dark-read-html')
		await page.locator('.tg-side__compose').click()
		await expect(page.locator('.tg-compose')).toBeVisible()
		await shot(page, info, 'dark-compose')
	} finally {
		await setTheme('default')
	}
})

test('remove the mailbox and connect it again through the mail server sign-in', async ({ page }, info) => {
	await openApp(page)
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	// Remove asks once more before it removes.
	await page.getByRole('button', { name: 'Remove' }).click()
	await page.getByRole('button', { name: 'Remove?' }).click()
	const connect = page.getByRole('link', { name: mainHost() })
	await expect(connect).toBeVisible()
	await shot(page, info, 'connect')
	await connect.click()
	await signInAtMailServer(page, env('MAIL_USER'), env('MAIL_PASS'))
	await expect(page.locator('.tg-row').first()).toBeVisible()
	// Disconnecting switched search by meaning off; it starts off again.
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	await expect(page.getByRole('switch', { name: 'Search by meaning' })).toHaveAttribute('aria-checked', 'false')
})
