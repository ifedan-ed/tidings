/**
 * Meeting invitations against the live stack: a real invitation mailed
 * from the second test mailbox, answered in Tidings, checked in the user's
 * Nextcloud calendar (CalDAV) and in the organiser's mailbox (the REPLY).
 */
import { expect, test, type Page } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { env } from './support/env'
import { deleteEvent, findEvent, findEventBySummary, putEvent } from './support/dav'
import { deliver, findMail } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

/** Next Tuesday at 10:00 UTC, as an iCalendar UTC date-time. */
function nextTuesday(weeks = 0, hour = 10): string {
	const d = new Date()
	d.setUTCDate(d.getUTCDate() + ((2 - d.getUTCDay() + 7) % 7 || 7) + weeks * 7)
	d.setUTCHours(hour, 0, 0, 0)
	return d.toISOString().replace(/[-:]/g, '').replace(/\.\d+/, '')
}

const uid = `tidings-e2e-${Date.now().toString(36)}@example.test`
const title = unique('Design review')

function ics(method: 'REQUEST' | 'CANCEL', sequence: number, occurrence?: string): string {
	const lines = [
		'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Tidings e2e//EN', `METHOD:${method}`, 'BEGIN:VEVENT',
		`UID:${uid}`, `DTSTAMP:${nextTuesday(-1)}`, `SEQUENCE:${sequence}`, `SUMMARY:${title}`,
		`ORGANIZER;CN=Test Two:mailto:${env('MAIL_USER2')}`,
		`ATTENDEE;CN=Test One;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:${env('MAIL_USER')}`,
		'LOCATION:Room 4', `DESCRIPTION:Join https://meet.google.com/abc-defg-hij`,
	]
	if (occurrence) {
		lines.push(`RECURRENCE-ID:${occurrence}`, `DTSTART:${occurrence}`)
	} else {
		lines.push(`DTSTART:${nextTuesday()}`, `DTEND:${nextTuesday(0, 11)}`, 'RRULE:FREQ=WEEKLY;COUNT=3')
	}
	if (method === 'CANCEL') lines.push('STATUS:CANCELLED')
	lines.push('END:VEVENT', 'END:VCALENDAR', '')
	return lines.join('\r\n')
}

async function sendInvite(page: Page, subject: string, body: string) {
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body: 'Calendar message', attachment: { name: 'invite.ics', type: 'text/calendar', data: body } })
	const r = row(page, new RegExp(`^${subject.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`))
	await expect(r).toBeVisible({ timeout: 30_000 })
	await r.click()
	return page.locator('.tg-invite')
}

test('accepting an invitation adds it to the calendar and replies to the organiser', async ({ page }, info) => {
	// Something already in the calendar at that time.
	await putEvent('tidings-e2e-dentist', ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//EN', 'BEGIN:VEVENT', 'UID:tidings-e2e-dentist', `DTSTAMP:${nextTuesday(-1)}`, `DTSTART:${nextTuesday(0, 10)}`, `DTEND:${nextTuesday(0, 12)}`, 'SUMMARY:Dentist', 'END:VEVENT', 'END:VCALENDAR', ''].join('\r\n'))
	await openApp(page)
	const card = await sendInvite(page, `Invitation: ${title}`, ics('REQUEST', 0))
	await expect(card).toContainText(title)
	await expect(card).toContainText('Every week, 3 times')
	await expect(card).toContainText('Room 4')
	await expect(card.getByRole('link', { name: 'Join' })).toHaveAttribute('href', 'https://meet.google.com/abc-defg-hij')
	await expect(card.locator('.tg-invite__conflict')).toContainText('Dentist')
	await shot(page, info, 'invitation')
	await card.getByRole('button', { name: 'Accept' }).click()
	await expect(page.locator('.tg-toast', { hasText: `sent to ${env('MAIL_USER2')}` })).toBeVisible({ timeout: 20_000 })
	await expect(card.locator('.tg-invite__state')).toContainText('Accepted')
	// In the Nextcloud calendar, with the answer.
	const stored = await findEvent(uid)
	expect(stored).toContain(`SUMMARY:${title}`)
	expect(stored).toMatch(/PARTSTAT=ACCEPTED/)
	expect(stored).not.toContain('METHOD:')
	// The organiser got the REPLY, from the invited address.
	await expect.poll(async () => {
		const [reply] = await findMail({ user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), subject: `Accepted: ${title}` })
		return reply ? `${reply.from[0].email}|${reply.attachments.map((a: { type: string }) => a.type).join(',')}` : ''
	}, { timeout: 30_000 }).toBe(`${env('MAIL_USER')}|text/calendar`)
	await shot(page, info, 'invitation-accepted')
	await deleteEvent('tidings-e2e-dentist')
})

test('cancelling one occurrence leaves the rest of the series', async ({ page }, info) => {
	await openApp(page)
	const second = nextTuesday(1)
	const card = await sendInvite(page, `Cancelled: ${title} (one)`, ics('CANCEL', 1, second))
	await expect(card).toContainText('Cancelled')
	await expect(card).toContainText('One occurrence of a series')
	await shot(page, info, 'invitation-cancel')
	await card.getByRole('button', { name: 'Remove from calendar' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Removed from your calendar' })).toBeVisible()
	const stored = await findEvent(uid)
	expect(stored).toContain('RRULE:FREQ=WEEKLY;COUNT=3')
	expect(stored).toContain(`EXDATE:${second}`)
})

test('cancelling the series removes the event', async ({ page }) => {
	await openApp(page)
	const card = await sendInvite(page, `Cancelled: ${title}`, ics('CANCEL', 2))
	await card.getByRole('button', { name: 'Remove from calendar' }).click()
	await expect.poll(() => findEvent(uid)).toBeNull()
	await expect(card).toContainText('Not in your calendar')
})

test('a booking in the text offers "Add to calendar" and saves only when confirmed', async ({ page }, info) => {
	await openApp(page)
	await row(page, 'Your booking LOS-LHR is confirmed').click()
	const hint = page.locator('.tg-card__hint').first()
	await expect(hint).toContainText(/23:15|11:15 PM/)
	await expect(hint).toContainText('Your booking LOS-LHR is confirmed')
	const title = unique('Flight SW 412')
	expect(await findEventBySummary(title)).toBeNull()
	await hint.getByRole('button', { name: 'Add to calendar' }).click()
	const dialog = page.getByRole('dialog', { name: 'Add to calendar' })
	await expect(dialog.getByLabel('Title')).toHaveValue('Your booking LOS-LHR is confirmed')
	await expect(dialog.getByLabel('Starts')).toHaveValue(/-12-14T23:15$/)
	await dialog.getByLabel('Title').fill(title)
	await shot(page, info, 'add-to-calendar')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Added to' })).toBeVisible()
	const stored = await findEventBySummary(title)
	expect(stored).toContain('DTSTART;TZID=')
	expect(stored).toMatch(/DTSTART;TZID=[^:]+:\d{4}1214T231500/)
})

test('schema.org markup gives the flight; a bill with only a due date gives nothing', async ({ page }, info) => {
	const subject = unique('Your e-ticket')
	const markup = {
		'@context': 'http://schema.org', '@type': 'FlightReservation', reservationNumber: 'RXJ34P',
		reservationFor: { '@type': 'Flight', flightNumber: '17', airline: { '@type': 'Airline', iataCode: 'KQ' },
			departureAirport: { '@type': 'Airport', iataCode: 'NBO', name: 'Jomo Kenyatta' }, arrivalAirport: { '@type': 'Airport', iataCode: 'LOS' },
			departureTime: '2027-02-02T07:25:00+03:00', arrivalTime: '2027-02-02T10:55:00+01:00' },
	}
	await deliver({
		fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body: 'Your e-ticket is attached.',
		html: `<html><head><script type="application/ld+json">${JSON.stringify(markup)}</script></head><body><p>Your e-ticket is attached.</p></body></html>`,
	})
	await openApp(page)
	await row(page, subject).click({ timeout: 30_000 })
	await expect(page.locator('.tg-card__hint').first()).toContainText('Flight KQ 17 NBO → LOS')
	await shot(page, info, 'add-to-calendar-markup')
	await row(page, 'Your November electricity bill').click()
	await expect(page.locator('.tg-reader__subject')).toHaveText('Your November electricity bill')
	await expect(page.locator('.tg-card__hint')).toHaveCount(0)
})
