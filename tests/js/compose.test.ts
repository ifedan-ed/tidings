import { describe, expect, it } from 'vitest'
import { emptyDraft, linksBlock, replyDraft, toEmailCreate } from '../../src/mail/compose'
import type { Email, Identity } from '../../src/jmap/types'

const me: Identity = { id: 'i1', name: 'Me', email: 'me@x.org', replyTo: null }

const original: Email = {
	acct: 'a1', id: 'e1', threadId: 't1', mailboxIds: { inbox: true }, keywords: {}, preview: '', hasAttachment: true, size: 1,
	from: [{ name: 'Ann', email: 'ann@x.org' }],
	to: [{ name: 'Me', email: 'me@x.org' }, { name: 'Bob', email: 'bob@x.org' }],
	cc: [{ name: null, email: 'cy@x.org' }, { name: 'Me again', email: 'ME@x.org' }],
	subject: 'Re: Plans', receivedAt: '2026-11-20T10:00:00Z',
	messageId: ['m1@x'], references: ['m0@x'],
	attachments: [
		{ partId: '3', blobId: 'b3', size: 10, name: 'a.pdf', type: 'application/pdf', disposition: 'attachment', cid: null },
		{ partId: '4', blobId: 'b4', size: 5, name: 'logo.png', type: 'image/png', disposition: 'inline', cid: 'logo' },
	],
}

describe('outgoing email', () => {
	it('builds text and HTML parts, attachments and threading headers', () => {
		const draft = emptyDraft('a1', me)
		draft.to = [{ name: 'Ann', email: 'ann@x.org' }]
		draft.subject = 'Hello'
		draft.html = '<p>Hi</p>'
		draft.text = 'Hi'
		draft.inReplyTo = ['m1@x']
		draft.references = ['m0@x', 'm1@x']
		draft.attachments = [
			{ key: 'a', name: 'a.pdf', type: 'application/pdf', size: 10, blobId: 'b1', mode: 'attach', state: 'ready' },
			{ key: 'b', name: 'big.mov', type: 'video/quicktime', size: 30 * 1024 * 1024, link: 'https://cloud/s/abc', mode: 'link', state: 'ready' },
		]
		const email = toEmailCreate(draft, me, 'drafts', { $draft: true }) as Record<string, any>
		expect(email.mailboxIds).toEqual({ drafts: true })
		expect(email.keywords).toEqual({ $seen: true, $draft: true })
		expect(email.from).toEqual([{ name: 'Me', email: 'me@x.org' }])
		expect(email.attachments).toEqual([{ blobId: 'b1', type: 'application/pdf', name: 'a.pdf', disposition: 'attachment' }])
		expect(email.bodyValues.html.value).toContain('https://cloud/s/abc')
		expect(email.bodyValues.text.value).toContain('big.mov (30 MB): https://cloud/s/abc')
		expect(email.inReplyTo).toEqual(['m1@x'])
		expect(email.references).toEqual(['m0@x', 'm1@x'])
		expect(email.cc).toBeUndefined()
	})
	it('escapes names in the links block', () => {
		const block = linksBlock([{ key: 'k', name: '<x>.txt', type: 't', size: 1, link: 'https://c/s/1', mode: 'link', state: 'ready' }])
		expect(block.html).toContain('&lt;x&gt;.txt')
	})
})

describe('replies', () => {
	it('reply goes to the sender with Re: and threading', () => {
		const d = replyDraft('reply', original, 'Old text', me, ['me@x.org'])
		expect(d.to).toEqual([{ name: 'Ann', email: 'ann@x.org' }])
		expect(d.subject).toBe('Re: Plans')
		expect(d.inReplyTo).toEqual(['m1@x'])
		expect(d.references).toEqual(['m0@x', 'm1@x'])
		expect(d.html).toContain('<blockquote>')
	})
	it('reply all adds everyone except me, without duplicates', () => {
		const d = replyDraft('replyAll', original, '', me, ['me@x.org'])
		expect(d.to.map((a) => a.email)).toEqual(['ann@x.org', 'bob@x.org'])
		expect(d.cc.map((a) => a.email)).toEqual(['cy@x.org'])
	})
	it('replying to my own sent message goes to its recipients, not to me', () => {
		const mine = { ...original, from: [{ name: 'Me', email: 'me@x.org' }], replyTo: null }
		expect(replyDraft('reply', mine, '', me, ['me@x.org']).to.map((a) => a.email)).toEqual(['bob@x.org'])
		const note = { ...mine, to: [{ name: 'Me', email: 'me@x.org' }], cc: [] }
		expect(replyDraft('reply', note, '', me, ['me@x.org']).to.map((a) => a.email)).toEqual(['me@x.org'])
	})
	it('forward keeps real attachments, not inline images', () => {
		const d = replyDraft('forward', original, 'Body', me, ['me@x.org'])
		expect(d.subject).toBe('Fwd: Plans')
		expect(d.to).toEqual([])
		expect(d.attachments.map((a) => a.blobId)).toEqual(['b3'])
		expect(d.html).toContain('Forwarded message')
	})
})
