import { describe, expect, it } from 'vitest'
import { collapseQuotes, frameDocument, prepareHtml, prepareText } from '../../src/mail/html'

const theme = { text: '#111', muted: '#666', link: '#06c', border: '#ccc', font: 'sans-serif' }

describe('HTML preparation', () => {
	it('removes scripts, handlers, forms and frames', () => {
		const { html } = prepareHtml('<p onclick="x()">Hi</p><script>alert(1)</script><form><input></form><iframe src="https://e.vil"></iframe><img src=x onerror="alert(1)">')
		expect(html).toContain('<p>Hi</p>')
		expect(html).not.toMatch(/script|onclick|onerror|<form|<input|<iframe/)
	})
	it('drops javascript: links and opens others in a new tab', () => {
		const { html } = prepareHtml('<a href="javascript:alert(1)">a</a><a href="https://x.org">b</a>')
		expect(html).not.toContain('javascript:')
		expect(html).toContain('target="_blank"')
		expect(html).toContain('rel="noopener noreferrer"')
	})
	it('flags remote content and keeps styles', () => {
		const out = prepareHtml('<style>p{color:red}</style><img src="https://t.example/pixel.gif"><p>x</p>')
		expect(out.hasRemote).toBe(true)
		expect(out.designed).toBe(true)
		expect(out.html).toContain('<style>')
	})
	it('flags remote CSS backgrounds', () => {
		expect(prepareHtml('<div style="background:url(https://t.example/a.png)">x</div>').hasRemote).toBe(true)
		expect(prepareHtml('<p>plain</p>').hasRemote).toBe(false)
	})
	it('swaps cid: images for object URLs and drops unknown ones', () => {
		const { html } = prepareHtml('<img src="cid:logo@x"><img src="cid:missing">', { 'logo@x': 'blob:https://cloud/1' })
		expect(html).toContain('src="blob:https://cloud/1"')
		expect(html).not.toContain('cid:missing')
	})
	it('refuses SVG data URIs', () => {
		const { html } = prepareHtml('<img src="data:image/svg+xml;base64,PHN2Zz4=">')
		expect(html).not.toContain('svg+xml')
	})
})

describe('plain text', () => {
	it('escapes, links and quotes', () => {
		const { html } = prepareText('Hi <b>\nsee https://x.org/a.\n> quoted\n>> deeper\nme@x.org')
		expect(html).toContain('&lt;b&gt;')
		expect(html).toContain('<a href="https://x.org/a"')
		expect(html).toContain('<a href="mailto:me@x.org">')
		expect(html.match(/<blockquote/g)?.length).toBe(2)
	})
})

describe('quote folding', () => {
	it('folds quoted history after new text', () => {
		const out = collapseQuotes('<p>Thanks!</p><blockquote type="cite"><p>old</p></blockquote>')
		expect(out).toContain('<details class="tq">')
	})
	it('leaves a message that is only a quote', () => {
		expect(collapseQuotes('<blockquote type="cite"><p>old</p></blockquote>')).not.toContain('details')
	})
})

describe('frame document', () => {
	it('blocks remote loads until allowed', () => {
		const body = prepareHtml('<p>x</p>')
		expect(frameDocument(body, theme, false)).toContain("img-src data: blob:;")
		expect(frameDocument(body, theme, true)).toContain('img-src data: blob: https: http:')
		expect(frameDocument(body, theme, false)).toContain("default-src 'none'")
	})
	it('puts designed mail on white and simple mail in theme colours', () => {
		expect(frameDocument(prepareHtml('<table><tr><td>x</td></tr></table>'), theme, false)).toContain('background:#fff')
		expect(frameDocument(prepareHtml('<p>x</p>'), theme, false)).toContain('color:#111;background:transparent')
	})
})
