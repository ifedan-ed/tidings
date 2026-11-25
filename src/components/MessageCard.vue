<!--
  One message inside a conversation. Folded it is a single line with the
  sender, a preview and the date; open it shows the header, the body and
  the attachments. Messages are separated by hairlines, not boxed.
-->
<script setup lang="ts">
import { computed, defineAsyncComponent, ref } from 'vue'
import { Ban, CalendarPlus, ScanSearch, Check, IdCard, Ellipsis, Forward, Mail, MailMinus, Printer, Reply, ReplyAll, Star, UserPlus } from '@lucide/vue'
import { showSuccess } from '../util/toast'
import type { Email } from '../jmap/types'
import { displayName, formatAddress } from '../mail/address'
import { longDate, shortDate } from '../util/format'
import { bodyTextOf, replyTo } from '../mail/composer'
import { readSignature } from '../mail/signature'
import { known, saveContact } from '../mail/contacts'
import { account, handleError, refOf, state, threadRefOf } from '../mail/state'
import { findSimilar, roleMailbox, setKeyword } from '../mail/store'
import { markJunk } from '../mail/actions'
import { useDismiss } from '../composables/outside'
import Avatar from './Avatar.vue'
import MessageFrame from './MessageFrame.vue'
import AttachmentTile from './AttachmentTile.vue'
import InvitationCard from './InvitationCard.vue'
import { calendarPart } from '../mail/invitations'
import { eventHints, type EventHint } from '../mail/eventHints'
const EventDialog = defineAsyncComponent(() => import('./EventDialog.vue'))
const ContactDialog = defineAsyncComponent(() => import('./ContactDialog.vue'))
const MessageStatus = defineAsyncComponent(() => import('./MessageStatus.vue'))
const ConfirmDialog = defineAsyncComponent(() => import('./ConfirmDialog.vue'))
import { unsubscribe, unsubscribeWay } from '../mail/unsubscribe'
import { blockSender, canFilter } from '../mail/filters'
import { printEmails } from '../mail/print'

const props = defineProps<{ email: Email, expanded: boolean, loading: boolean }>()
const emit = defineEmits<{ toggle: [] }>()

const sender = computed(() => props.email.from?.[0])
const recipients = computed(() => [...(props.email.to ?? []), ...(props.email.cc ?? [])])
const toLine = computed(() => {
	const own = new Set([account(props.email.acct)?.username ?? '', ...(account(props.email.acct)?.identities ?? []).map((i) => i.email)].map((s) => s.toLowerCase()))
	return recipients.value.map((a) => (own.has(a.email.toLowerCase()) ? 'me' : displayName(a))).join(', ')
})
const files = computed(() => (props.email.attachments ?? []).filter((p) => p.disposition !== 'inline' || !p.cid))
const flagged = computed(() => !!props.email.keywords.$flagged)
const canSave = computed(() => state.contactsAvailable && !!sender.value && known.get(sender.value.email.toLowerCase()) === false)
const saving = ref(false)

/** Events the message mentions, offered as "Add to calendar" (never added by itself). */
const hints = computed<EventHint[]>(() => {
	const e = props.email
	if (!e.bodyValues || calendarPart(e)) return []
	const value = (parts: typeof e.textBody) => (parts ?? []).map((p) => (p.partId ? e.bodyValues?.[p.partId]?.value ?? '' : '')).join('\n')
	const html = (e.htmlBody ?? []).filter((p) => p.type === 'text/html').map((p) => (p.partId ? e.bodyValues?.[p.partId]?.value ?? '' : '')).join('\n')
	let text = value(e.textBody?.filter((p) => p.type === 'text/plain'))
	if (!text && html) text = new DOMParser().parseFromString(html, 'text/html').body.textContent ?? ''
	const zone = Intl.DateTimeFormat().resolvedOptions().timeZone
	return eventHints(e.subject ?? '', html, text, new Date(e.receivedAt), zone)
})
const adding = ref<EventHint | null>(null)

/** Whether this account sent the message itself. */
const fromMe = computed(() => {
	const a = account(props.email.acct)
	const own = new Set([a?.username ?? '', ...(a?.identities ?? []).map((i) => i.email)].map((x) => x.toLowerCase()))
	return !!sender.value && own.has(sender.value.email.toLowerCase())
})

/** Details in the sender's signature, offered for Contacts (never saved by themselves). */
const signature = computed(() => {
	const e = props.email
	if (!e.bodyValues || !sender.value || !state.contactsAvailable || fromMe.value) return null
	return readSignature(bodyTextOf(e), sender.value)
})

const way = computed(() => (fromMe.value ? null : unsubscribeWay(props.email)))
const unsubscribed = computed(() => !!props.email.keywords.$unsubscribed)
const canBlock = computed(() => !fromMe.value && !!sender.value && canFilter(props.email.acct))
/** The question being asked (unsubscribe, block), if any. */
const asking = ref<{ title: string, text: string, action: string, run: () => Promise<void> } | null>(null)

function askUnsubscribe() {
	const w = way.value
	if (!w || !sender.value) return
	asking.value = {
		title: 'Unsubscribe', text: displayName(sender.value), action: 'Unsubscribe',
		run: async () => {
			try {
				showSuccess(await unsubscribe(props.email, w))
			} catch (e) {
				handleError(e, props.email.acct)
			}
		},
	}
}

function askBlock() {
	const address = sender.value?.email
	if (!address) return
	asking.value = {
		title: 'Block sender', text: address, action: 'Block',
		run: async () => {
			try {
				// The open conversation leaves the view at once, as with Junk.
				if (!props.email.mailboxIds[roleMailbox(props.email.acct, 'junk')?.id ?? '']) markJunk(threadRefOf(props.email))
				await blockSender(props.email.acct, address)
				showSuccess(`Blocked ${address}`)
			} catch (e) {
				handleError(e, props.email.acct)
			}
		},
	}
}
const contactOpen = ref(false)
function hintLabel(h: EventHint): string {
	if (h.allDay) return new Date(`${h.start}T12:00:00Z`).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' })
	const d = new Date(`${h.start}:00Z`)
	return `${d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' })}, ${d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', timeZone: 'UTC' })}`
}
const menuOpen = ref(false)
const moreEl = ref<HTMLElement | null>(null)
useDismiss(moreEl, menuOpen)

async function save() {
	if (!sender.value) return
	saving.value = true
	try {
		await saveContact(sender.value.name ?? '', sender.value.email)
		showSuccess('Saved to Contacts')
	} catch (e) {
		handleError(e)
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<article class="tg-card" :class="{ 'is-expanded': expanded, 'is-unread': !email.keywords.$seen }">
		<header class="tg-card__head" @click="emit('toggle')">
			<Avatar :address="sender" :size="expanded ? 36 : 28" />
			<div class="tg-card__who">
				<div class="tg-card__line">
					<span class="tg-card__name" :title="sender?.email">{{ displayName(sender) }}</span>
					<span v-if="expanded && sender && displayName(sender) !== sender.email" class="tg-card__addr">{{ sender.email }}</span>
					<button v-if="expanded && canSave && !signature" type="button" class="tg-card__save" :disabled="saving" aria-label="Save to Contacts" title="Save to Contacts" @click.stop="save">
						<UserPlus :size="13" />
					</button>
					<Check v-else-if="expanded && sender && known.get(sender.email.toLowerCase()) && !signature" :size="13" class="tg-card__known" aria-label="In Contacts" />
					<button v-if="expanded && way" type="button" class="tg-card__details" :disabled="unsubscribed" @click.stop="askUnsubscribe">
						<MailMinus :size="13" /> {{ unsubscribed ? 'Unsubscribed' : 'Unsubscribe' }}
					</button>
					<button v-if="expanded && signature" type="button" class="tg-card__details" :title="known.get(sender!.email.toLowerCase()) ? 'Update contact from signature' : 'Add to Contacts from signature'" @click.stop="contactOpen = true">
						<IdCard :size="13" /> {{ known.get(sender!.email.toLowerCase()) ? 'Update contact' : 'Contact details' }}
					</button>
				</div>
				<div v-if="expanded" class="tg-card__to" :title="recipients.map(formatAddress).join(', ')">to {{ toLine }}</div>
				<div v-else class="tg-card__preview">{{ email.preview }}</div>
			</div>
			<time class="tg-card__date" :datetime="email.receivedAt" :title="longDate(email.receivedAt)">
				{{ expanded ? longDate(email.receivedAt) : shortDate(email.receivedAt) }}
			</time>
			<div v-if="expanded" class="tg-card__actions" @click.stop>
				<button type="button" class="tg-icon-btn tg-card__star" :class="{ 'tg-icon-btn--active': flagged }" aria-label="Star" title="Star" @click="setKeyword([refOf(email)], '$flagged', !flagged)"><Star :size="16" :fill="flagged ? 'currentColor' : 'none'" /></button>
				<button type="button" class="tg-icon-btn" aria-label="Reply" title="Reply" @click="replyTo('reply', email)"><Reply :size="16" /></button>
				<div ref="moreEl" class="tg-card__more">
					<button type="button" class="tg-icon-btn" aria-label="More" title="More" aria-haspopup="menu" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen"><Ellipsis :size="16" /></button>
					<div v-if="menuOpen" class="tg-menu" role="menu" @click="menuOpen = false">
						<button type="button" role="menuitem" @click="replyTo('replyAll', email)"><ReplyAll :size="15" /> Reply all</button>
						<button type="button" role="menuitem" @click="replyTo('forward', email)"><Forward :size="15" /> Forward</button>
						<button type="button" role="menuitem" @click="setKeyword([refOf(email)], '$seen', false)"><Mail :size="15" /> Mark as unread</button>
						<button type="button" role="menuitem" @click="findSimilar(refOf(email))"><ScanSearch :size="15" /> Similar messages</button>
						<button type="button" role="menuitem" @click="printEmails([email])"><Printer :size="15" /> Print</button>
						<button v-if="way && !unsubscribed" type="button" role="menuitem" @click="askUnsubscribe"><MailMinus :size="15" /> Unsubscribe</button>
						<button v-if="canBlock" type="button" role="menuitem" @click="askBlock"><Ban :size="15" /> Block sender</button>
					</div>
				</div>
			</div>
		</header>
		<div v-if="expanded" class="tg-card__body">
			<div v-if="loading && !email.bodyValues" class="tg-card__loading"><span class="tg-skel" /><span class="tg-skel" /><span class="tg-skel" /></div>
			<MessageStatus v-if="email.bodyValues" :email="email" />
			<InvitationCard v-if="email.bodyValues && calendarPart(email)" :email="email" />
			<div v-for="(h, i) in hints" :key="i" class="tg-card__hint">
				<CalendarPlus :size="14" />
				<span class="tg-card__hinttext"><span class="tg-card__hintwhen">{{ hintLabel(h) }}</span> · {{ h.title }}</span>
				<button type="button" class="tg-btn tg-card__hintadd" @click="adding = h">Add to calendar</button>
			</div>
			<EventDialog v-if="adding" :hint="adding" @close="adding = null" />
			<ConfirmDialog v-if="asking" v-bind="asking" @close="asking = null" />
			<ContactDialog v-if="contactOpen && signature && sender" :email="sender.email" :details="signature" :exists="!!known.get(sender.email.toLowerCase())" @close="contactOpen = false" />
			<MessageFrame v-if="email.bodyValues" :email="email" />
			<div v-if="files.length" class="tg-card__files">
				<AttachmentTile v-for="part in files" :key="part.blobId ?? part.partId ?? ''" :part="part" :acct="email.acct" />
			</div>
		</div>
	</article>
</template>

<style scoped>
.tg-card { border-bottom: 1px solid var(--tg-hairline); }
.tg-card__head { display: flex; align-items: center; gap: 12px; padding: 12px 0; cursor: pointer; min-width: 0; }
.tg-card:not(.is-expanded) .tg-card__head:hover { background: linear-gradient(90deg, transparent, var(--tg-hover) 8%, var(--tg-hover) 92%, transparent); }
.tg-card.is-expanded .tg-card__head { align-items: flex-start; padding: 16px 0 10px; }
.tg-card__who { flex: 1; min-width: 0; }
.tg-card__line { display: flex; align-items: baseline; gap: 8px; min-width: 0; }
.tg-card__name { font-weight: 600; font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tg-card:not(.is-expanded):not(.is-unread) .tg-card__name { font-weight: 500; }
.tg-card__addr { font-size: 12.5px; color: var(--tg-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tg-card__save {
	display: inline-flex; align-items: center; justify-content: center; align-self: center; width: 22px; height: 22px; margin: 0; padding: 0; min-height: 0;
	border-radius: 50%; border: 1px dashed var(--tg-border-strong); background: transparent; color: var(--tg-muted); cursor: pointer; flex: none;
}
.tg-card__save:hover { color: var(--tg-primary); border-color: var(--tg-primary); border-style: solid; }
.tg-card__known { color: var(--tg-success); flex: none; align-self: center; }
.tg-card__details { display: inline-flex; align-items: center; gap: 5px; align-self: center; height: 22px; margin: 0; padding: 0 8px; min-height: 0; border: 1px solid var(--tg-border); border-radius: 11px; background: transparent; color: var(--tg-muted); font: 12px var(--tg-font); cursor: pointer; flex: none; white-space: nowrap; }
.tg-card__details:hover:not([disabled]) { color: var(--tg-primary); border-color: var(--tg-primary); }
.tg-card__details[disabled] { cursor: default; opacity: .7; }
.tg-card__to, .tg-card__preview { font-size: 12.5px; color: var(--tg-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px; }
.tg-card__date { flex: none; font-size: 12px; color: var(--tg-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
.tg-card.is-expanded .tg-card__date { padding-top: 2px; }
.tg-card__actions { display: flex; flex: none; margin: -5px -6px 0 0; }
.tg-card__more { position: relative; }
.tg-card__body { padding: 0 0 20px 48px; }
.tg-card__hint { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; padding: 6px 6px 6px 10px; border-radius: var(--tg-radius); background: var(--tg-hover); font-size: 13px; color: var(--tg-muted); max-width: 640px; }
.tg-card__hinttext { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-card__hintwhen { color: var(--tg-text); font-weight: 500; }
.tg-root .tg-card__hintadd { height: 28px; padding: 0 10px; font-size: 12.5px; flex: none; }
.tg-card__files { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
.tg-card__loading { display: flex; flex-direction: column; gap: 10px; padding: 8px 0; }
.tg-card__loading span { height: 11px; }
.tg-card__loading span:nth-child(2) { width: 80%; }
.tg-card__loading span:nth-child(3) { width: 60%; }
@media (max-width: 900px) {
	.tg-card__body { padding: 0 0 16px; }
	.tg-card.is-expanded .tg-card__date { display: none; }
	/* Room for the name: the address shows on hover via the title, and
	   starring is in the toolbar above. */
	.tg-card__addr, .tg-card__star { display: none; }
	.tg-card__head { gap: 10px; }
}
</style>
