/**
 * Print a message or a whole conversation: a clean page with the headers
 * and the body of each message, without the app around it. Built as its
 * own document in a hidden frame; remote images stay blocked, as on screen
 * before "Show images"; inline (cid:) pictures are included.
 */
import type { Email } from '../jmap/types'
import { formatAddress } from './address'
import { escapeHtml, prepareHtml, prepareText } from './html'
import { client } from './state'
import { longDate } from '../util/format'

async function inlineImages(e: Email): Promise<Record<string, string>> {
	const out: Record<string, string> = {}
	await Promise.all((e.attachments ?? []).filter((p) => p.cid && p.blobId).map(async (p) => {
		try {
			out[p.cid!.replace(/^<|>$/g, '')] = await client(e.acct).blobObjectUrl(p.blobId!, p.name ?? 'image', p.type)
		} catch {
			// A missing picture leaves a gap.
		}
	}))
	return out
}

function bodyOf(e: Email, cids: Record<string, string>): string {
	const html = e.htmlBody?.find((p) => p.type === 'text/html')
	if (html?.partId && e.bodyValues?.[html.partId]) return prepareHtml(e.bodyValues[html.partId].value, cids).html
	const text = (e.textBody ?? []).map((p) => (p.partId ? e.bodyValues?.[p.partId]?.value ?? '' : '')).join('\n')
	return prepareText(text || e.preview).html
}

/** The printable document for these messages (exported for tests). */
export function printDocument(subject: string, parts: { email: Email, body: string }[]): string {
	const line = (label: string, value: string) => value ? `<tr><th>${label}</th><td>${escapeHtml(value)}</td></tr>` : ''
	const list = (a: Email['to']) => (a ?? []).map(formatAddress).join(', ')
	const messages = parts.map(({ email: e, body }) => {
		const files = (e.attachments ?? []).filter((a) => !a.cid && a.name).map((a) => escapeHtml(a.name!))
		return `<section class="msg"><table class="head">${line('From', list(e.from))}${line('To', list(e.to))}${line('Cc', list(e.cc ?? null))}${line('Date', longDate(e.sentAt ?? e.receivedAt))}</table>`
			+ `<div class="body">${body}</div>${files.length ? `<p class="files">${files.join(' · ')}</p>` : ''}</section>`
	}).join('')
	return `<!doctype html><html><head><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data: blob:; style-src 'unsafe-inline'">
<title>${escapeHtml(subject)}</title>
<style>
body{font:11pt/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:#000;margin:0}
h1{font-size:16pt;margin:0 0 12pt}
.msg{padding:10pt 0;border-top:1px solid #999}
.msg+.msg{break-before:auto}
.head{border-collapse:collapse;margin:0 0 8pt;font-size:9.5pt}
.head th{text-align:left;font-weight:600;padding:0 10pt 0 0;vertical-align:top;color:#444}
.head td{padding:0}
.body{overflow-wrap:anywhere}
.body img{max-width:100%;height:auto}
.body table{max-width:100%}
.body pre,.body .plain{white-space:pre-wrap;font:inherit;margin:0}
.body blockquote{margin:6pt 0;padding:0 0 0 10pt;border-left:2px solid #999;color:#444}
details.tq>summary{display:none}
.files{font-size:9.5pt;color:#444}
</style></head><body><h1>${escapeHtml(subject)}</h1>${messages}</body></html>`
}

/** Print these messages (oldest first) with the browser's print dialog. */
export async function printEmails(emails: Email[]) {
	const parts = await Promise.all(emails.map(async (email) => ({ email, body: bodyOf(email, await inlineImages(email)) })))
	const subject = emails.at(-1)?.subject || emails[0]?.subject || '(no subject)'
	// One hidden frame, replaced by the next print: removing it right after
	// print() would cut the job short in some browsers.
	document.getElementById('tg-print')?.remove()
	const frame = document.createElement('iframe')
	frame.id = 'tg-print'
	frame.setAttribute('aria-hidden', 'true')
	frame.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0'
	frame.srcdoc = printDocument(subject, parts)
	frame.addEventListener('load', () => {
		frame.contentWindow?.focus()
		frame.contentWindow?.print()
	}, { once: true })
	document.body.appendChild(frame)
}
