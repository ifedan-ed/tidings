import { describe, expect, it } from 'vitest'
import { eventHints, fromMarkup, fromText } from '../../src/mail/eventHints'

const received = new Date('2026-11-23T10:00:00Z') // a Monday
const tz = 'Africa/Lagos' // UTC+1, no DST

describe('events in the text', () => {
	it('a date and a time in one sentence', () => {
		const [h] = fromText('Your booking LOS-LHR is confirmed', 'Flight SW 412 departs Lagos at 23:15 on 14 December and lands at 05:40.', received, tz)
		expect(h).toMatchObject({ title: 'Your booking LOS-LHR is confirmed', start: '2026-12-14T23:15', end: '2026-12-15T00:15', source: 'text' })
	})
	it('weekdays are the next one after the message', () => {
		const [h] = fromText('Appointment on Thursday at 10:30', 'Please arrive 15 minutes early.', received, tz)
		expect(h.start).toBe('2026-11-26T10:30')
	})
	it('12-hour times and month-first dates', () => {
		expect(fromText('Dinner', 'See you December 3rd at 7.30 pm!', received, tz)[0].start).toBe('2026-12-03T19:30')
		expect(fromText('Call', 'Can we talk tomorrow at 9am?', received, tz)[0].start).toBe('2026-11-24T09:00')
		expect(fromText('Plan', 'Kick-off 2027-01-12 14:00 in the main hall.', received, tz)[0].start).toBe('2027-01-12T14:00')
	})
	it('a date without a year in the past of this year means next year', () => {
		expect(fromText('Party', 'The party is on 10 January at 18:00.', received, tz)[0].start).toBe('2027-01-10T18:00')
	})
	it('no false events', () => {
		const quiet = [
			// A date without a time.
			'Payment is due by 5 December.',
			// A time without a date.
			'The shop opens at 9:00 every day.',
			// Numbers that are not times.
			'Your order 2026-114 contains 3 items costing 48,230.',
			// Ambiguous numeric dates are not read.
			'Meeting 03/04 at 10:00.',
			// A date in the past, stated with its year.
			'Last year on 3 March 2025 at 10:00 we met.',
		]
		for (const text of quiet) expect(fromText('Hello', text, received, tz), text).toEqual([])
	})
	it('quoted history is ignored', () => {
		const text = 'Thanks, works for me.\n\nOn Mon, 23 Nov 2026, Ann wrote:\n> Shall we meet on 30 November at 15:00?'
		expect(fromText('Re: Meeting', text, received, tz)).toEqual([])
	})
})

describe('schema.org markup', () => {
	const ld = (json: unknown) => `<html><head><script type="application/ld+json">${JSON.stringify(json)}</script></head><body>Hi</body></html>`
	it('a flight with times in UTC becomes local wall time', () => {
		const [h] = fromMarkup(ld({
			'@context': 'http://schema.org', '@type': 'FlightReservation', reservationNumber: 'RXJ34P',
			reservationFor: { '@type': 'Flight', flightNumber: '412', airline: { '@type': 'Airline', iataCode: 'SW' },
				departureAirport: { '@type': 'Airport', iataCode: 'LOS', name: 'Murtala Muhammed' }, arrivalAirport: { '@type': 'Airport', iataCode: 'LHR' },
				departureTime: '2026-12-14T22:15:00Z', arrivalTime: '2026-12-15T05:40:00+00:00' },
		}), tz)
		expect(h).toMatchObject({ title: 'Flight SW 412 LOS → LHR', start: '2026-12-14T23:15', end: '2026-12-15T06:40', location: 'Murtala Muhammed', source: 'markup' })
	})
	it('a hotel gives check-in and check-out; @graph and arrays are read', () => {
		const hints = fromMarkup(ld({ '@graph': [{ '@type': 'LodgingReservation', checkinTime: '2026-12-15T15:00:00+01:00', checkoutTime: '2026-12-18T11:00:00+01:00', reservationFor: { '@type': 'LodgingBusiness', name: 'Harbour View Hotel', address: { streetAddress: '1 Marina', addressLocality: 'Lagos' } } }] }), tz)
		expect(hints.map((h) => h.title)).toEqual(['Harbour View Hotel check-in', 'Harbour View Hotel check-out'])
		expect(hints[0].location).toBe('Harbour View Hotel, 1 Marina, Lagos')
	})
	it('markup wins over the text; broken markup is ignored', () => {
		const html = ld({ '@type': 'EventReservation', reservationFor: { '@type': 'Event', name: 'Jazz night', startDate: '2026-12-05T20:00:00+01:00', location: { name: 'Terra Kulture' } } })
		expect(eventHints('Tickets', html, 'Doors open on 5 December at 19:00.', received, tz).map((h) => h.title)).toEqual(['Jazz night'])
		expect(fromMarkup('<script type="application/ld+json">{broken</script>', tz)).toEqual([])
	})
})
