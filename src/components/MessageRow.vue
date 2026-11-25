<!--
  One conversation in the list: who, subject, a line of preview. Weight and
  the dot carry the read state. Hover (or focus) swaps the date for quick
  actions in the same place, so nothing covers the text.
-->
<script setup lang="ts">
import { computed } from 'vue'
import { Archive, CornerUpLeft, Mail, MailOpen, Paperclip, Sparkles, Star, Trash2 } from '@lucide/vue'
import { account, emails, state, threadRefOf } from '../mail/state'
import { currentRole, mailboxById, threadEmails } from '../mail/store'
import { archive, toggleFlag, toggleRead, trash } from '../mail/actions'
import { displayName, namesOf } from '../mail/address'
import { mailboxLabel } from '../mail/mailboxes'
import { shortDate } from '../util/format'

const props = defineProps<{ emailRef: string, selected: boolean, showFolder: boolean, showAccount: boolean, outgoing: boolean, fresh: boolean }>()
const emit = defineEmits<{ open: [] }>()

const email = computed(() => emails.get(props.emailRef))
const threadRef = computed(() => (email.value ? threadRefOf(email.value) : ''))
const members = computed(() => (threadRef.value ? threadEmails(threadRef.value) : []))
const unread = computed(() => members.value.some((e) => !e.keywords.$seen))
const flagged = computed(() => members.value.some((e) => e.keywords.$flagged))
const answered = computed(() => members.value.some((e) => e.keywords.$answered))
const attachment = computed(() => members.value.some((e) => e.hasAttachment))
const count = computed(() => members.value.length)
const who = computed(() => {
	const e = email.value
	if (!e) return ''
	// In Sent and Drafts the other party is the recipient.
	if (props.outgoing) return namesOf(e.to) || '(no recipient)'
	const senders = [...new Map(members.value.flatMap((m) => m.from ?? []).map((a) => [a.email.toLowerCase(), a])).values()]
	return senders.length > 1 ? namesOf(senders.reverse(), 3) : displayName(e.from?.[0])
})
const folders = computed(() => {
	const e = email.value
	if (!props.showFolder || !e) return []
	return Object.keys(e.mailboxIds).map((id) => mailboxById(e.acct, id)).filter((m) => m && m.role !== 'inbox').map((m) => mailboxLabel(m!))
})
const acct = computed(() => (email.value ? account(email.value.acct) : undefined))
const byMeaning = computed(() => state.search.meaning.has(props.emailRef))
const canArchive = computed(() => currentRole() !== 'archive')
</script>

<template>
	<div v-if="email" class="tg-row" role="option" tabindex="0"
		:aria-selected="selected" :class="{ 'is-unread': unread, 'is-selected': selected, 'is-fresh': fresh }"
		@click="emit('open')" @keydown.enter.prevent="emit('open')">
		<span class="tg-row__dot" aria-hidden="true" />
		<div class="tg-row__top">
			<span v-if="showAccount && acct" class="tg-acct-dot tg-row__acct" :style="{ '--h': acct.hue }" :title="acct.username" />
			<span class="tg-row__who">{{ who }}</span>
			<span v-if="count > 1" class="tg-row__count">{{ count }}</span>
			<span class="tg-row__meta">
				<Sparkles v-if="byMeaning" :size="13" class="tg-row__meaning" aria-label="Found by meaning" />
				<Paperclip v-if="attachment" :size="13" aria-label="Has attachments" />
				<Star v-if="flagged" :size="13" class="tg-row__star" aria-label="Starred" />
				<time :datetime="email.receivedAt">{{ shortDate(email.receivedAt) }}</time>
			</span>
			<span class="tg-row__actions" @click.stop>
				<button type="button" class="tg-icon-btn" :aria-label="unread ? 'Mark as read' : 'Mark as unread'" :title="unread ? 'Mark as read' : 'Mark as unread'" @click="toggleRead(threadRef)">
					<MailOpen v-if="unread" :size="15" /><Mail v-else :size="15" />
				</button>
				<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': flagged }" aria-label="Star" title="Star" @click="toggleFlag(threadRef)"><Star :size="15" /></button>
				<button v-if="canArchive" type="button" class="tg-icon-btn" aria-label="Archive" title="Archive" @click="archive(threadRef)"><Archive :size="15" /></button>
				<button type="button" class="tg-icon-btn" aria-label="Delete" title="Delete" @click="trash(threadRef)"><Trash2 :size="15" /></button>
			</span>
		</div>
		<div class="tg-row__subject"><CornerUpLeft v-if="answered && !outgoing" :size="12" class="tg-row__replied" aria-label="Replied" />{{ email.subject || '(no subject)' }}</div>
		<div class="tg-row__preview">
			<span v-for="f in folders" :key="f" class="tg-row__folder">{{ f }}</span>{{ email.preview }}
		</div>
	</div>
</template>

<style scoped>
.tg-row {
	position: relative; display: block; padding: 10px 14px 11px 26px; cursor: pointer;
	border-bottom: 1px solid var(--tg-hairline); outline: none;
	transition: background .1s;
}
.tg-row:hover { background: var(--tg-hover); }
.tg-row:focus-visible { box-shadow: inset 0 0 0 2px var(--tg-primary); }
.tg-row.is-selected { background: var(--tg-selected); }
.tg-row.is-selected::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: var(--tg-primary); }
.tg-row.is-fresh { animation: tg-arrive 2.4s var(--tg-ease); }
@keyframes tg-arrive {
	from { background: color-mix(in srgb, var(--tg-primary) 16%, var(--tg-bg)); }
}
.tg-row__dot {
	position: absolute; left: 11px; top: 17px; width: 7px; height: 7px; border-radius: 50%;
	background: var(--tg-primary); opacity: 0; transform: scale(.4); transition: opacity .15s, transform .15s;
}
.tg-row.is-unread .tg-row__dot { opacity: 1; transform: none; }
.tg-row__top { position: relative; display: flex; align-items: center; gap: 6px; height: 20px; }
.tg-row__acct { width: 7px; height: 7px; }
.tg-row__who { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 14px; font-weight: 400; }
.tg-row.is-unread .tg-row__who { font-weight: 600; }
.tg-row__count { flex: none; font-size: 11.5px; color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-row__meta { margin-left: auto; flex: none; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-row.is-unread .tg-row__meta time { color: var(--tg-text); }
.tg-row__star { color: var(--tg-star); fill: var(--tg-star); }
.tg-row__meaning { color: var(--tg-primary); }
.tg-row__subject { margin-top: 2px; font-size: 13.5px; line-height: 1.35; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-row.is-unread .tg-row__subject { font-weight: 500; }
.tg-row__replied { color: var(--tg-muted); margin-right: 5px; vertical-align: -1px; }
.tg-row__preview {
	margin-top: 2px; font-size: 13px; line-height: 1.4; color: var(--tg-muted);
	overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.tg-row__folder { display: inline-block; margin-right: 6px; padding: 0 6px; border-radius: 4px; font-size: 11.5px; line-height: 17px; background: var(--tg-soft); color: var(--tg-text); }
.tg-row__actions {
	position: absolute; right: -6px; top: -6px; display: flex; padding: 2px; gap: 0;
	border-radius: var(--tg-radius); background: var(--tg-bg); border: 1px solid var(--tg-hairline); box-shadow: var(--tg-shadow);
	opacity: 0; pointer-events: none; transition: opacity .1s;
}
.tg-row__actions .tg-icon-btn { width: 28px; height: 28px; border-radius: 6px; }
@media (hover: hover) {
	.tg-row:hover .tg-row__actions, .tg-row:focus-within .tg-row__actions { opacity: 1; pointer-events: auto; }
	.tg-row:hover .tg-row__meta, .tg-row:focus-within .tg-row__meta { visibility: hidden; }
}
@media (max-width: 719px) {
	.tg-row { padding: 11px 14px 12px 24px; }
	.tg-row__dot { left: 9px; top: 18px; }
	.tg-row__who { font-size: 15px; }
	.tg-row__subject { font-size: 14px; }
	.tg-row__preview { white-space: normal; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
}
</style>
