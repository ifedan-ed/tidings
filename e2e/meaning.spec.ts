/**
 * Search by meaning, round 5: indexing status in Settings and beside the
 * account, "Similar messages", Nextcloud's own search bar (words and
 * meaning in one ranking) and the link from there into the conversation.
 * Runs on the seeded test mailbox, indexed for real.
 */
import { expect, test, type Page } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { deliver } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

async function meaningOn(page: Page) {
	await page.locator('.tg-side').getByRole('button', { name: 'Settings' }).click()
	const toggle = page.getByRole('switch', { name: 'Search by meaning' })
	if ((await toggle.getAttribute('aria-checked')) !== 'true') await toggle.click()
	await expect(toggle).toHaveAttribute('aria-checked', 'true')
	await expect(page.locator('.tg-set__count').first()).toHaveText('Indexed', { timeout: 240_000 })
}

test('indexing status in Settings and beside the account', async ({ page }, info) => {
	test.setTimeout(300_000)
	await openApp(page)
	await meaningOn(page)
	await expect(page.locator('.tg-set__progdetail').first()).toHaveText(/^[\d,]+ indexed · updated (just now|\d+ min ago)$/)
	await shot(page, info, 'index-status-settings')
	await page.keyboard.press('Escape')
	// The small indicator follows within a poll (it is read again on reload).
	await page.reload()
	const mark = page.locator('.tg-side__index').first()
	await expect(mark).toHaveClass(/is-ready/, { timeout: 70_000 })
	await expect(mark).toHaveAttribute('title', /Search by meaning: Indexed\n[\d,]+ indexed/)
	await shot(page, info, 'index-status-sidebar')
})

test('similar messages from an open message', async ({ page }, info) => {
	await openApp(page)
	await row(page, 'New sign-in from Chrome on Windows').click()
	await page.locator('.tg-card').last().getByRole('button', { name: 'More' }).click()
	await page.getByRole('menuitem', { name: 'Similar messages' }).click()
	await expect(page.locator('.tg-list__name')).toHaveText('Similar messages')
	await expect(page.locator('.tg-list__subtitle')).toHaveText('New sign-in from Chrome on Windows')
	const subjects = page.locator('.tg-row .tg-row__subject')
	await expect(subjects.first()).toBeVisible()
	const top = (await subjects.allTextContents()).slice(0, 3).join(' | ')
	expect(top).toMatch(/Password reset requested/)
	expect(await subjects.allTextContents()).not.toContain('New sign-in from Chrome on Windows')
	await shot(page, info, 'similar')
	// Close goes back to where the list was.
	await page.locator('.tg-list__head').getByRole('button', { name: 'Close' }).click()
	await expect(page.locator('.tg-list__name')).toHaveText('Inbox')
})

test("Nextcloud's search bar finds mail by words and by meaning, and opens it", async ({ page }, info) => {
	await openApp(page)
	const api = async (term: string) => {
		const r = await page.request.get(`/ocs/v2.php/search/providers/tidings/search?term=${encodeURIComponent(term)}&format=json`, { headers: { 'OCS-APIRequest': 'true' } })
		expect(r.ok()).toBeTruthy()
		return (await r.json()).ocs.data as { name: string, entries: { title: string, subline: string, resourceUrl: string }[] }
	}
	// Words: the subject first.
	const words = await api('jollof')
	expect(words.name).toBe('Mail')
	expect(words.entries[0].title).toBe('This week: jollof rice three ways')
	// Meaning: no shared words.
	const meaning = await api('someone tried to get into my account')
	expect(meaning.entries.slice(0, 3).map((e) => e.title).join(' | ')).toMatch(/New sign-in from Chrome on Windows|Password reset requested/)
	expect(meaning.entries.some((e) => e.subline.endsWith('by meaning'))).toBe(true)
	// In the page: the search bar, then a result opens the conversation in Tidings.
	await page.goto('/apps/files/')
	const bar = page.getByRole('combobox', { name: 'Apps, files, messages, and more' })
	await bar.click()
	await bar.fill('jollof')
	const result = page.getByRole('link', { name: /This week: jollof rice three ways/ }).first()
	await expect(result).toBeVisible({ timeout: 20_000 })
	await shot(page, info, 'unified-search')
	await result.click()
	await expect(page).toHaveURL(/\/apps\/tidings\//)
	await expect(page.locator('.tg-reader__subject')).toHaveText('This week: jollof rice three ways', { timeout: 30_000 })
	await shot(page, info, 'unified-search-opened')
})

test('the search box ranks a subject match above a newer passing mention', async ({ page }) => {
	// Newer, with the word only in the text: by date alone it would lead.
	const mention = unique('Saturday plans')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject: mention, body: 'Bring something, maybe jollof, and come early.' })
	await openApp(page)
	await expect(row(page, mention)).toBeVisible({ timeout: 30_000 })
	await page.locator('.tg-search input').fill('jollof')
	const subjects = page.locator('.tg-row .tg-row__subject')
	await expect(subjects.first()).toHaveText('This week: jollof rice three ways')
	await expect(subjects.nth(1)).toHaveText(mention)
})
