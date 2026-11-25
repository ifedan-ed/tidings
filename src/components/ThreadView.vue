<!--
  The reader: a conversation as a column of messages. The newest and any
  unread messages start open; older ones fold to one line. The toolbar acts
  on the whole conversation; the arrows step through the list.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { AlarmClock, Archive, ArrowLeft, Printer, ChevronDown, ChevronUp, FolderInput, Forward, Mail, MailOpen, OctagonAlert, Reply, ReplyAll, Star, Trash2 } from '@lucide/vue'
import { account, refOf, splitRef, state } from '../mail/state'
import { closeThread, currentRole, moveThreads, threadEmails } from '../mail/store'
import { archive, canSnooze, isThreadFlagged, snooze, snoozing, markJunk, markUnread, selectionPosition, stepSelection, toggleFlag, trash } from '../mail/actions'
import { mailboxLabel, orderMailboxes } from '../mail/mailboxes'
import { replyTo } from '../mail/composer'
import { checkKnown } from '../mail/contacts'
import { useDismiss } from '../composables/outside'
import type { LayoutMode } from '../composables/layout'
import MessageCard from './MessageCard.vue'
import WhenDialog from './WhenDialog.vue'
import { printEmails } from '../mail/print'
import { loadBodies } from '../mail/store'

defineProps<{ layout: LayoutMode }>()

const threadRef = computed(() => state.selectedThread)
const acct = computed(() => (threadRef.value ? splitRef(threadRef.value).acct : ''))
const messages = computed(() => (threadRef.value ? threadEmails(threadRef.value) : []))
const latest = computed(() => messages.value.at(-1))
const subject = computed(() => latest.value?.subject || messages.value[0]?.subject || '(no subject)')
const flagged = computed(() => (threadRef.value ? isThreadFlagged(threadRef.value) : false))
const role = computed(() => currentRole())
const position = computed(() => selectionPosition())
const accountName = computed(() => (state.accounts.length > 1 ? account(acct.value)?.username ?? '' : ''))
const accountHue = computed(() => account(acct.value)?.hue ?? 0)

const scroller = ref<HTMLElement | null>(null)
const expanded = ref(new Set<string>())
watch(threadRef, () => {
	const open = new Set<string>()
	for (const m of messages.value) if (!m.keywords.$seen) open.add(refOf(m))
	if (latest.value) open.add(refOf(latest.value))
	expanded.value = open
	void checkKnown(messages.value.flatMap((m) => m.from ?? []).map((a) => a.email))
	scroller.value?.scrollTo({ top: 0 })
}, { immediate: true })

function toggle(ref: string) {
	const next = new Set(expanded.value)
	if (next.has(ref)) next.delete(ref)
	else next.add(ref)
	expanded.value = next
}
const allOpen = computed(() => messages.value.length > 1 && messages.value.every((m) => expanded.value.has(refOf(m))))
function toggleAll() {
	expanded.value = allOpen.value ? new Set(latest.value ? [refOf(latest.value)] : []) : new Set(messages.value.map(refOf))
}

/** Print the whole conversation; folded messages need their bodies first. */
async function printThread() {
	await loadBodies(messages.value.map(refOf))
	await printEmails(threadEmails(threadRef.value!))
}

const moveOpen = ref(false)
const moveEl = ref<HTMLElement | null>(null)
useDismiss(moveEl, moveOpen)
const targets = computed(() => {
	const here = state.view?.kind === 'mailbox' ? state.view.mailboxId : null
	return orderMailboxes(account(acct.value)?.mailboxes ?? []).filter(({ mailbox }) => mailbox.id !== here)
})
</script>

<template>
	<section class="tg-reader" aria-label="Conversation">
		<template v-if="threadRef && messages.length">
			<header class="tg-reader__bar">
				<button v-if="layout === 'phone'" class="tg-icon-btn" type="button" aria-label="Back" @click="closeThread()"><ArrowLeft :size="20" /></button>
				<div class="tg-reader__tools" role="toolbar" aria-label="Conversation">
					<button v-if="role !== 'archive'" class="tg-icon-btn" type="button" aria-label="Archive" title="Archive (e)" @click="archive(threadRef)"><Archive :size="17" /></button>
					<button class="tg-icon-btn" type="button" aria-label="Delete" title="Delete (#)" @click="trash(threadRef)"><Trash2 :size="17" /></button>
					<button v-if="role !== 'junk'" class="tg-icon-btn" type="button" aria-label="Junk" title="Junk (!)" @click="markJunk(threadRef)"><OctagonAlert :size="17" /></button>
					<button v-if="canSnooze(role)" class="tg-icon-btn" type="button" aria-label="Snooze" title="Snooze (b)" @click="snoozing.thread = threadRef"><AlarmClock :size="17" /></button>
					<button v-if="layout !== 'phone'" class="tg-icon-btn" type="button" aria-label="Print" title="Print" @click="printThread"><Printer :size="17" /></button>
					<div ref="moveEl" class="tg-reader__move">
						<button class="tg-icon-btn" type="button" aria-label="Move to" title="Move to" aria-haspopup="menu" :aria-expanded="moveOpen" @click="moveOpen = !moveOpen"><FolderInput :size="17" /></button>
						<div v-if="moveOpen" class="tg-menu" role="menu">
							<button v-for="{ mailbox, depth } in targets" :key="mailbox.id" type="button" role="menuitem" :style="{ paddingLeft: `${10 + depth * 14}px` }"
								@click="moveOpen = false; moveThreads([threadRef], mailbox.id)">{{ mailboxLabel(mailbox) }}</button>
						</div>
					</div>
					<span class="tg-reader__sep" />
					<button class="tg-icon-btn" type="button" aria-label="Mark as unread" title="Mark as unread (u)" @click="markUnread(threadRef); closeThread()"><Mail :size="17" /></button>
					<button class="tg-icon-btn" :class="{ 'tg-icon-btn--active': flagged }" type="button" aria-label="Star" title="Star (s)" @click="toggleFlag(threadRef)"><Star :size="17" :fill="flagged ? 'currentColor' : 'none'" /></button>
				</div>
				<div v-if="layout !== 'phone' && position" class="tg-reader__nav">
					<span class="tg-reader__pos">{{ position.index + 1 }} / {{ position.count }}</span>
					<button class="tg-icon-btn" type="button" aria-label="Previous" title="Previous (k)" :disabled="position.index === 0" @click="stepSelection(-1)"><ChevronUp :size="18" /></button>
					<button class="tg-icon-btn" type="button" aria-label="Next" title="Next (j)" :disabled="position.index >= position.count - 1" @click="stepSelection(1)"><ChevronDown :size="18" /></button>
				</div>
			</header>
			<div ref="scroller" class="tg-reader__scroll">
				<div class="tg-reader__column">
					<div class="tg-reader__heading">
						<h1 class="tg-reader__subject">{{ subject }}</h1>
						<div class="tg-reader__meta">
							<span v-if="accountName" class="tg-reader__acct"><span class="tg-acct-dot" :style="{ '--h': accountHue }" />{{ accountName }}</span>
							<button v-if="messages.length > 1" type="button" class="tg-reader__expand" @click="toggleAll">
								<MailOpen :size="13" /> {{ allOpen ? 'Collapse' : `${messages.length} messages` }}
							</button>
						</div>
					</div>
					<div class="tg-reader__messages">
						<MessageCard v-for="m in messages" :key="refOf(m)" :email="m" :expanded="expanded.has(refOf(m))" :loading="state.threadLoading" @toggle="toggle(refOf(m))" />
					</div>
					<div v-if="latest" class="tg-reader__reply">
						<button type="button" class="tg-btn" title="Reply (r)" @click="replyTo('reply', latest)"><Reply :size="15" /> Reply</button>
						<button type="button" class="tg-btn" title="Reply all (a)" @click="replyTo('replyAll', latest)"><ReplyAll :size="15" /> Reply all</button>
						<button type="button" class="tg-btn" title="Forward (f)" @click="replyTo('forward', latest)"><Forward :size="15" /> Forward</button>
					</div>
				</div>
			</div>
		</template>
		<div v-else-if="state.selectedThread && state.threadLoading" class="tg-reader__loading" aria-hidden="true">
			<span class="tg-skel" style="width: 46%; height: 18px" />
			<span class="tg-skel" style="width: 30%; height: 12px" />
			<span class="tg-skel" style="width: 82%; height: 12px; margin-top: 18px" />
			<span class="tg-skel" style="width: 76%; height: 12px" />
		</div>
		<div v-else class="tg-empty tg-reader__empty">
			<Mail :size="34" />
			<span>No conversation selected</span>
		</div>
		<WhenDialog v-if="snoozing.thread" title="Snooze until" kind="snooze" action="Snooze" @close="snoozing.thread = null" @pick="(at) => { const t = snoozing.thread!; snoozing.thread = null; void snooze(t, at) }" />
	</section>
</template>

<style scoped>
.tg-reader { display: flex; flex-direction: column; min-width: 0; min-height: 0; height: 100%; background: var(--tg-bg); }
.tg-reader__bar { display: flex; align-items: center; gap: 4px; padding: 0 12px; height: 52px; flex: none; border-bottom: 1px solid var(--tg-hairline); }
.tg-reader__tools { display: flex; align-items: center; gap: 2px; }
.tg-reader__sep { width: 1px; height: 20px; background: var(--tg-hairline); margin: 0 6px; }
.tg-reader__move { position: relative; }
.tg-reader__move .tg-menu { left: 0; right: auto; }
.tg-reader__nav { margin-left: auto; display: flex; align-items: center; gap: 2px; }
.tg-reader__pos { font-size: 12px; color: var(--tg-muted); font-variant-numeric: tabular-nums; margin-right: 6px; }
.tg-reader__scroll { flex: 1; overflow-y: auto; overscroll-behavior: contain; }
.tg-reader__column { max-width: 880px; margin: 0 auto; padding: 22px 32px 48px; }
.tg-reader__heading { margin: 0 0 14px; }
.tg-reader__subject { margin: 0; font-size: 20px; line-height: 1.3; font-weight: 600; letter-spacing: -.012em; overflow-wrap: anywhere; }
.tg-reader__meta { display: flex; align-items: center; flex-wrap: wrap; gap: 14px; margin-top: 6px; font-size: 12.5px; color: var(--tg-muted); }
.tg-reader__meta:empty { display: none; }
.tg-reader__acct { display: inline-flex; align-items: center; gap: 6px; }
.tg-reader__expand { display: inline-flex; align-items: center; gap: 5px; margin: 0; padding: 0; min-height: 0; height: auto; border: 0; background: none; color: var(--tg-muted); font: 12.5px var(--tg-font); cursor: pointer; }
.tg-reader__expand:hover { color: var(--tg-text); }
.tg-reader__messages { border-top: 1px solid var(--tg-hairline); }
.tg-reader__reply { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 20px; }
.tg-reader__loading { display: flex; flex-direction: column; gap: 10px; padding: 32px; }
.tg-reader__empty { height: 100%; }
@media (max-width: 719px) {
	.tg-reader__bar { padding: 0 6px; }
	.tg-reader__tools { margin-left: auto; }
	.tg-reader__column { padding: 14px 14px 40px; }
	.tg-reader__subject { font-size: 19px; }
	.tg-reader__reply .tg-btn { flex: 1; padding: 0 8px; }
}
</style>
