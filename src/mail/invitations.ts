/**
 * Meeting invitations in a message: finding the iCalendar part, describing
 * times and repeats for people, and sending the REPLY.
 *
 * The calendar work happens in Nextcloud (CalendarController.php); the
 * reply leaves from the mail account the invitation reached, as a complete
 * iMIP message imported with Email/import and submitted like any mail.
 */
import type { Email, EmailBodyPart } from '../jmap/types'
import { account, client } from './state'
import { identityFor, ownAddresses } from './outgoing'
import { roleMailbox } from './store'

/** The message's iCalendar part, if it has one. */
export function calendarPart(e: Email): EmailBodyPart | null {
	const parts = [...(e.attachments ?? [])]
	return parts.find((p) => /^(text\/calendar|application\/ics)$/i.test(p.type) || /\.ics$/i.test(p.name ?? '')) ?? null
}

/** The part's text, fetched with the account's credentials. */
export async function readPart(acct: string, part: EmailBodyPart): Promise<string> {
	const c = client(acct)
	const url = await c.blobObjectUrl(part.blobId!, part.name ?? 'invite.ics', part.type)
	return (await fetch(url)).text()
}

const DAYS: Record<string, string> = { MO: 'Monday', TU: 'Tuesday', WE: 'Wednesday', TH: 'Thursday', FR: 'Friday', SA: 'Saturday', SU: 'Sunday' }
const ORD: Record<string, string> = { '1': 'first', '2': 'second', '3': 'third', '4': 'fourth', '-1': 'last' }

/**
 * An RRULE in words: "Every week on Tuesday, until 26 Feb 2027".
 * Rules too unusual for a short sentence come back as "Repeats".
 */
export function describeRule(rrule: string, format: (d: Date) => string = (d) => d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })): string {
	const parts = Object.fromEntries(rrule.split(';').map((p) => p.split('=') as [string, string]))
	const interval = Number(parts.INTERVAL ?? 1)
	const unit = ({ DAILY: 'day', WEEKLY: 'week', MONTHLY: 'month', YEARLY: 'year' } as Record<string, string>)[parts.FREQ ?? '']
	if (!unit) return 'Repeats'
	let text = interval === 1 ? `Every ${unit}` : `Every ${interval} ${unit}s`
	if (parts.BYDAY) {
		const days = parts.BYDAY.split(',').map((d) => {
			const m = d.match(/^(-?\d)?([A-Z]{2})$/)
			if (!m) return d
			return (m[1] ? `${ORD[m[1]] ?? m[1]} ` : '') + (DAYS[m[2]] ?? m[2])
		})
		if (parts.BYDAY === 'MO,TU,WE,TH,FR') text = interval === 1 ? 'Every weekday' : `${text} on weekdays`
		else text += ` on ${days.length > 1 ? days.slice(0, -1).join(', ') + ' and ' + days[days.length - 1] : days[0]}`
	}
	if (parts.UNTIL) {
		const m = parts.UNTIL.match(/^(\d{4})(\d{2})(\d{2})/)
		if (m) text += `, until ${format(new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], 12)))}`
	} else if (parts.COUNT) {
		text += `, ${parts.COUNT} times`
	}
	return text
}

/** "Thu 3 Dec 2026, 10:00 – 11:00", in the viewer's time zone; all-day events without times. */
export function describeWhen(start: string | null, end: string | null, allDay: boolean, locale?: string): string {
	if (!start) return ''
	if (allDay) {
		const s = new Date(`${start}T12:00:00Z`)
		const e = end ? new Date(new Date(`${end}T12:00:00Z`).getTime() - 86400000) : s
		const fmt = (d: Date) => d.toLocaleDateString(locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
		return e.getTime() > s.getTime() ? `${fmt(s)} – ${fmt(e)}` : fmt(s)
	}
	const s = new Date(start)
	// A cancellation often carries no end; an end equal to the start says nothing.
	const e = end && new Date(end).getTime() !== s.getTime() ? new Date(end) : null
	const day = (d: Date) => d.toLocaleDateString(locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
	const time = (d: Date) => d.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })
	if (!e) return `${day(s)}, ${time(s)}`
	return day(s) === day(e) ? `${day(s)}, ${time(s)} – ${time(e)}` : `${day(s)}, ${time(s)} – ${day(e)}, ${time(e)}`
}

/**
 * Send a prepared message (the iMIP reply) from an account: upload it,
 * import it into Drafts, submit it, and move it to Sent on success.
 */
export async function sendRaw(acct: string, raw: string, fromAddress: string) {
	const c = client(acct)
	const drafts = roleMailbox(acct, 'drafts')
	const sent = roleMailbox(acct, 'sent')
	if (!drafts || !sent) throw new Error('This mailbox has no Drafts or Sent folder.')
	const identities = account(acct)?.identities ?? []
	const identity = identities.find((i) => i.email.toLowerCase() === fromAddress.toLowerCase()) ?? identityFor(acct, null)
	if (!identity) throw new Error('This mailbox has no sending identity.')
	const blob = await c.upload(new Blob([raw], { type: 'message/rfc822' }), 'message/rfc822')
	const r = await c.request([
		['Email/import', { accountId: c.accountId, emails: { reply: { blobId: blob.blobId, mailboxIds: { [drafts.id]: true }, keywords: { $seen: true, $draft: true } } } }, 'i'],
		['EmailSubmission/set', {
			accountId: c.accountId,
			create: { sub: { identityId: identity.id, emailId: '#reply' } },
			onSuccessUpdateEmail: { '#sub': { [`mailboxIds/${drafts.id}`]: null, [`mailboxIds/${sent.id}`]: true, 'keywords/$draft': null } },
		}, 's'],
	])
	const failed = r.i.args.notCreated?.reply ?? r.s.args.notCreated?.sub
	if (failed) throw new Error(failed.description || failed.type || 'The mail server did not accept the reply.')
}

/** The addresses an account receives at, for matching the invitation's attendees. */
export function receivingAddresses(acct: string): string[] {
	return ownAddresses(acct)
}
