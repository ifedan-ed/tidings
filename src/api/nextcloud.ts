/**
 * Calls to the app's own PHP routes. Mail itself goes to the mail servers
 * (see jmap/client.ts); this file is only what needs Nextcloud: the account
 * list and tokens, Contacts, Files and the search-by-meaning proxy.
 */
import axios from '@nextcloud/axios'
import { generateUrl, generateRemoteUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import type { Session } from '../jmap/types'

const url = (path: string) => generateUrl('/apps/tidings' + path)

/** The error message PHP sent, or a generic one. */
export function messageOf(error: unknown): string {
	const data = (error as { response?: { data?: { error?: string } } })?.response?.data
	if (data?.error) return data.error
	if (error instanceof Error) return error.message
	return 'Something went wrong.'
}

export function codeOf(error: unknown): string | undefined {
	return (error as { response?: { data?: { code?: string } } })?.response?.data?.code
}

export type AuthKind = 'oauth' | 'password' | 'token'

/** One account as the server describes it (AccountViews.php). */
export interface AccountInfo {
	id: string
	server: string
	auth: AuthKind
	username: string
	connected: boolean
	error: string
	needsSignIn?: boolean
	session?: Session
	/** OAuth accounts only; proxied accounts have null. */
	token?: { accessToken: string, expiresAt: number } | null
}

export async function fetchAccount(account: string): Promise<AccountInfo> {
	const { data } = await axios.get<AccountInfo>(url('/api/token'), { params: { account } })
	return data
}

/** Where a sign-in for an existing account, or a new one, starts. */
export function connectUrl(options: { account?: string, address?: string } = {}): string {
	const params = new URLSearchParams()
	if (options.account) params.set('account', options.account)
	if (options.address) params.set('address', options.address)
	const query = params.toString()
	return url('/oauth/connect') + (query ? `?${query}` : '')
}

export interface Probe { server: string, loginHint: string, oauth: boolean }

export async function probeServer(address: string): Promise<Probe> {
	const { data } = await axios.get<Probe>(url('/api/accounts/probe'), { params: { address } })
	return data
}

export async function addAccount(body: { address: string, kind: 'password' | 'token', username: string, secret: string }): Promise<AccountInfo> {
	const { data } = await axios.post<{ account: AccountInfo }>(url('/api/accounts'), body)
	return data.account
}

export async function removeAccount(id: string): Promise<void> {
	await axios.delete(url(`/api/accounts/${encodeURIComponent(id)}`))
}

/** Remember the open view so the next page load preloads it. Best effort. */
export function rememberView(view: string): void {
	void axios.put(url('/api/view'), { view }).catch(() => undefined)
}

export interface ContactHit { name: string, email: string }

export async function searchContacts(q: string, signal?: AbortSignal): Promise<ContactHit[]> {
	const { data } = await axios.get<{ contacts: ContactHit[] }>(url('/api/contacts'), { params: { q }, signal })
	return data.contacts
}

export async function lookupContacts(emails: string[]): Promise<Record<string, boolean>> {
	if (emails.length === 0) return {}
	const { data } = await axios.get<{ known: Record<string, boolean> }>(url('/api/contacts/lookup'), { params: { emails: emails.join(',') } })
	return data.known
}

export async function createContact(name: string, email: string): Promise<void> {
	await axios.post(url('/api/contacts'), { name, email })
}

export interface UploadedBlob { blobId: string, name: string, type: string, size: number }

/** Server-side copy of a Nextcloud file into a blob of the given account. */
export async function attachFromFiles(path: string, account: string): Promise<UploadedBlob> {
	const { data } = await axios.post<{ attachment: UploadedBlob }>(url('/api/attachments/from-files'), { path, account })
	return data.attachment
}

export interface ShareLink { url: string, name: string, size: number }

export async function createShareLink(path: string): Promise<ShareLink> {
	const { data } = await axios.post<{ link: ShareLink }>(url('/api/share-links'), { path })
	return data.link
}

/**
 * Upload a local file into the user's "Mail attachments" folder over
 * WebDAV, then share it. Used for files too big to attach.
 */
export async function uploadAndShare(file: File, onProgress?: (fraction: number) => void): Promise<ShareLink> {
	const { data } = await axios.post<{ path: string }>(url('/api/upload-target'), { name: file.name })
	const user = getCurrentUser()?.uid ?? ''
	const davPath = data.path.split('/').map(encodeURIComponent).join('/')
	await axios.put(generateRemoteUrl(`dav/files/${encodeURIComponent(user)}`) + davPath, file, {
		headers: { 'Content-Type': file.type || 'application/octet-stream' },
		onUploadProgress: (e) => { if (e.total && onProgress) onProgress(e.loaded / e.total) },
	})
	return createShareLink(data.path)
}

export interface AccountIndexStatus {
	account: string
	state: 'idle' | 'backfilling' | 'syncing' | 'error'
	indexed: number
	total: number | null
	lastSyncAt: string | null
	error: string | null
}

export interface IndexerStatus {
	accounts: AccountIndexStatus[]
	error: string | null
	model: { name: string, ok: boolean }
	qdrant: { ok: boolean }
}

export interface SemanticStatus {
	available: boolean
	enabled: boolean
	indexer: IndexerStatus | null
	error: string | null
}

export async function semanticStatus(): Promise<SemanticStatus> {
	const { data } = await axios.get<SemanticStatus>(url('/api/semantic'))
	return data
}

export async function setSemantic(enabled: boolean): Promise<SemanticStatus> {
	const { data } = await axios.put<SemanticStatus>(url('/api/semantic'), { enabled })
	return data
}

export interface SemanticHit { account: string, emailId: string, score: number }

export async function semanticSearch(q: string, accounts: string[], signal?: AbortSignal): Promise<SemanticHit[]> {
	const { data } = await axios.get<{ results: SemanticHit[] }>(url('/api/semantic/search'), { params: { q, accounts: accounts.join(','), limit: 40 }, signal })
	return data.results
}

/** Mail like one message, by its own vectors, in the given accounts. */
export async function semanticSimilar(account: string, emailId: string, accounts: string[]): Promise<SemanticHit[]> {
	const { data } = await axios.get<{ results: SemanticHit[] }>(url('/api/semantic/similar'), { params: { account, emailId, accounts: accounts.join(','), limit: 30 } })
	return data.results
}

// ---------------------------------------------------------------------------
// Calendar (CalendarController.php)

export interface CalendarInfo { id: number, uri: string, name: string, color: string }
export interface Attendee { name: string, email: string, status: string, role: string, isMe: boolean }

/** An invitation, as InvitationService::inspect describes it. */
export interface Invitation {
	method: 'REQUEST' | 'CANCEL' | 'REPLY' | 'PUBLISH' | string
	uid: string
	sequence: number
	title: string
	location: string
	description: string
	url: string | null
	/** ISO in UTC for timed events, YYYY-MM-DD for all-day ones. */
	start: string | null
	end: string | null
	allDay: boolean
	timezone: string | null
	rrule: string | null
	recurrenceId: string | null
	occurrences: number
	status: string
	organizer: { name: string, email: string } | null
	attendees: Attendee[]
	myStatus: string | null
	iAmOrganizer: boolean
	calendar: { uri: string, myStatus: string | null, cancelled: boolean } | null
	outdated: boolean
	conflicts: { title: string, start: string | null, allDay: boolean }[]
	calendars: CalendarInfo[]
	defaultCalendar: string | null
}

export async function inspectInvitation(ics: string, addresses: string[]): Promise<Invitation> {
	const { data } = await axios.post<{ invitation: Invitation }>(url('/api/calendar/inspect'), { ics, addresses })
	return data.invitation
}

export async function respondInvitation(body: { ics: string, addresses: string[], from: string, name: string, answer: 'ACCEPTED' | 'TENTATIVE' | 'DECLINED', calendar: string }): Promise<{ message: string, to: string }> {
	const { data } = await axios.post<{ message: string, to: string }>(url('/api/calendar/respond'), body)
	return data
}

export async function cancelInvitation(ics: string): Promise<string> {
	const { data } = await axios.post<{ result: string }>(url('/api/calendar/cancel'), { ics })
	return data.result
}

export async function applyInvitationReply(ics: string): Promise<string> {
	const { data } = await axios.post<{ result: string }>(url('/api/calendar/apply-reply'), { ics })
	return data.result
}

export async function calendars(): Promise<{ calendars: CalendarInfo[], default: string | null }> {
	const { data } = await axios.get<{ calendars: CalendarInfo[], default: string | null }>(url('/api/calendar/calendars'))
	return data
}

export async function createEvent(body: { title: string, start: string, end: string, allDay: boolean, location: string, description: string, timezone: string, calendar: string }): Promise<string> {
	const { data } = await axios.post<{ calendar: string }>(url('/api/calendar/events'), body)
	return data.calendar
}

/** Add or update a contact with details the user confirmed. */
export async function upsertContact(body: { name: string, email: string, phone: string, org: string, title: string, address: string, url: string }): Promise<'created' | 'updated'> {
	const { data } = await axios.put<{ contact: { result: 'created' | 'updated' } }>(url('/api/contacts/card'), body)
	return data.contact.result
}

/** A mail job the server finishes later (see lib/Service/MailJobs.php). */
export interface MailJob { id: number, kind: 'snooze' | 'remind' | 'scheduled', account: string, due: number, data: Record<string, unknown> }

export async function mailJobs(account: string): Promise<MailJob[]> {
	const { data } = await axios.get<{ jobs: MailJob[] }>(url('/api/jobs'), { params: { account } })
	return data.jobs
}

export async function addSnooze(account: string, emailIds: string[], snoozedId: string, until: Date): Promise<MailJob> {
	const { data } = await axios.post<{ job: MailJob }>(url('/api/jobs/snooze'), { account, emailIds, snoozedId, until: Math.floor(until.getTime() / 1000) })
	return data.job
}

export async function addReminder(account: string, emailId: string, until: Date): Promise<MailJob> {
	const { data } = await axios.post<{ job: MailJob }>(url('/api/jobs/remind'), { account, emailId, until: Math.floor(until.getTime() / 1000) })
	return data.job
}

export async function addScheduled(account: string, emailId: string, submissionId: string, sendAt: Date): Promise<MailJob> {
	const { data } = await axios.post<{ job: MailJob }>(url('/api/jobs/scheduled'), { account, emailId, submissionId, sendAt: Math.floor(sendAt.getTime() / 1000) })
	return data.job
}

export async function removeJob(id: number): Promise<void> {
	await axios.delete(url(`/api/jobs/${id}`))
}

export async function runJob(id: number): Promise<void> {
	await axios.post(url(`/api/jobs/${id}/run`))
}

/** RFC 8058 one-click unsubscribe, sent by Nextcloud. */
export async function unsubscribe(link: string): Promise<void> {
	await axios.post(url('/api/unsubscribe'), { url: link })
}
