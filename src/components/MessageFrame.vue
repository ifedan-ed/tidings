<!--
  The message body in a sandboxed, script-free frame (see mail/html.ts for
  the layers of protection). The frame grows to its content's height, and
  wide newsletters are scaled down to fit instead of scrolling sideways.
-->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ImageOff } from '@lucide/vue'
import type { Email } from '../jmap/types'
import { frameDocument, prepareHtml, prepareText, type FrameTheme } from '../mail/html'
import { client } from '../mail/state'

const props = defineProps<{ email: Email }>()
const frame = ref<HTMLIFrameElement | null>(null)
const height = ref(80)
const allowRemote = ref(false)
const cids = ref<Record<string, string>>({})

/** Inline images (cid:) need an authorised fetch; resolve them to object URLs. */
watch(() => `${props.email.acct}:${props.email.id}`, async () => {
	const parts = (props.email.attachments ?? []).filter((p) => p.cid && p.blobId)
	if (parts.length === 0) return
	const resolved: Record<string, string> = {}
	await Promise.all(parts.map(async (p) => {
		try {
			resolved[p.cid!.replace(/^<|>$/g, '')] = await client(props.email.acct).blobObjectUrl(p.blobId!, p.name ?? 'image', p.type)
		} catch {
			// A missing inline image leaves a gap; the rest still renders.
		}
	}))
	cids.value = resolved
}, { immediate: true })

const body = computed(() => {
	const e = props.email
	const html = e.htmlBody?.find((p) => p.type === 'text/html')
	if (html?.partId && e.bodyValues?.[html.partId]) {
		return prepareHtml(e.bodyValues[html.partId].value, cids.value)
	}
	const text = (e.textBody ?? []).map((p) => (p.partId ? e.bodyValues?.[p.partId]?.value ?? '' : '')).join('\n')
	return prepareText(text || e.preview)
})

function themeColours(): FrameTheme {
	const css = getComputedStyle(document.body)
	const v = (name: string, fallback: string) => css.getPropertyValue(name).trim() || fallback
	return {
		text: v('--color-main-text', '#222'),
		muted: v('--color-text-maxcontrast', '#6b6b6b'),
		link: v('--color-primary-element', '#0b57d0'),
		border: v('--color-border-dark', '#ccc'),
		font: v('--font-face', 'system-ui, sans-serif'),
	}
}

const srcdoc = computed(() => frameDocument(body.value, themeColours(), allowRemote.value))

let resize: ResizeObserver | null = null
let lastWidth = 0

/**
 * Size the frame to its content. Two traps avoided here:
 * - documentElement.scrollHeight is never less than the frame's own height,
 *   so sizing by it can only grow and can feed itself; body.scrollHeight
 *   is the content alone.
 * - Changing the zoom resizes the body, which fires the observer again, so
 *   the zoom is worked out only when the available width changes.
 */
function fit() {
	const el = frame.value
	const doc = el?.contentDocument
	if (!el || !doc?.body) return
	const root = doc.documentElement
	const available = el.clientWidth
	if (available !== lastWidth) {
		lastWidth = available
		root.style.zoom = ''
		const needed = Math.max(doc.body.scrollWidth, root.scrollWidth)
		root.style.zoom = needed > available + 4 ? String(Math.max(0.4, available / needed)) : ''
	}
	const zoom = Number(root.style.zoom || 1)
	const next = Math.ceil(doc.body.scrollHeight * zoom) + 2
	if (Math.abs(next - height.value) > 1) height.value = next
}

function onLoad() {
	resize?.disconnect()
	lastWidth = 0
	const doc = frame.value?.contentDocument
	if (!doc?.body || !frame.value) return
	fit()
	resize = new ResizeObserver(() => fit())
	// The content (images loading, quotes unfolding) and the frame itself
	// (window or pane resized).
	resize.observe(doc.body)
	resize.observe(frame.value)
}
onBeforeUnmount(() => resize?.disconnect())
</script>

<template>
	<div class="tg-frame" :class="{ 'is-designed': body.designed }">
		<div v-if="body.hasRemote && !allowRemote" class="tg-frame__remote">
			<ImageOff :size="15" />
			<span>Images hidden</span>
			<button type="button" class="tg-btn tg-btn--ghost" @click="allowRemote = true">Show</button>
		</div>
		<iframe ref="frame" class="tg-frame__iframe" title="Message"
			sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
			referrerpolicy="no-referrer" :srcdoc="srcdoc" :style="{ height: `${height}px` }" @load="onLoad" />
	</div>
</template>

<style scoped>
.tg-frame { min-width: 0; }
.tg-frame.is-designed .tg-frame__iframe { border-radius: var(--tg-radius); background: #fff; box-shadow: inset 0 0 0 1px var(--tg-border); }
.tg-frame__iframe { display: block; width: 100%; border: 0; background: transparent; color-scheme: normal; }
.tg-frame__remote {
	display: flex; align-items: center; gap: 8px; margin-bottom: 12px; padding: 3px 3px 3px 10px;
	border-radius: var(--tg-radius); background: var(--tg-hover); color: var(--tg-muted); font-size: 12.5px;
}
.tg-root .tg-frame__remote .tg-btn { margin-left: auto; height: 28px; padding: 0 10px; color: var(--tg-primary); }
</style>
