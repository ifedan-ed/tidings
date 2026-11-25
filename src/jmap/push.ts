/**
 * Keeping an account up to date without reloads.
 *
 * First choice is JMAP push over EventSource (RFC 8620 section 7.3): the
 * server tells us the moment anything changes. The browser's EventSource
 * cannot send an Authorization header, so the stream is read by hand with
 * fetch and the text/event-stream format is parsed here. The stream
 * reconnects with backoff when it drops.
 *
 * Polling is the fallback, and only that: it runs while push is not
 * working (the server offers no push, as for accounts behind the app's
 * proxy, or the stream failed to open twice in a row) and stops as soon as
 * a stream is open again.
 */
import type { JmapClient } from './client'

export type StateChange = Record<string, Record<string, string>>

/** How the account currently learns about changes. */
export type LiveMode = 'push' | 'poll' | 'connecting'

export interface LiveHandle {
	stop(): void
	/** Check now (after the tab comes back, or the network returns). */
	nudge(): void
}

export interface LiveOptions {
	/** Polling interval while push is unavailable. */
	pollMs?: number
	/** Consecutive failures to open the stream before polling starts. */
	failuresBeforePoll?: number
	onMode?: (mode: LiveMode) => void
}

/** Parse complete events out of a buffer; returns the unparsed remainder. */
export function parseEvents(buffer: string, onEvent: (type: string, data: string) => void): string {
	const blocks = buffer.split(/\r?\n\r?\n/)
	const rest = blocks.pop() ?? ''
	for (const block of blocks) {
		let type = 'message'
		const data: string[] = []
		for (const line of block.split(/\r?\n/)) {
			if (line.startsWith(':')) continue
			const colon = line.indexOf(':')
			const field = colon === -1 ? line : line.slice(0, colon)
			const value = colon === -1 ? '' : line.slice(colon + 1).replace(/^ /, '')
			if (field === 'event') type = value
			else if (field === 'data') data.push(value)
		}
		if (data.length) onEvent(type, data.join('\n'))
	}
	return rest
}

/**
 * Follow an account. `onChange` gets the StateChange of a push event, or
 * null for a poll tick, a reconnect or a nudge (meaning "look for changes
 * yourself").
 */
export function startLive(client: JmapClient, types: string[], onChange: (changed: StateChange | null) => void, options: LiveOptions = {}): LiveHandle {
	const pollMs = options.pollMs ?? 30_000
	const failuresBeforePoll = options.failuresBeforePoll ?? 2
	let stopped = false
	let controller: AbortController | null = null
	let pollTimer: ReturnType<typeof setInterval> | null = null
	let mode: LiveMode | null = null

	const setMode = (next: LiveMode) => {
		if (next === mode) return
		mode = next
		options.onMode?.(next)
	}
	const startPolling = () => {
		if (pollTimer || stopped) return
		pollTimer = setInterval(() => onChange(null), pollMs)
		setMode('poll')
	}
	const stopPolling = () => {
		if (pollTimer) clearInterval(pollTimer)
		pollTimer = null
	}

	const pushLoop = async () => {
		let delay = 1000
		let failures = 0
		let first = true
		while (!stopped) {
			controller = new AbortController()
			const target = client.session.eventSourceUrl
				.replace('{types}', types.join(','))
				.replace('{closeafter}', 'no')
				.replace('{ping}', '60')
			let opened = false
			try {
				const response = await client.authorisedFetch(target, {
					method: 'GET',
					headers: { Accept: 'text/event-stream' },
					signal: controller.signal,
				})
				if (!response.ok || !response.body) throw new Error(`HTTP ${response.status}`)
				opened = true
				failures = 0
				delay = 1000
				stopPolling()
				setMode('push')
				// After a gap (not on the very first open), catch up on what
				// changed while there was no stream.
				if (!first) onChange(null)
				first = false
				const reader = response.body.pipeThrough(new TextDecoderStream()).getReader()
				let buffer = ''
				for (;;) {
					const { value, done } = await reader.read()
					if (done) break
					buffer = parseEvents(buffer + value, (type, data) => {
						if (type !== 'state') return
						try {
							const parsed = JSON.parse(data) as { changed?: StateChange }
							if (parsed.changed) onChange(parsed.changed)
						} catch {
							// A malformed event is skipped; the next one carries
							// the full state again.
						}
					})
				}
			} catch {
				if (stopped) return
			}
			if (stopped) return
			first = false
			// A stream that opened and later closed is routine (proxies end
			// long requests); only streams that never open count as failures.
			if (!opened) failures++
			if (failures >= failuresBeforePoll) startPolling()
			else if (!pollTimer) setMode('connecting')
			await new Promise((resolve) => setTimeout(resolve, opened ? 1000 : delay))
			if (!opened) delay = Math.min(delay * 2, 60_000)
		}
	}

	if (client.session.eventSourceUrl) {
		setMode('connecting')
		void pushLoop()
	} else {
		startPolling()
	}

	return {
		stop() {
			stopped = true
			stopPolling()
			controller?.abort()
		},
		nudge() {
			if (!stopped) onChange(null)
		},
	}
}
