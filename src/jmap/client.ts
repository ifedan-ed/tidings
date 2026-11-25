/**
 * A small JMAP client for one account.
 *
 * OAuth accounts ("direct"): the client talks to the mail server straight
 * from the browser. This is the app's speed: no Nextcloud PHP on the path of
 * listing, reading or sending mail, and several method calls per HTTP
 * request. The access token comes from Nextcloud (which keeps the refresh
 * token). When it is about to expire, or the server answers 401, the client
 * asks Nextcloud for a new one and retries the request once.
 *
 * Password and token accounts ("proxied"): the session's URLs point at the
 * app's own JMAP proxy, which adds the secret on the server, so the browser
 * never holds it. Requests carry the Nextcloud CSRF token instead of a
 * bearer token.
 */
import { getRequestToken } from '@nextcloud/auth'
import { NotConnectedError, MethodError, TransportError } from './errors'
import type { Id, Invocation, Session } from './types'

export const USING = [
	'urn:ietf:params:jmap:core',
	'urn:ietf:params:jmap:mail',
	'urn:ietf:params:jmap:submission',
]

/** Used when the server has them; naming an unknown one fails the whole request. */
export const OPTIONAL = ['urn:ietf:params:jmap:vacationresponse', 'urn:ietf:params:jmap:sieve'] as const

export interface TokenSource {
	/** Returns a fresh token (and the session, which may have changed). */
	(): Promise<{ accessToken: string, expiresAt: number, session: Session }>
}

/** Responses keyed by call id. */
export type Responses = Record<string, { name: string, args: Record<string, any> }>

export type AuthMode = 'direct' | 'proxied'

export class JmapClient {
	private token: string
	private expiresAt: number
	private refreshing: Promise<void> | null = null
	private blobUrls = new Map<string, Promise<string>>()
	session: Session

	constructor(
		initial: { accessToken: string, expiresAt: number, session: Session },
		private readonly tokenSource: TokenSource,
		private readonly now: () => number = () => Date.now() / 1000,
		readonly mode: AuthMode = 'direct',
	) {
		this.token = initial.accessToken
		this.expiresAt = initial.expiresAt
		this.session = initial.session
	}

	get accountId(): Id {
		const id = this.session.primaryAccounts['urn:ietf:params:jmap:mail']
		if (!id) throw new TransportError('The mail server session has no mail account.')
		return id
	}

	/** Whether the server offers a capability for the mail account. */
	supports(capability: string): boolean {
		return capability in (this.session.capabilities ?? {})
	}

	/** The bearer token, renewed first if it has less than two minutes left. */
	async bearer(): Promise<string> {
		if (this.mode === 'proxied') return ''
		if (this.expiresAt - this.now() < 120) await this.refresh()
		return this.token
	}

	/** One renewal at a time; concurrent callers wait for the same one. */
	async refresh(): Promise<void> {
		if (!this.refreshing) {
			this.refreshing = (async () => {
				try {
					const fresh = await this.tokenSource()
					this.token = fresh.accessToken
					this.expiresAt = fresh.expiresAt
					this.session = fresh.session
				} finally {
					this.refreshing = null
				}
			})()
		}
		return this.refreshing
	}

	/**
	 * Send method calls in one request. Method-level errors are thrown as
	 * MethodError unless `tolerate` lists that call id.
	 */
	async request(calls: Invocation[], tolerate: string[] = []): Promise<Responses> {
		const using = [...USING, ...OPTIONAL.filter((c) => this.supports(c))]
		const body = JSON.stringify({ using, methodCalls: calls })
		const response = await this.authorisedFetch(this.session.apiUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body,
		})
		if (!response.ok) {
			throw new TransportError(`The mail server answered HTTP ${response.status}.`)
		}
		const json = await response.json() as { methodResponses: [string, Record<string, any>, string][] }
		const out: Responses = {}
		for (const [name, args, id] of json.methodResponses) {
			if (name === 'error' && !tolerate.includes(id)) {
				throw new MethodError(String(args.type), args.description as string | undefined)
			}
			// A call id can appear more than once when a method implicitly
			// triggers another (e.g. EmailSubmission/set -> Email/set).
			out[out[id] ? `${id}:${name}` : id] = { name, args }
		}
		return out
	}

	/** Upload bytes as a blob; returns the blob id. */
	async upload(data: Blob, type: string): Promise<{ blobId: Id, size: number, type: string }> {
		const target = this.session.uploadUrl.replace('{accountId}', encodeURIComponent(this.accountId))
		const response = await this.authorisedFetch(target, {
			method: 'POST',
			headers: { 'Content-Type': type || 'application/octet-stream' },
			body: data,
		})
		if (!response.ok) throw new TransportError(`Upload failed (HTTP ${response.status}).`)
		return await response.json()
	}

	downloadUrl(blobId: Id, name: string, type: string): string {
		return this.session.downloadUrl
			.replace('{accountId}', encodeURIComponent(this.accountId))
			.replace('{blobId}', encodeURIComponent(blobId))
			.replace('{name}', encodeURIComponent(name || 'download'))
			.replace('{type}', encodeURIComponent(type || 'application/octet-stream'))
	}

	/**
	 * Fetch a blob with the bearer token and hand back an object URL. Needed
	 * because <img> and <a download> cannot send an Authorization header.
	 * Cached per blob for the life of the page.
	 */
	/** A small blob as text (a Sieve script, an invitation). Not cached. */
	async blobText(blobId: Id, type = 'text/plain'): Promise<string> {
		const response = await this.authorisedFetch(this.downloadUrl(blobId, 'blob.txt', type), { method: 'GET' })
		if (!response.ok) throw new TransportError(`Download failed (HTTP ${response.status}).`)
		return response.text()
	}

	blobObjectUrl(blobId: Id, name: string, type: string): Promise<string> {
		let cached = this.blobUrls.get(blobId)
		if (!cached) {
			cached = (async () => {
				const response = await this.authorisedFetch(this.downloadUrl(blobId, name, type), { method: 'GET' })
				if (!response.ok) throw new TransportError(`Download failed (HTTP ${response.status}).`)
				return URL.createObjectURL(await response.blob())
			})()
			cached.catch(() => this.blobUrls.delete(blobId))
			this.blobUrls.set(blobId, cached)
		}
		return cached
	}

	/** fetch() with the bearer token; on 401 renews once and retries. */
	async authorisedFetch(input: string, init: RequestInit): Promise<Response> {
		const attempt = async () => {
			const headers = new Headers(init.headers)
			if (this.mode === 'proxied') headers.set('requesttoken', getRequestToken() ?? '')
			else headers.set('Authorization', `Bearer ${await this.bearer()}`)
			try {
				return await fetch(input, { ...init, headers, credentials: this.mode === 'proxied' ? 'same-origin' : 'omit' })
			} catch (e) {
				if ((e as Error)?.name === 'AbortError') throw e
				throw new TransportError('The mail server is not reachable.')
			}
		}
		let response = await attempt()
		if (this.mode === 'proxied') {
			// The proxy answers 409 "not_connected" when the mail server
			// refuses the stored password or token.
			if (response.status === 409) throw new NotConnectedError('The mail server refused the sign-in.')
			return response
		}
		if (response.status === 401) {
			try {
				await this.refresh()
			} catch (e) {
				throw new NotConnectedError('The mail server sign-in has expired.')
			}
			response = await attempt()
			if (response.status === 401) throw new NotConnectedError('The mail server refused the sign-in.')
		}
		return response
	}
}
