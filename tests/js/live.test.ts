import { afterEach, describe, expect, it, vi } from 'vitest'
import { JmapClient } from '../../src/jmap/client'
import { startLive, type LiveMode } from '../../src/jmap/push'
import type { Session } from '../../src/jmap/types'

const session = (eventSourceUrl: string): Session => ({
	capabilities: {}, accounts: { A: { name: 'me', isPersonal: true, isReadOnly: false } },
	primaryAccounts: { 'urn:ietf:params:jmap:mail': 'A' }, username: 'me@x.org',
	apiUrl: 'https://mail/jmap/', downloadUrl: 'https://mail/d/{accountId}/{blobId}/{name}', uploadUrl: 'https://mail/u/{accountId}/',
	eventSourceUrl, state: '1',
})
const client = (url: string) => new JmapClient({ accessToken: 't', expiresAt: 10_000, session: session(url) }, async () => { throw new Error('no') }, () => 0)

/** A text/event-stream response that sends the given chunks, then stays open. */
function stream(chunks: string[]): Response {
	const body = new ReadableStream<Uint8Array>({
		start(controller) {
			for (const c of chunks) controller.enqueue(new TextEncoder().encode(c))
		},
	})
	return new Response(body, { status: 200, headers: { 'Content-Type': 'text/event-stream' } })
}

afterEach(() => {
	vi.unstubAllGlobals()
	vi.useRealTimers()
})

describe('live updates', () => {
	it('reports push state changes from the stream', async () => {
		vi.stubGlobal('fetch', vi.fn(async () => stream(['event: state\ndata: {"changed":{"A":{"Email":"s2"}}}\n\n'])))
		const changes: unknown[] = []
		const modes: LiveMode[] = []
		const live = startLive(client('https://mail/es?types={types}'), ['Email'], (c) => changes.push(c), { onMode: (m) => modes.push(m) })
		await vi.waitFor(() => expect(changes).toEqual([{ A: { Email: 's2' } }]))
		expect(modes).toEqual(['connecting', 'push'])
		live.stop()
	})
	it('polls when the server offers no push, and only then', async () => {
		vi.useFakeTimers()
		const fetchMock = vi.fn()
		vi.stubGlobal('fetch', fetchMock)
		const ticks: unknown[] = []
		const modes: LiveMode[] = []
		const live = startLive(client(''), ['Email'], (c) => ticks.push(c), { pollMs: 1000, onMode: (m) => modes.push(m) })
		expect(modes).toEqual(['poll'])
		await vi.advanceTimersByTimeAsync(3100)
		expect(ticks).toEqual([null, null, null])
		expect(fetchMock).not.toHaveBeenCalled()
		live.stop()
		await vi.advanceTimersByTimeAsync(3000)
		expect(ticks.length).toBe(3)
	})
	it('falls back to polling after the stream fails to open twice, and stops polling once it opens', async () => {
		vi.useFakeTimers()
		let calls = 0
		vi.stubGlobal('fetch', vi.fn(async () => {
			calls++
			if (calls <= 2) return new Response('', { status: 503 })
			return stream([])
		}))
		const modes: LiveMode[] = []
		const ticks: unknown[] = []
		const live = startLive(client('https://mail/es'), ['Email'], (c) => ticks.push(c), { pollMs: 500, onMode: (m) => modes.push(m) })
		await vi.advanceTimersByTimeAsync(1100) // first retry after 1 s
		expect(modes).toEqual(['connecting', 'poll'])
		await vi.advanceTimersByTimeAsync(2100) // second retry after 2 s; it opens
		expect(modes).toEqual(['connecting', 'poll', 'push'])
		const before = ticks.length
		await vi.advanceTimersByTimeAsync(5000)
		// Only the one catch-up after reconnecting; no more poll ticks.
		expect(ticks.length - before).toBe(0)
		live.stop()
	})
	it('a nudge asks for a check', () => {
		vi.stubGlobal('fetch', vi.fn(async () => stream([])))
		const ticks: unknown[] = []
		const live = startLive(client(''), ['Email'], (c) => ticks.push(c), { pollMs: 60_000 })
		live.nudge()
		expect(ticks).toEqual([null])
		live.stop()
	})
})

describe('proxied accounts', () => {
	it('send the CSRF token, never a bearer token, and map a refused sign-in', async () => {
		document.head.dataset.requesttoken = 'csrf-1'
		const fetchMock = vi.fn()
			.mockResolvedValueOnce(new Response(JSON.stringify({ methodResponses: [] }), { status: 200 }))
			.mockResolvedValueOnce(new Response(JSON.stringify({ code: 'not_connected' }), { status: 409 }))
		vi.stubGlobal('fetch', fetchMock)
		const c = new JmapClient({ accessToken: '', expiresAt: Number.MAX_SAFE_INTEGER, session: { ...session(''), apiUrl: '/apps/tidings/api/accounts/p1/jmap' } }, async () => { throw new Error('no') }, () => 0, 'proxied')
		await c.request([])
		const headers = new Headers((fetchMock.mock.calls[0] as any)[1].headers)
		expect(headers.get('Authorization')).toBeNull()
		expect(headers.get('requesttoken')).toBe('csrf-1')
		expect((fetchMock.mock.calls[0] as any)[1].credentials).toBe('same-origin')
		await expect(c.request([])).rejects.toThrow('refused the sign-in')
	})
})
