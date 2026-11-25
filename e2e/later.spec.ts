/**
 * Send later, snooze and "remind me if no reply" on the live stack. The
 * server-side part is run with the real background job (occ), after the
 * chosen time has passed.
 */
import { expect, test, type Page } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { runMailJobs } from './support/jobs'
import { deliver, findMail } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

const folder = (page: Page, name: string) => page.locator('.tg-side__item', { hasText: name }).first()

/** A datetime-local value this many seconds ahead, in the browser's zone. */
async function inSeconds(page: Page, s: number): Promise<string> {
	return page.evaluate((secs) => {
		const d = new Date(Date.now() + secs * 1000)
		const p = (n: number) => String(n).padStart(2, '0')
		return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
	}, s)
}

async function writeMessage(page: Page, to: string, subject: string) {
	await page.locator('.tg-side__compose').click()
	const field = page.getByRole('combobox', { name: 'To' })
	await field.fill(to)
	await field.press('Enter')
	await page.getByLabel('Subject').fill(subject)
	await page.locator('.tg-editor__prose').click()
	await page.keyboard.type('Checking in on this.')
	return page.locator('.tg-compose')
}

test('send later: held by the server, sent on time, then filed under Sent', async ({ page }, info) => {
	test.setTimeout(420_000)
	const subject = unique('Scheduled note')
	await openApp(page)
	const composer = await writeMessage(page, env('MAIL_USER2'), subject)
	await composer.getByRole('button', { name: 'Send later' }).click()
	const picker = page.getByRole('dialog', { name: 'Send later' })
	await expect(picker.locator('.tg-when__choice').first()).toBeVisible()
	await shot(page, info, 'send-later')
	// Two minutes ahead: the earliest whole minute safely in the future.
	await picker.getByLabel('Date and time').fill(await inSeconds(page, 120))
	await picker.getByRole('button', { name: 'Schedule' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Scheduled for' })).toBeVisible()
	await folder(page, 'Scheduled').click()
	await row(page, subject).click()
	await expect(page.locator('.tg-status.is-scheduled')).toContainText('Sends')
	await shot(page, info, 'scheduled-message')
	// Nothing reaches the recipient before the time.
	expect(await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject })).toHaveLength(0)
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject })).length, { timeout: 240_000, intervals: [10_000] }).toBe(1)
	await page.waitForTimeout(65_000)
	runMailJobs()
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'sent' })).length, { timeout: 30_000 }).toBe(1)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'scheduled' })).toHaveLength(0)
})

test('send later can be cancelled back into the composer', async ({ page }) => {
	const subject = unique('Changed my mind')
	await openApp(page)
	const composer = await writeMessage(page, env('MAIL_USER2'), subject)
	await composer.getByRole('button', { name: 'Send later' }).click()
	await page.getByRole('dialog', { name: 'Send later' }).locator('.tg-when__choice').first().click()
	await expect(page.locator('.tg-toast', { hasText: 'Scheduled for' })).toBeVisible()
	await folder(page, 'Scheduled').click()
	await row(page, subject).click()
	await page.getByRole('button', { name: 'Cancel send' }).click()
	const again = page.locator('.tg-compose')
	await expect(again.getByLabel('Subject')).toHaveValue(subject)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'scheduled' })).toHaveLength(0)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject, role: 'drafts' })).toHaveLength(1)
	await again.getByRole('button', { name: 'Discard' }).click()
})

test('snooze: gone from the Inbox, back unread and on top, also by "Unsnooze"', async ({ page }, info) => {
	test.setTimeout(300_000)
	const first = unique('Snooze me')
	const second = unique('Snooze me too')
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject: first, body: 'Later.' })
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject: second, body: 'Later too.' })
	await openApp(page)
	// By the background job, after its time.
	await row(page, first).click({ timeout: 30_000 })
	await page.getByRole('button', { name: 'Snooze', exact: true }).click()
	const picker = page.getByRole('dialog', { name: 'Snooze until' })
	await shot(page, info, 'snooze')
	await picker.getByLabel('Date and time').fill(await inSeconds(page, 120))
	await picker.getByRole('button', { name: 'Snooze', exact: true }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Snoozed until' })).toBeVisible()
	await expect(row(page, first)).toHaveCount(0)
	expect(await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: first, role: 'snoozed' })).toHaveLength(1)
	// By "Unsnooze", from the Snoozed folder.
	await row(page, second).click()
	await page.keyboard.press('b')
	await page.getByRole('dialog', { name: 'Snooze until' }).locator('.tg-when__choice', { hasText: 'Next week' }).click()
	await expect(row(page, second)).toHaveCount(0)
	await folder(page, 'Snoozed').click()
	await row(page, second).click()
	await expect(page.locator('.tg-status.is-snoozed')).toContainText('Snoozed until')
	await shot(page, info, 'snoozed-message')
	await page.getByRole('button', { name: 'Unsnooze' }).click()
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: second })).length).toBe(1)
	// The first comes back after its time, by the background job.
	await page.waitForTimeout(125_000)
	runMailJobs()
	const back = await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: first })
	expect(back).toHaveLength(1)
	expect(back[0].keywords.$seen).toBeFalsy()
	// "On top": it counts as received now, so it lists above mail that came before.
	expect(Math.abs(Date.parse(back[0].receivedAt) - Date.now())).toBeLessThan(5 * 60_000)
	await folder(page, 'Inbox').click()
	await expect(row(page, first)).toBeVisible({ timeout: 30_000 })
	const order = await page.locator('.tg-row__subject').allTextContents()
	expect(order.findIndex((t) => t.includes(first))).toBeLessThan(order.findIndex((t) => t.includes(second)))
})

test('remind me if no reply: comes back without an answer, not with one', async ({ page }, info) => {
	test.setTimeout(300_000)
	const quiet = unique('Any news')
	const answered = unique('Quick question')
	await openApp(page)
	for (const subject of [quiet, answered]) {
		const composer = await writeMessage(page, env('MAIL_USER2'), subject)
		await composer.getByRole('button', { name: 'Remind me if no reply' }).click()
		const picker = page.getByRole('dialog', { name: 'Remind me if no reply' })
		await picker.getByLabel('Date and time').fill(await inSeconds(page, 120))
		await picker.getByRole('button', { name: 'Set reminder' }).click()
		await expect(composer.locator('.tg-compose__remind')).toBeVisible()
		if (subject === quiet) await shot(page, info, 'remind-set')
		await composer.locator('.tg-compose__send').click()
		await expect(page.locator('.tg-toast', { hasText: /^Sent/ })).toBeVisible({ timeout: 20_000 })
	}
	// Someone answers the second one.
	await expect.poll(async () => (await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject: answered })).length, { timeout: 60_000 }).toBe(1)
	const original = (await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: answered, role: 'sent' }))[0]
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject: `Re: ${answered}`, body: 'Yes.', inReplyTo: original.messageId[0] })
	await page.waitForTimeout(125_000)
	runMailJobs()
	const back = await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: quiet })
	expect(back).toHaveLength(1)
	expect(back[0].keywords.$remind).toBe(true)
	expect((await findMail({ user: env('MAIL_USER'), pass: env('MAIL_PASS'), subject: answered })).filter((e) => !e.subject.startsWith('Re:'))).toHaveLength(0)
	await row(page, quiet).click({ timeout: 30_000 })
	await expect(page.locator('.tg-status.is-remind')).toContainText('No reply yet')
	await shot(page, info, 'no-reply')
})
