<!--
  Out-of-office for one account: on or off, optional first and last day,
  subject and message. The mail server sends the replies (once per sender).
-->
<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { CircleAlert, LoaderCircle } from '@lucide/vue'
import { readFilters, saveVacation } from '../mail/filters'
import { errorText } from '../mail/state'
import { showSuccess } from '../util/toast'

const props = defineProps<{ acct: string }>()
const emit = defineEmits<{ done: [] }>()

const loading = ref(true)
const busy = ref(false)
const error = ref('')
const form = reactive({ on: false, first: '', last: '', subject: '', text: '' })

/** A YYYY-MM-DD date in the viewer's zone, from a UTC date-time. */
const day = (iso: string | null) => {
	if (!iso) return ''
	const d = new Date(iso)
	const p = (n: number) => String(n).padStart(2, '0')
	return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}
/** Start of a local day as UTC; the last day runs to its end. */
const startOf = (ymd: string, plusDays = 0) => {
	const [y, m, d] = ymd.split('-').map(Number)
	return new Date(y, m - 1, d + plusDays).toISOString().replace(/\.\d{3}Z$/, 'Z')
}

onMounted(async () => {
	try {
		const { vacation } = await readFilters(props.acct)
		if (vacation) {
			form.on = vacation.isEnabled
			form.first = day(vacation.fromDate)
			// toDate is the first moment after the absence.
			form.last = vacation.toDate ? day(new Date(new Date(vacation.toDate).getTime() - 1000).toISOString()) : ''
			form.subject = vacation.subject ?? ''
			form.text = vacation.textBody ?? ''
		}
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})

async function save() {
	if (form.first && form.last && form.last < form.first) {
		error.value = 'The last day is before the first.'
		return
	}
	busy.value = true
	error.value = ''
	try {
		await saveVacation(props.acct, {
			isEnabled: form.on,
			fromDate: form.first ? startOf(form.first) : null,
			toDate: form.last ? startOf(form.last, 1) : null,
			subject: form.subject.trim() || null,
			textBody: form.text.trim() || null,
		})
		showSuccess(form.on ? 'Out of office is on' : 'Out of office is off')
		emit('done')
	} catch (e) {
		error.value = errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<div v-if="loading" class="tg-panel__loading"><LoaderCircle :size="18" class="tg-spin" /></div>
	<form v-else class="tg-panel" @submit.prevent="save">
		<label class="tg-panel__switch">
			<span>Out of office</span>
			<button type="button" role="switch" class="tg-switch" :aria-checked="form.on" aria-label="Out of office" @click="form.on = !form.on"><span class="tg-switch__knob" /></button>
		</label>
		<div class="tg-panel__row">
			<label class="tg-field"><span>First day</span><input v-model="form.first" class="tg-input" type="date"></label>
			<label class="tg-field"><span>Last day</span><input v-model="form.last" class="tg-input" type="date" :min="form.first || undefined"></label>
		</div>
		<label class="tg-field"><span>Subject</span><input v-model="form.subject" class="tg-input" type="text" placeholder="Out of office"></label>
		<label class="tg-field"><span>Message</span><textarea v-model="form.text" class="tg-input tg-panel__text" rows="6" /></label>
		<p v-if="error" class="tg-panel__error" role="alert"><CircleAlert :size="14" /> {{ error }}</p>
		<div class="tg-panel__actions">
			<button type="button" class="tg-btn tg-btn--ghost" @click="emit('done')">Cancel</button>
			<button type="submit" class="tg-btn tg-btn--primary" :disabled="busy || (form.on && !form.text.trim())"><LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Save</button>
		</div>
	</form>
</template>
