<!--
  A line above a message that is waiting: scheduled to be sent (with
  Cancel, which puts it back into the composer), snoozed (with Unsnooze),
  or brought back because nobody replied.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { AlarmClock, BellRing, Clock, LoaderCircle } from '@lucide/vue'
import type { Email } from '../jmap/types'
import { snoozeOf, unsnooze } from '../mail/actions'
import { editDraft } from '../mail/composer'
import { cancelScheduled, pendingSubmission } from '../mail/outgoing'
import { handleError, threadRefOf } from '../mail/state'
import { mailboxById, refreshAccount } from '../mail/store'
import { whenText } from '../mail/when'

const props = defineProps<{ email: Email }>()

const roles = computed(() => Object.keys(props.email.mailboxIds).map((id) => mailboxById(props.email.acct, id)?.role))
const kind = computed(() => roles.value.includes('scheduled') ? 'scheduled' : roles.value.includes('snoozed') ? 'snoozed' : props.email.keywords.$remind ? 'remind' : null)
const when = ref<string | null>(null)
const submission = ref<string | null>(null)
const jobId = ref<number | null>(null)
const busy = ref(false)

// Keyed by a string: the email object is replaced on every refresh, and
// the line should not flicker back to "Scheduled" each time.
watch(() => `${props.email.acct}:${props.email.id}:${kind.value}`, async () => {
	try {
		if (kind.value === 'scheduled') {
			const sub = await pendingSubmission(props.email.acct, props.email.id)
			submission.value = sub?.id ?? null
			when.value = sub ? whenText(new Date(sub.sendAt)) : null
		} else if (kind.value === 'snoozed') {
			const job = await snoozeOf(props.email.acct, props.email.id)
			jobId.value = job?.id ?? null
			when.value = job ? whenText(job.due * 1000) : null
		}
	} catch (e) {
		handleError(e, props.email.acct, true)
	}
}, { immediate: true })

async function cancel() {
	if (!submission.value) return
	busy.value = true
	try {
		await cancelScheduled(props.email.acct, submission.value, props.email.id)
		editDraft(props.email)
		await refreshAccount(props.email.acct)
	} catch (e) {
		handleError(e, props.email.acct)
	} finally {
		busy.value = false
	}
}

async function wake() {
	busy.value = true
	await unsnooze(props.email.acct, jobId.value, threadRefOf(props.email))
	busy.value = false
}
</script>

<template>
	<div v-if="kind" class="tg-status" :class="`is-${kind}`">
		<template v-if="kind === 'scheduled'">
			<Clock :size="15" />
			<span class="tg-status__text">{{ when ? `Sends ${when}` : 'Scheduled' }}</span>
			<button v-if="submission" type="button" class="tg-btn tg-btn--ghost" :disabled="busy" @click="cancel">
				<LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Cancel send
			</button>
		</template>
		<template v-else-if="kind === 'snoozed'">
			<AlarmClock :size="15" />
			<span class="tg-status__text">{{ when ? `Snoozed until ${when}` : 'Snoozed' }}</span>
			<button type="button" class="tg-btn tg-btn--ghost" :disabled="busy" @click="wake">
				<LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Unsnooze
			</button>
		</template>
		<template v-else>
			<BellRing :size="15" />
			<span class="tg-status__text">No reply yet</span>
		</template>
	</div>
</template>

<style scoped>
.tg-status { display: flex; align-items: center; gap: 10px; min-height: 44px; margin: 0 0 12px; padding: 4px 6px 4px 14px; border-radius: var(--tg-radius); background: var(--tg-soft); color: var(--tg-text); font-size: 13.5px; }
.tg-status > svg { color: var(--tg-primary); flex: none; }
.tg-status__text { flex: 1; min-width: 0; }
.tg-root .tg-status .tg-btn { height: 32px; padding: 0 12px; flex: none; }
</style>
