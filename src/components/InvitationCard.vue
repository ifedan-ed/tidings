<!--
  A meeting invitation above the message: what, when (in the viewer's time
  zone), where, who, and clashes with the Nextcloud calendar. Accept,
  Tentative and Decline put the event in the calendar and send the reply
  from this mail account; a cancellation or a reply updates the calendar
  only when its button is pressed.
-->
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { CalendarCheck, CalendarDays, CalendarX, Check, CircleAlert, HelpCircle, LoaderCircle, MapPin, Repeat, TriangleAlert, Users, Video, X } from '@lucide/vue'
import type { Email } from '../jmap/types'
import * as nc from '../api/nextcloud'
import { account, handleError } from '../mail/state'
import { calendarPart, describeRule, describeWhen, readPart, receivingAddresses, sendRaw } from '../mail/invitations'
import { identityFor } from '../mail/outgoing'
import { showError, showSuccess } from '../util/toast'

const props = defineProps<{ email: Email }>()
const invite = ref<nc.Invitation | null>(null)
const ics = ref('')
const failed = ref('')
const busy = ref<string | null>(null)
const calendar = ref('')
const showPeople = ref(false)

async function load() {
	const part = calendarPart(props.email)
	if (!part?.blobId) return
	try {
		ics.value = await readPart(props.email.acct, part)
		invite.value = await nc.inspectInvitation(ics.value, receivingAddresses(props.email.acct))
		calendar.value = invite.value.calendar?.uri ?? invite.value.defaultCalendar ?? ''
	} catch (e) {
		failed.value = nc.messageOf(e)
	}
}
onMounted(load)

const when = computed(() => (invite.value ? describeWhen(invite.value.start, invite.value.end, invite.value.allDay) : ''))
const repeats = computed(() => (invite.value?.rrule ? describeRule(invite.value.rrule) : ''))
const zoneNote = computed(() => {
	const tz = invite.value?.timezone
	const mine = Intl.DateTimeFormat().resolvedOptions().timeZone
	return tz && tz !== mine && !invite.value?.allDay ? `Times in ${mine.replace(/_/g, ' ')}` : ''
})
const status = computed(() => invite.value?.calendar?.myStatus ?? null)
const kind = computed(() => {
	const i = invite.value
	if (!i) return ''
	if (i.method === 'CANCEL') return 'cancel'
	if (i.method === 'REPLY') return 'reply'
	if (i.method === 'REQUEST' && !i.iAmOrganizer) return 'request'
	return 'info'
})
// An organiser raises SEQUENCE when the event itself changes (RFC 5546 2.1.4).
const label = computed(() => ({ request: (invite.value?.sequence ?? 0) > 0 ? 'Updated invitation' : 'Invitation', cancel: 'Cancelled', reply: 'Reply', info: 'Event' } as Record<string, string>)[kind.value] ?? '')
/** For a reply: who answered, and how. */
const answer = computed(() => {
	const a = invite.value?.attendees.find((x) => !x.isMe)
	return a ? `${a.name || a.email}: ${statusWord(a.status)}` : ''
})
const others = computed(() => invite.value?.attendees ?? [])

function statusWord(s: string | null): string {
	return ({ ACCEPTED: 'Accepted', TENTATIVE: 'Maybe', DECLINED: 'Declined', 'NEEDS-ACTION': 'No answer yet', DELEGATED: 'Delegated' } as Record<string, string>)[s ?? ''] ?? (s ?? '')
}

function conflictTime(c: { start: string | null, allDay: boolean }): string {
	if (!c.start) return ''
	return c.allDay ? 'all day' : new Date(c.start).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
}

async function respond(answerValue: 'ACCEPTED' | 'TENTATIVE' | 'DECLINED') {
	const i = invite.value
	if (!i) return
	busy.value = answerValue
	try {
		const acct = props.email.acct
		const identity = identityFor(acct, null)
		const from = (i.attendees.find((a) => a.isMe)?.email) || identity?.email || account(acct)?.username || ''
		const name = account(acct)?.identities.find((x) => x.email.toLowerCase() === from)?.name || identity?.name || ''
		const r = await nc.respondInvitation({ ics: ics.value, addresses: receivingAddresses(acct), from, name, answer: answerValue, calendar: calendar.value })
		await sendRaw(acct, r.message, from)
		showSuccess(`${statusWord(answerValue)} · sent to ${r.to}`)
		invite.value = await nc.inspectInvitation(ics.value, receivingAddresses(acct))
	} catch (e) {
		showError(nc.messageOf(e))
		handleError(e, props.email.acct, true)
	} finally {
		busy.value = null
	}
}

async function applyCancel() {
	busy.value = 'cancel'
	try {
		await nc.cancelInvitation(ics.value)
		showSuccess('Removed from your calendar')
		invite.value = await nc.inspectInvitation(ics.value, receivingAddresses(props.email.acct))
	} catch (e) {
		showError(nc.messageOf(e))
	} finally {
		busy.value = null
	}
}

async function applyReply() {
	busy.value = 'reply'
	try {
		const result = await nc.applyInvitationReply(ics.value)
		showSuccess(result === 'absent' ? 'Not in your calendar' : 'Calendar updated')
	} catch (e) {
		showError(nc.messageOf(e))
	} finally {
		busy.value = null
	}
}
</script>

<template>
	<section v-if="invite || failed" class="tg-invite" :class="`is-${kind}`" aria-label="Invitation">
		<p v-if="failed" class="tg-invite__error"><CircleAlert :size="14" /> {{ failed }}</p>
		<template v-else-if="invite">
			<header class="tg-invite__head">
				<span class="tg-invite__badge"><CalendarX v-if="kind === 'cancel'" :size="18" /><CalendarDays v-else :size="18" /></span>
				<div class="tg-invite__titles">
					<div class="tg-invite__kind">{{ label }}</div>
					<div class="tg-invite__title" :class="{ 'is-cancelled': kind === 'cancel' }">{{ invite.title || '(no title)' }}</div>
				</div>
			</header>
			<div class="tg-invite__facts">
				<div class="tg-invite__fact"><span class="tg-invite__icon"><CalendarDays :size="14" /></span><span class="tg-invite__value">{{ when }}<span v-if="zoneNote" class="tg-invite__note">{{ zoneNote }}</span></span></div>
				<div v-if="repeats || invite.recurrenceId" class="tg-invite__fact"><span class="tg-invite__icon"><Repeat :size="14" /></span><span class="tg-invite__value">{{ invite.recurrenceId ? 'One occurrence of a series' : repeats }}<span v-if="invite.occurrences && !invite.recurrenceId" class="tg-invite__note">{{ invite.occurrences }} changed</span></span></div>
				<div v-if="invite.location" class="tg-invite__fact"><span class="tg-invite__icon"><MapPin :size="14" /></span><span class="tg-invite__value tg-invite__wrap">{{ invite.location }}</span></div>
				<div v-if="invite.url" class="tg-invite__fact"><span class="tg-invite__icon"><Video :size="14" /></span><span class="tg-invite__value"><a :href="invite.url" target="_blank" rel="noopener noreferrer" class="tg-invite__join">Join</a></span></div>
				<div v-if="invite.organizer" class="tg-invite__fact"><span class="tg-invite__icon"><Users :size="14" /></span><span class="tg-invite__value">
					{{ invite.organizer.name || invite.organizer.email }}<span class="tg-invite__note">organiser</span><span class="tg-invite__sep" aria-hidden="true">·</span><button v-if="others.length" type="button" class="tg-invite__people" :aria-expanded="showPeople" @click="showPeople = !showPeople">{{ others.length }} invited</button>
				</span></div>
			</div>
			<ul v-if="showPeople" class="tg-invite__attendees">
				<li v-for="a in others" :key="a.email"><span>{{ a.name || a.email }}<span v-if="a.isMe" class="tg-invite__note">you</span></span><span class="tg-invite__status" :class="`is-${a.status.toLowerCase()}`">{{ statusWord(a.status) }}</span></li>
			</ul>
			<p v-if="invite.conflicts.length && kind === 'request'" class="tg-invite__conflict" role="status">
				<TriangleAlert :size="14" /> Overlaps {{ invite.conflicts.map((c) => `${c.title || '(busy)'} ${conflictTime(c)}`.trim()).join(', ') }}
			</p>
			<p v-if="invite.outdated" class="tg-invite__conflict"><TriangleAlert :size="14" /> A newer version is in your calendar</p>

			<footer v-if="kind === 'request' && !invite.outdated" class="tg-invite__actions">
				<button type="button" class="tg-btn" :class="{ 'is-chosen': status === 'ACCEPTED' }" :disabled="!!busy" @click="respond('ACCEPTED')">
					<LoaderCircle v-if="busy === 'ACCEPTED'" :size="14" class="tg-spin" /><Check v-else :size="14" /> Accept
				</button>
				<button type="button" class="tg-btn" :class="{ 'is-chosen': status === 'TENTATIVE' }" :disabled="!!busy" @click="respond('TENTATIVE')">
					<LoaderCircle v-if="busy === 'TENTATIVE'" :size="14" class="tg-spin" /><HelpCircle v-else :size="14" /> Maybe
				</button>
				<button type="button" class="tg-btn" :class="{ 'is-chosen': status === 'DECLINED' }" :disabled="!!busy" @click="respond('DECLINED')">
					<LoaderCircle v-if="busy === 'DECLINED'" :size="14" class="tg-spin" /><X v-else :size="14" /> Decline
				</button>
				<select v-if="invite.calendars.length > 1 && !invite.calendar" v-model="calendar" class="tg-invite__calendar" aria-label="Calendar">
					<option v-for="c in invite.calendars" :key="c.uri" :value="c.uri">{{ c.name }}</option>
				</select>
				<span v-if="status && status !== 'NEEDS-ACTION'" class="tg-invite__state"><CalendarCheck :size="14" /> {{ statusWord(status) }}</span>
			</footer>
			<footer v-else-if="kind === 'cancel'" class="tg-invite__actions">
				<button v-if="invite.calendar && !invite.outdated" type="button" class="tg-btn" :disabled="!!busy" @click="applyCancel">
					<LoaderCircle v-if="busy === 'cancel'" :size="14" class="tg-spin" /><CalendarX v-else :size="14" /> Remove from calendar
				</button>
				<span v-else class="tg-invite__state">Not in your calendar</span>
			</footer>
			<footer v-else-if="kind === 'reply'" class="tg-invite__actions">
				<span class="tg-invite__state">{{ answer }}</span>
				<button v-if="invite.calendar" type="button" class="tg-btn" :disabled="!!busy" @click="applyReply">
					<LoaderCircle v-if="busy === 'reply'" :size="14" class="tg-spin" /><CalendarCheck v-else :size="14" /> Update calendar
				</button>
			</footer>
		</template>
	</section>
</template>

<style scoped>
.tg-invite { margin: 0 0 16px; border: 1px solid var(--tg-border); border-radius: var(--tg-radius-lg); padding: 14px 16px 12px; background: color-mix(in srgb, var(--tg-primary) 4%, var(--tg-bg)); max-width: 640px; }
.tg-invite.is-cancel { background: color-mix(in srgb, var(--tg-error-bg) 50%, var(--tg-bg)); }
.tg-invite__head { display: flex; align-items: center; gap: 12px; }
.tg-invite__badge { width: 36px; height: 36px; border-radius: 9px; display: flex; align-items: center; justify-content: center; background: var(--tg-primary-soft); color: var(--tg-on-primary-soft); flex: none; }
.tg-invite.is-cancel .tg-invite__badge { background: var(--tg-error-bg); color: var(--tg-error); }
.tg-invite__kind { font-size: 12px; color: var(--tg-muted); }
.tg-invite__title { font-size: 15px; font-weight: 600; overflow-wrap: anywhere; }
.tg-invite__title.is-cancelled { text-decoration: line-through; color: var(--tg-muted); }
.tg-invite__facts { margin: 12px 0 0; display: flex; flex-direction: column; gap: 7px; }
.tg-invite__fact { display: flex; gap: 10px; align-items: flex-start; line-height: 1.45; }
.tg-invite__icon { width: 22px; height: 19px; flex: none; color: var(--tg-muted); display: inline-flex; align-items: center; justify-content: center; }
.tg-invite__icon svg { width: 15px; height: 15px; }
.tg-invite__value { font-size: 13.5px; min-width: 0; }
.tg-invite__sep { margin: 0 6px; color: var(--tg-muted); }
.tg-invite__wrap { white-space: pre-line; overflow-wrap: anywhere; }
.tg-invite__note { margin-left: 8px; font-size: 12px; color: var(--tg-muted); }
.tg-invite__join { color: var(--tg-primary); font-weight: 500; text-decoration: none; }
.tg-invite__join:hover { text-decoration: underline; }
.tg-root .tg-invite__people { margin: 0; padding: 0; min-height: 0; height: auto; border: 0; background: none; color: var(--tg-primary); font: 12.5px var(--tg-font); cursor: pointer; }
.tg-invite__attendees { list-style: none; margin: 8px 0 0 32px; padding: 0; font-size: 13px; }
.tg-invite__attendees li { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; border-bottom: 1px solid var(--tg-hairline); }
.tg-invite__status { color: var(--tg-muted); white-space: nowrap; }
.tg-invite__status.is-accepted { color: var(--tg-success); }
.tg-invite__status.is-declined { color: var(--tg-error); }
.tg-invite__conflict { display: flex; align-items: flex-start; gap: 6px; margin: 10px 0 0; font-size: 12.5px; color: #a15c00; }
body[data-themes*="dark"] .tg-invite__conflict { color: #f0b429; }
.tg-invite__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 14px; }
.tg-root .tg-invite__actions .tg-btn { height: 32px; padding: 0 12px; }
.tg-root .tg-invite__actions .tg-btn.is-chosen { background: var(--tg-primary-soft); color: var(--tg-on-primary-soft); border-color: transparent; }
.tg-invite__calendar { height: 32px; min-height: 0; margin: 0; border-radius: var(--tg-radius); border: 1px solid var(--tg-border); background: var(--tg-bg); color: var(--tg-text); font: 13px var(--tg-font); }
.tg-invite__state { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: var(--tg-muted); }
.tg-invite__error { display: flex; gap: 6px; margin: 0; font-size: 13px; color: var(--tg-error); }
</style>
