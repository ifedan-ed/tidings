/**
 * New mail arriving while the app is open: it must show up by itself, with
 * the list, the folder counts and the tab title updated in place.
 */
import { expect, test, type Page } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { deliver } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

async function inboxUnread(page: Page): Promise<number> {
	const count = page.locator('.tg-side__item', { hasText: 'Inbox' }).first().locator('.tg-side__count')
	return (await count.count()) ? Number((await count.textContent())?.trim() || 0) : 0
}

test('new mail appears by itself, with counts and title updated', async ({ page }, info) => {
	await openApp(page)
	// Push is connected (not the polling fallback).
	await expect(page.locator('.tg')).toHaveAttribute('data-live', 'push')
	const before = await inboxUnread(page)
	const subject = unique('Lunch on Friday')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body: 'Shall we try the new place on the corner? One o\'clock suits me.' })
	const r = row(page, subject)
	await expect(r).toBeVisible({ timeout: 20_000 })
	await expect(r).toHaveClass(/is-unread/)
	await expect(r).toHaveClass(/is-fresh/)
	await expect.poll(() => inboxUnread(page)).toBe(before + 1)
	await expect(page).toHaveTitle(new RegExp(`^\\(${before + 1}\\) `))
	// The new mail is at the top, under Today.
	await expect(page.locator('.tg-row').first()).toContainText(subject)
	await shot(page, info, 'new-mail')
	// Reading it brings the counts back down at once.
	await r.click()
	await expect(r).not.toHaveClass(/is-unread/)
	await expect.poll(() => inboxUnread(page)).toBe(before)
})

test('mail that arrives while the tab is hidden is there when it comes back', async ({ page }) => {
	await openApp(page)
	await expect(page.locator('.tg')).toHaveAttribute('data-live', 'push')
	// Hide the tab, deliver, show it again: the visibility nudge must catch up
	// even if a push event was missed.
	await page.evaluate(() => {
		Object.defineProperty(document, 'hidden', { configurable: true, get: () => true })
		document.dispatchEvent(new Event('visibilitychange'))
	})
	const subject = unique('Minutes from the meeting')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body: 'Attached are the notes, more or less.' })
	await page.evaluate(() => {
		Object.defineProperty(document, 'hidden', { configurable: true, get: () => false })
		document.dispatchEvent(new Event('visibilitychange'))
	})
	await expect(row(page, subject)).toBeVisible({ timeout: 20_000 })
})

/** Records notifications instead of showing them, and lets a test click one. */
async function recordNotifications(page: Page, permission: 'granted' | 'default') {
	await page.addInitScript((perm) => {
		const shown: { title: string, body: string, tag: string }[] = []
		const live: Notification[] = []
		class FakeNotification {
			static permission = perm
			static async requestPermission() { return FakeNotification.permission }
			onclick: (() => void) | null = null
			constructor(public title: string, public options: NotificationOptions = {}) {
				shown.push({ title, body: options.body ?? '', tag: options.tag ?? '' })
				live.push(this as unknown as Notification)
			}
			close() {}
		}
		Object.defineProperty(window, 'Notification', { value: FakeNotification, configurable: true })
		Object.assign(window, { __shown: shown, __live: live })
	}, permission)
}

test('a desktop notification for new mail opens it when clicked', async ({ page }, info) => {
	await recordNotifications(page, 'granted')
	await openApp(page)
	await expect(page.locator('.tg')).toHaveAttribute('data-live', 'push')
	// Looking at another folder: the inbox mail is not on screen.
	await page.locator('.tg-side__item', { hasText: 'Sent' }).first().click()
	const subject = unique('Tickets for Saturday')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body: 'I got two tickets for the match.' })
	await expect.poll(() => page.evaluate(() => (window as any).__shown.map((n: any) => n.body).join('|')), { timeout: 20_000 }).toContain(subject)
	// Mail I send myself is not announced.
	const mine = unique('Note to self')
	await deliver({ fromUser: env('MAIL_USER'), fromPass: env('MAIL_PASS'), to: env('MAIL_USER'), subject: mine, body: 'Buy milk.' })
	await page.waitForTimeout(4000)
	expect(await page.evaluate(() => (window as any).__shown.map((n: any) => n.body).join('|'))).not.toContain(mine)
	expect(await page.evaluate(() => (window as any).__shown.length)).toBe(1)
	// Clicking it opens the message.
	await page.evaluate(() => (window as any).__live[0].onclick())
	await expect(page.locator('.tg-reader__subject')).toHaveText(subject)
	await shot(page, info, 'notification-opened')
})

test('the notification offer appears when mail arrives, not on load', async ({ page }, info) => {
	await recordNotifications(page, 'default')
	await page.addInitScript(() => localStorage.removeItem('tidings:notifications-asked'))
	await openApp(page)
	await expect(page.locator('.tg-list__offer')).toHaveCount(0)
	await page.locator('.tg-side__item', { hasText: 'Sent' }).first().click()
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject: unique('Bicycle chain'), body: 'The bike shop rang: the new chain and the rear cassette arrive on Monday, and fitting both takes about an hour.' })
	const offer = page.locator('.tg-list__offer')
	await expect(offer).toBeVisible({ timeout: 20_000 })
	await shot(page, info, 'notification-offer')
	await offer.getByRole('button', { name: 'Not now' }).click()
	await expect(offer).toHaveCount(0)
})
