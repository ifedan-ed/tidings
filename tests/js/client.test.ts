import { afterEach, describe, expect, it, vi } from 'vitest'
import { JmapClient } from '../../src/jmap/client'
import { MethodError, NotConnectedError } from '../../src/jmap/errors'
import type { Session } from '../../src/jmap/types'

const session: Session = {
	capabilities: {}, accounts: { A: { name: 'me', isPersonal: true, isReadOnly: false } },
	primaryAccounts: { 'urn:ietf:params:jmap:mail': 'A' }, username: 'me@x.org',
	apiUrl: 'https://mail/jmap/', downloadUrl: 'https://mail/d/{accountId}/{blobId}/{name}?accept={type}',
	uploadUrl: 'https://mail/u/{accountId}/', eventSourceUrl: 'https://mail/es?types={types}', state: '1',
}

const ok = (body: unknown) => new Response(JSON.stringify(body), { status: 200 })

afterEach(() => vi.unstubAllGlobals())

describe('JmapClient', () => {
	it('sends calls with the bearer token and maps responses by id', async () => {
		const fetchMock = vi.fn(async () => ok({ methodResponses: [['Mailbox/get', { list: [] }, 'm']] }))
		vi.stubGlobal('fetch', fetchMock)
		const c = new JmapClient({ accessToken: 't1', expiresAt: 10_000, session }, async () => { throw new Error('no') }, () => 0)
		const r = await c.request([['Mailbox/get', { accountId: 'A' }, 'm']])
		expect(r.m.name).toBe('Mailbox/get')
		const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit]
		expect(url).toBe('https://mail/jmap/')
		expect(new Headers(init.headers).get('Authorization')).toBe('Bearer t1')
	})
	it('renews the token on 401 and retries once', async () => {
		const fetchMock = vi.fn()
			.mockResolvedValueOnce(new Response('', { status: 401 }))
			.mockResolvedValueOnce(ok({ methodResponses: [['Email/get', { list: [] }, 'e']] }))
		vi.stubGlobal('fetch', fetchMock)
		const source = vi.fn(async () => ({ accessToken: 't2', expiresAt: 10_000, session }))
		const c = new JmapClient({ accessToken: 't1', expiresAt: 10_000, session }, source, () => 0)
		await c.request([['Email/get', {}, 'e']])
		expect(source).toHaveBeenCalledOnce()
		expect(new Headers((fetchMock.mock.calls[1] as any)[1].headers).get('Authorization')).toBe('Bearer t2')
	})
	it('renews ahead of expiry, once for parallel callers', async () => {
		vi.stubGlobal('fetch', vi.fn(async () => ok({ methodResponses: [] })))
		const source = vi.fn(async () => ({ accessToken: 't2', expiresAt: 10_000, session }))
		const c = new JmapClient({ accessToken: 't1', expiresAt: 60, session }, source, () => 0)
		await Promise.all([c.request([]), c.request([]), c.request([])])
		expect(source).toHaveBeenCalledOnce()
	})
	it('reports a lost sign-in as NotConnectedError', async () => {
		vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 401 })))
		const c = new JmapClient({ accessToken: 't1', expiresAt: 10_000, session }, async () => { throw new Error('409') }, () => 0)
		await expect(c.request([])).rejects.toBeInstanceOf(NotConnectedError)
	})
	it('throws method errors unless tolerated', async () => {
		vi.stubGlobal('fetch', vi.fn(async () => ok({ methodResponses: [['error', { type: 'invalidArguments' }, 'q']] })))
		const c = new JmapClient({ accessToken: 't', expiresAt: 10_000, session }, async () => { throw new Error() }, () => 0)
		await expect(c.request([['Email/query', {}, 'q']])).rejects.toBeInstanceOf(MethodError)
		const r = await c.request([['Email/query', {}, 'q']], ['q'])
		expect(r.q.name).toBe('error')
	})
	it('fills download and upload templates', () => {
		const c = new JmapClient({ accessToken: 't', expiresAt: 10_000, session }, async () => { throw new Error() }, () => 0)
		expect(c.downloadUrl('B 1', 'a b.pdf', 'application/pdf')).toBe('https://mail/d/A/B%201/a%20b.pdf?accept=application%2Fpdf')
	})
})
