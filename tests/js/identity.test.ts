import { describe, expect, it } from 'vitest'
import { pickIdentity, replyDraft, signatureHtml, swapSignature } from '../../src/mail/compose'
import type { Email, Identity } from '../../src/jmap/types'

const main: Identity = { id: 'i1', name: 'Dan', email: 'dan@x.org', replyTo: null, textSignature: 'Dan\nx.org' }
const alias: Identity = { id: 'i2', name: 'Sales', email: 'sales@x.org', replyTo: null, htmlSignature: '<b>Sales team</b>' }
const plain: Identity = { id: 'i3', name: '', email: 'other@x.org', replyTo: null }

const mail = (to: string): Email => ({
	acct: 'a1', id: 'e1', threadId: 't1', mailboxIds: {}, keywords: {}, preview: '', hasAttachment: false, size: 1,
	from: [{ name: 'Ann', email: 'ann@y.org' }], to: [{ name: null, email: to }], subject: 'Hi', receivedAt: '2026-11-20T10:00:00Z',
})

describe('identities', () => {
	it('answers from the address the mail was sent to', () => {
		expect(pickIdentity([main, alias], mail('SALES@x.org'), 'dan@x.org')?.id).toBe('i2')
	})
	it('falls back to the account address, then the first identity', () => {
		expect(pickIdentity([alias, main], mail('nobody@x.org'), 'dan@x.org')?.id).toBe('i1')
		expect(pickIdentity([alias, main], null, 'someone@else')?.id).toBe('i2')
		expect(pickIdentity([], null, 'x')).toBeNull()
	})
})

describe('signatures', () => {
	it('text signatures are escaped and keep their lines', () => {
		expect(signatureHtml(main)).toBe('<p>-- <br>Dan<br>x.org</p>')
		expect(signatureHtml({ ...main, textSignature: '<script>' })).toContain('&lt;script&gt;')
		expect(signatureHtml(plain)).toBe('')
	})
	it('a reply puts the signature above the quote', () => {
		const d = replyDraft('reply', mail('dan@x.org'), 'Old text', main, ['dan@x.org'])
		expect(d.html.indexOf('-- <br>Dan')).toBeLessThan(d.html.indexOf('wrote:'))
		expect(d.account).toBe('a1')
	})
	it('changing From swaps the signature in place', () => {
		const d = replyDraft('reply', mail('dan@x.org'), 'Old text', main, ['dan@x.org'])
		const swapped = swapSignature(d.html, main, alias)
		expect(swapped).toContain('<b>Sales team</b>')
		expect(swapped).not.toContain('-- <br>Dan')
		expect(swapped.indexOf('Sales team')).toBeLessThan(swapped.indexOf('wrote:'))
		// To an identity without one, the old signature just goes.
		expect(swapSignature(swapped, alias, plain)).not.toContain('Sales team')
	})
	it('adds a signature before the quote when there was none', () => {
		const d = replyDraft('reply', mail('dan@x.org'), 'Old', plain, [])
		const html = swapSignature(d.html, plain, main)
		expect(html.indexOf('-- <br>Dan')).toBeLessThan(html.indexOf('wrote:'))
	})
	it('forwarded attachments remember their account', () => {
		const m = { ...mail('dan@x.org'), attachments: [{ partId: '2', blobId: 'b2', size: 3, name: 'a.pdf', type: 'application/pdf', disposition: 'attachment', cid: null }] }
		expect(replyDraft('forward', m, '', main, []).attachments[0].acct).toBe('a1')
	})
})
