<!--
  Writing a message. On a desktop it floats bottom-right so the inbox stays
  usable; on a phone it fills the screen. Drafts save themselves a few
  seconds after the last change; Send waits a moment so it can be undone.
-->
<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { showError } from '../util/toast'
import { BellRing, ChevronLeft, CircleAlert, Clock, Cloud, Link, LoaderCircle, Maximize2, Minimize2, Paperclip, RefreshCw, Send, Trash2, X } from '@lucide/vue'
import { composer, sendLater, sendWithUndo } from '../mail/composer'
import { maxSendDelay } from '../mail/outgoing'
import { whenText } from '../mail/when'
import WhenDialog from './WhenDialog.vue'
import { swapSignature } from '../mail/compose'
import { account, errorText, state } from '../mail/state'
import { allIdentities, discardDraft, identityFor, saveDraft } from '../mail/outgoing'
import { addLocalFiles, addNextcloudFiles, attachCap, attachLimits, linkTooBig, retry, switchMode } from '../mail/attachments'
import { fileSize } from '../util/format'
import type { LayoutMode } from '../composables/layout'
import RecipientField from './RecipientField.vue'
import RichEditor from './RichEditor.vue'

const props = defineProps<{ layout: LayoutMode }>()
const draft = reactive(composer.draft)
const showCc = ref(draft.cc.length + draft.bcc.length > 0)
const big = ref(false)
const sending = ref(false)
const saveState = ref<'idle' | 'saving' | 'saved' | 'failed'>(draft.savedId ? 'saved' : 'idle')
const fileInput = ref<HTMLInputElement | null>(null)
/** Bumped to remount the editor with new content (signature swap). */
const editorKey = ref(0)

const uploading = computed(() => draft.attachments.some((a) => a.state === 'uploading'))
const failed = computed(() => draft.attachments.some((a) => a.state === 'error'))
/** Files over a server limit; Send turns them into links. */
const tooBig = computed(() => draft.attachments.filter((a) => a.state === 'tooBig'))
/** The most that can be attached, for the attach buttons' titles. */
const capText = computed(() => {
	const cap = attachCap(attachLimits(draft.account))
	return Number.isFinite(cap) ? ` (up to ${fileSize(cap)})` : ''
})
const recipients = computed(() => draft.to.length + draft.cc.length + draft.bcc.length)
const canSend = computed(() => !sending.value && !uploading.value && !failed.value && recipients.value > 0 && !!draft.account)
const fullscreen = computed(() => props.layout === 'phone' || big.value)
const isEmpty = computed(() => !recipients.value && !draft.subject.trim() && !draft.text.trim() && !draft.attachments.length)

/** From: every identity of every account, grouped by account when there are several. */
const fromGroups = computed(() => {
	const groups = new Map<string, { label: string, options: { value: string, label: string }[] }>()
	for (const { acct, identity } of allIdentities()) {
		const g = groups.get(acct) ?? { label: account(acct)?.username ?? acct, options: [] }
		g.options.push({ value: `${acct}|${identity.id}`, label: identity.name ? `${identity.name} <${identity.email}>` : identity.email })
		groups.set(acct, g)
	}
	return [...groups.values()]
})
const fromValue = computed({
	get: () => `${draft.account}|${identityFor(draft.account, draft.identityId)?.id ?? ''}`,
	set: (value: string) => {
		const [acct, identityId] = value.split('|')
		const before = identityFor(draft.account, draft.identityId)
		draft.account = acct
		draft.identityId = identityId
		const after = identityFor(acct, identityId)
		const html = swapSignature(draft.html, before, after)
		if (html !== draft.html) {
			draft.html = html
			editorKey.value++
		}
	},
})
const fromCount = computed(() => fromGroups.value.reduce((n, g) => n + g.options.length, 0))

function onBody(value: { html: string, text: string }) {
	draft.html = value.html
	draft.text = value.text
}

// Autosave: three seconds after the last change, once there is something.
let timer: ReturnType<typeof setTimeout> | null = null
let saving: Promise<void> | null = null
watch(() => [draft.to, draft.cc, draft.bcc, draft.subject, draft.html, draft.account, draft.identityId, draft.attachments.map((a) => a.state + a.mode)], () => {
	if (timer) clearTimeout(timer)
	timer = setTimeout(() => void persist(), 3000)
}, { deep: true })
onBeforeUnmount(() => { if (timer) clearTimeout(timer) })

async function persist() {
	if (isEmpty.value || sending.value || uploading.value) return
	await saving
	saving = (async () => {
		saveState.value = 'saving'
		try {
			const saved = await saveDraft(draft)
			draft.savedId = saved.id
			draft.savedAccount = saved.acct
			saveState.value = 'saved'
		} catch (e) {
			// Shown in the footer with a retry; sending still works.
			saveState.value = 'failed'
			console.warn('Draft not saved', e)
		}
	})()
	await saving
}

async function close() {
	if (timer) clearTimeout(timer)
	await saving
	if (!isEmpty.value) await persist()
	composer.open = false
}

async function discard() {
	if (timer) clearTimeout(timer)
	await saving
	try {
		await discardDraft(draft)
	} catch (e) {
		showError(errorText(e))
	}
	composer.open = false
}

/** Which time picker is open: Send later or Remind if no reply. */
const picking = ref<'send' | 'remind' | null>(null)
const sendDelay = computed(() => maxSendDelay(draft.account))

/** Too-big files become links, then the draft is saved; false when something failed. */
async function prepare(): Promise<boolean> {
	if (timer) clearTimeout(timer)
	sending.value = true
	try {
		if (tooBig.value.length) await linkTooBig(draft.attachments, draft.account)
		if (draft.attachments.some((a) => a.state === 'error')) return false
		await persist()
		return true
	} finally {
		sending.value = false
	}
}

async function picked(at: Date) {
	const kind = picking.value
	picking.value = null
	if (kind === 'remind') {
		draft.remindAt = at.getTime()
		return
	}
	if (!canSend.value || !(await prepare())) return
	await sendLater(draft, composer.answering, at)
}

async function doSend() {
	if (!canSend.value) return
	// Files over the server's limit go as share links, and the draft is on
	// the server before the Undo pause starts, so nothing is lost if the
	// page closes meanwhile.
	if (await prepare()) sendWithUndo(draft, composer.answering)
}

function onFiles(e: Event) {
	const input = e.target as HTMLInputElement
	if (input.files?.length) addLocalFiles(draft.attachments, input.files, draft.account)
	input.value = ''
}

async function fromNextcloud() {
	let mode: 'attach' | 'link' = 'attach'
	// Nextcloud's file picker is large; load it only when asked for.
	const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
	const picker = getFilePickerBuilder('Attach from Nextcloud')
		.setMultiSelect(true)
		.allowDirectories(false)
		.addButton({ label: 'Share link', callback: () => { mode = 'link' } })
		.addButton({ label: 'Attach', variant: 'primary', callback: () => { mode = 'attach' } })
		.build()
	try {
		const nodes = await picker.pickNodes()
		addNextcloudFiles(draft.attachments, nodes.map((n) => ({ path: n.path, basename: n.basename, size: n.size ?? undefined, mime: n.mime })), mode, draft.account)
	} catch {
		// Closed without picking.
	}
}

function removeAttachment(key: string) {
	const i = draft.attachments.findIndex((a) => a.key === key)
	if (i !== -1) draft.attachments.splice(i, 1)
}

const dragging = ref(false)
function onDrop(e: DragEvent) {
	dragging.value = false
	if (e.dataTransfer?.files.length) addLocalFiles(draft.attachments, e.dataTransfer.files, draft.account)
}

const title = computed(() => draft.subject.trim() || 'New message')

function onKey(e: KeyboardEvent) {
	if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
		e.preventDefault()
		void doSend()
	} else if (e.key === 'Escape' && !(e.target as HTMLElement).closest('.tg-rcpt__menu, .tg-editor__link')) {
		e.preventDefault()
		void close()
	}
}
</script>

<template>
	<div class="tg-compose-layer" :class="{ 'is-full': fullscreen }">
		<div v-if="big && layout !== 'phone'" class="tg-compose-scrim" @click="big = false" />
		<section class="tg-compose" :class="{ 'is-full': fullscreen, 'is-phone': layout === 'phone', 'is-dragging': dragging }" role="dialog" aria-label="New message"
			@keydown="onKey" @dragover.prevent="dragging = true" @dragleave.self="dragging = false" @drop.prevent="onDrop">
			<header class="tg-compose__head">
				<button v-if="layout === 'phone'" type="button" class="tg-icon-btn" aria-label="Close" @click="close"><ChevronLeft :size="20" /></button>
				<h2 class="tg-compose__title">{{ title }}</h2>
				<button v-if="layout !== 'phone'" type="button" class="tg-icon-btn" :aria-label="big ? 'Smaller' : 'Larger'" :title="big ? 'Smaller' : 'Larger'" @click="big = !big">
					<Minimize2 v-if="big" :size="15" /><Maximize2 v-else :size="15" />
				</button>
				<button v-if="layout !== 'phone'" type="button" class="tg-icon-btn" aria-label="Close" title="Close" @click="close"><X :size="17" /></button>
				<button v-else type="button" class="tg-btn tg-btn--primary tg-compose__sendtop" :disabled="!canSend" aria-label="Send" @click="doSend">
					<LoaderCircle v-if="sending" :size="17" class="tg-spin" /><Send v-else :size="17" />
				</button>
			</header>
			<div class="tg-compose__fields">
				<label v-if="fromCount > 1" class="tg-compose__from">
					<span>From</span>
					<select v-model="fromValue" aria-label="From">
						<template v-if="fromGroups.length > 1">
							<optgroup v-for="g in fromGroups" :key="g.label" :label="g.label">
								<option v-for="o in g.options" :key="o.value" :value="o.value">{{ o.label }}</option>
							</optgroup>
						</template>
						<template v-else>
							<option v-for="o in fromGroups[0]?.options ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
						</template>
					</select>
				</label>
				<div class="tg-compose__to">
					<RecipientField v-model="draft.to" label="To" :autofocus="draft.to.length === 0" />
					<button v-if="!showCc" type="button" class="tg-compose__cc" @click="showCc = true">Cc Bcc</button>
				</div>
				<template v-if="showCc">
					<RecipientField v-model="draft.cc" label="Cc" />
					<RecipientField v-model="draft.bcc" label="Bcc" />
				</template>
				<input v-model="draft.subject" class="tg-compose__subject" type="text" placeholder="Subject" aria-label="Subject">
			</div>
			<RichEditor :key="editorKey" class="tg-compose__editor" :initial="draft.html" @change="onBody" />
			<ul v-if="draft.attachments.length" class="tg-compose__files">
				<li v-for="a in draft.attachments" :key="a.key" class="tg-file" :class="[`is-${a.state}`, `is-${a.mode}`]">
					<span class="tg-file__icon">
						<LoaderCircle v-if="a.state === 'uploading'" :size="15" class="tg-spin" />
						<CircleAlert v-else-if="a.state === 'error'" :size="15" />
						<Link v-else-if="a.mode === 'link'" :size="15" />
						<Paperclip v-else :size="15" />
					</span>
					<span class="tg-file__text">
						<span class="tg-file__name" :title="a.error ?? a.name">{{ a.name }}</span>
						<span class="tg-file__meta">
							<template v-if="a.state === 'error'">{{ a.error }}</template>
							<template v-else-if="a.state === 'tooBig'">{{ fileSize(a.size) }} · over the {{ fileSize(a.limit ?? 0) }} limit</template>
							<template v-else>{{ fileSize(a.size) }}<template v-if="a.state === 'uploading' && a.progress !== undefined"> · {{ Math.round(a.progress * 100) }}%</template></template>
						</span>
					</span>
					<button v-if="a.state === 'error'" type="button" class="tg-icon-btn" aria-label="Retry" @click="retry(a, draft.account)"><RefreshCw :size="14" /></button>
					<button v-else-if="a.state === 'tooBig'" type="button" class="tg-btn tg-btn--primary tg-file__link" @click="switchMode(a, draft.account, draft.attachments)">
						<Link :size="13" /> Send as link
					</button>
					<button v-else-if="a.path || a.file" type="button" class="tg-file__mode" :disabled="a.state === 'uploading'"
						:aria-label="a.mode === 'link' ? 'Attach instead' : 'Send as link'" @click="switchMode(a, draft.account, draft.attachments)">
						{{ a.mode === 'link' ? 'Link' : 'Attached' }}
					</button>
					<button type="button" class="tg-icon-btn" :aria-label="`Remove ${a.name}`" @click="removeAttachment(a.key)"><X :size="14" /></button>
				</li>
			</ul>
			<footer class="tg-compose__foot">
				<button v-if="layout !== 'phone'" type="button" class="tg-btn tg-btn--primary tg-compose__send" :disabled="!canSend" title="Send (Ctrl+Enter)" @click="doSend">
					<LoaderCircle v-if="sending" :size="15" class="tg-spin" /><Send v-else :size="15" /> Send
				</button>
				<button v-if="sendDelay > 0" type="button" class="tg-icon-btn" aria-label="Send later" title="Send later" :disabled="!canSend" @click="picking = 'send'"><Clock :size="17" /></button>
				<button type="button" class="tg-icon-btn" :class="{ 'is-on': draft.remindAt }" aria-label="Remind me if no reply" title="Remind me if no reply" @click="picking = 'remind'"><BellRing :size="17" /></button>
				<button type="button" class="tg-icon-btn" aria-label="Attach a file" :title="`Attach a file${capText}`" @click="fileInput?.click()"><Paperclip :size="17" /></button>
				<button type="button" class="tg-btn tg-btn--ghost tg-compose__nc" :title="`Attach or link a file from Nextcloud${capText}`" @click="fromNextcloud"><Cloud :size="16" /> Nextcloud</button>
				<input ref="fileInput" type="file" multiple hidden @change="onFiles">
				<span v-if="draft.remindAt" class="tg-compose__remind">
					<BellRing :size="12" /> {{ whenText(draft.remindAt) }}
					<button type="button" aria-label="No reminder" @click="draft.remindAt = null"><X :size="12" /></button>
				</span>
				<span class="tg-compose__status" :class="{ 'is-error': saveState === 'failed' }" role="status">
					<template v-if="tooBig.length">{{ tooBig.length === 1 ? 'Goes as a link' : `${tooBig.length} go as links` }}</template>
					<template v-else-if="saveState === 'saving'">Saving</template>
					<template v-else-if="saveState === 'saved'">Saved</template>
					<button v-else-if="saveState === 'failed'" type="button" class="tg-compose__retry" @click="persist">Not saved <RefreshCw :size="12" /></button>
				</span>
				<button type="button" class="tg-icon-btn" aria-label="Discard" title="Discard" @click="discard"><Trash2 :size="17" /></button>
			</footer>
			<WhenDialog v-if="picking === 'send'" title="Send later" kind="send" action="Schedule" :max-seconds="sendDelay" @close="picking = null" @pick="picked" />
			<WhenDialog v-else-if="picking === 'remind'" title="Remind me if no reply" kind="remind" action="Set reminder" @close="picking = null" @pick="picked" />
		</section>
	</div>
</template>

<style scoped>
.tg-compose-layer { position: absolute; inset: 0; pointer-events: none; z-index: 50; display: flex; align-items: flex-end; justify-content: flex-end; padding: 0 20px 0 0; }
.tg-compose-layer.is-full { padding: 0; align-items: center; justify-content: center; }
.tg-compose-scrim { position: absolute; inset: 0; background: rgba(0, 0, 0, .28); pointer-events: auto; }
.tg-compose {
	position: relative; pointer-events: auto; display: flex; flex-direction: column;
	width: min(600px, calc(100vw - 40px)); height: min(620px, calc(100% - 20px));
	border-radius: var(--tg-radius-lg) var(--tg-radius-lg) 0 0; background: var(--tg-bg); border: 1px solid var(--tg-border); border-bottom: 0;
	box-shadow: var(--tg-shadow-lg); animation: tg-rise .2s var(--tg-ease);
}
.tg-compose.is-dragging { box-shadow: 0 0 0 2px var(--tg-primary), var(--tg-shadow-lg); }
.tg-compose.is-full { width: min(940px, calc(100% - 48px)); height: calc(100% - 48px); border-radius: var(--tg-radius-lg); border-bottom: 1px solid var(--tg-border); }
.tg-compose.is-phone { width: 100%; height: 100%; border-radius: 0; border: 0; }
/* On a phone the reminder takes its own line under the buttons. */
.tg-compose.is-phone .tg-compose__remind button { margin-left: auto; }
.tg-compose.is-phone .tg-compose__remind { order: 10; flex-basis: 100%; gap: 8px; margin: 4px 0 0; height: 32px; padding: 0 4px 0 12px; }
@keyframes tg-rise { from { transform: translateY(16px); opacity: 0; } }
.tg-compose__head { display: flex; align-items: center; gap: 2px; padding: 8px 8px 6px 18px; }
.tg-compose.is-phone .tg-compose__head { padding: 6px 8px; border-bottom: 1px solid var(--tg-hairline); }
.tg-compose__title { flex: 1; margin: 0; font-size: 14px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-root .tg-compose__sendtop { width: 40px; padding: 0; }
.tg-compose__fields { padding: 0 18px; }
.tg-compose__from { display: flex; align-items: center; gap: 8px; border-bottom: 1px solid var(--tg-hairline); min-height: 40px; font-size: 13.5px; color: var(--tg-muted); }
.tg-compose__from span { width: 44px; flex: none; }
.tg-compose__from select { flex: 1; min-width: 0; margin: 0; border: 0; background: transparent; color: var(--tg-text); font: 13.5px var(--tg-font); height: 34px; box-shadow: none; }
.tg-compose__to { position: relative; }
.tg-compose__cc { position: absolute; right: 0; top: 9px; border: 0; background: transparent; color: var(--tg-muted); font: 500 12.5px var(--tg-font); cursor: pointer; padding: 3px 6px; margin: 0; min-height: 0; border-radius: 6px; }
.tg-compose__cc:hover { color: var(--tg-text); background: var(--tg-hover); }
.tg-compose__subject { width: 100%; height: 42px; min-height: 0; margin: 0; padding: 0; border: 0 !important; border-bottom: 1px solid var(--tg-hairline) !important; border-radius: 0 !important; background: transparent !important; box-shadow: none !important; font: 500 14.5px var(--tg-font); color: var(--tg-text); outline: none; }
.tg-compose__editor { padding: 0 18px; }
.tg-compose__files { list-style: none; margin: 0; padding: 8px 18px; display: flex; flex-wrap: wrap; gap: 6px; max-height: 120px; overflow-y: auto; border-top: 1px solid var(--tg-hairline); }
.tg-file { display: flex; align-items: center; gap: 8px; height: 40px; padding: 0 3px 0 5px; border-radius: var(--tg-radius); border: 1px solid var(--tg-border); max-width: 100%; }
.tg-file__icon { width: 28px; height: 28px; border-radius: 6px; display: flex; align-items: center; justify-content: center; background: var(--tg-soft); color: var(--tg-muted); flex: none; }
.tg-file.is-link .tg-file__icon { color: var(--tg-primary); }
.tg-file.is-error { background: var(--tg-error-bg); border-color: transparent; }
.tg-file.is-tooBig { border-color: color-mix(in srgb, var(--tg-primary) 45%, var(--tg-border)); }
.tg-file.is-tooBig .tg-file__text { max-width: 260px; }
.tg-root .tg-file__link { height: 26px; padding: 0 9px; font-size: 12px; gap: 5px; }
.tg-file.is-error .tg-file__icon { color: var(--tg-error); }
.tg-file__text { display: flex; flex-direction: column; min-width: 0; max-width: 200px; }
.tg-file__name { font-size: 12.5px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-file__meta { font-size: 11px; color: var(--tg-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-file__mode { height: 24px; min-height: 0; margin: 0; padding: 0 8px; border-radius: 5px; border: 1px solid var(--tg-border-strong); background: var(--tg-bg); color: var(--tg-text); font: 500 11.5px var(--tg-font); cursor: pointer; }
.tg-file.is-link .tg-file__mode { border-color: var(--tg-primary); color: var(--tg-primary); }
.tg-root .tg-file .tg-icon-btn { width: 26px; height: 26px; }
.tg-compose__foot { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; padding: 10px 12px 12px 18px; border-top: 1px solid var(--tg-hairline); }
.tg-root .tg-compose__send { height: 34px; padding: 0 16px; margin-right: 4px; }
.tg-root .tg-compose__nc { height: 32px; padding: 0 10px; color: var(--tg-muted); font-weight: 500; }
.tg-root .tg-compose__nc:hover { color: var(--tg-text); }
.tg-compose__remind { display: inline-flex; align-items: center; gap: 4px; height: 24px; padding: 0 2px 0 8px; margin-left: 4px; border-radius: 12px; background: var(--tg-soft); color: var(--tg-text); font-size: 12px; white-space: nowrap; }
.tg-compose__remind button { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; min-height: 0; margin: 0; padding: 0; border: 0; border-radius: 10px; background: transparent; color: var(--tg-muted); cursor: pointer; }
.tg-compose__remind button:hover { background: var(--tg-hover); color: var(--tg-text); }
.tg-root .tg-compose .tg-icon-btn.is-on { color: var(--tg-primary); }
.tg-compose__status { flex: 1; font-size: 12px; color: var(--tg-muted); text-align: right; padding-right: 4px; }
.tg-compose__status.is-error { color: var(--tg-error); }
.tg-compose__retry { display: inline-flex; align-items: center; gap: 4px; margin: 0; padding: 0; min-height: 0; height: auto; border: 0; background: none; color: inherit; font: inherit; cursor: pointer; }
</style>
