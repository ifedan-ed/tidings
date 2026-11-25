<!--
  "Add to calendar": a pre-filled event the user checks and saves. Nothing
  is added until Save is pressed.
-->
<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { CircleAlert, LoaderCircle } from '@lucide/vue'
import * as nc from '../api/nextcloud'
import type { EventHint } from '../mail/eventHints'
import { showSuccess } from '../util/toast'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ hint: EventHint }>()
const emit = defineEmits<{ close: [] }>()

const form = reactive({
	title: props.hint.title,
	allDay: props.hint.allDay,
	start: props.hint.start,
	end: props.hint.end,
	location: props.hint.location,
	calendar: '',
})
const calendars = ref<nc.CalendarInfo[]>([])
const busy = ref(false)
const error = ref('')

onMounted(async () => {
	try {
		const r = await nc.calendars()
		calendars.value = r.calendars
		form.calendar = r.default ?? r.calendars[0]?.uri ?? ''
	} catch (e) {
		error.value = nc.messageOf(e)
	}
})

function toggleAllDay() {
	form.allDay = !form.allDay
	form.start = form.allDay ? form.start.slice(0, 10) : `${form.start.slice(0, 10)}T09:00`
	form.end = form.allDay ? form.end.slice(0, 10) : `${form.end.slice(0, 10)}T10:00`
}

async function save() {
	busy.value = true
	error.value = ''
	try {
		await nc.createEvent({
			title: form.title, start: form.start, end: form.end, allDay: form.allDay,
			location: form.location, description: '', timezone: props.hint.timezone, calendar: form.calendar,
		})
		const name = calendars.value.find((c) => c.uri === form.calendar)?.name
		showSuccess(name ? `Added to ${name}` : 'Added to calendar')
		emit('close')
	} catch (e) {
		error.value = nc.messageOf(e)
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<ModalDialog title="Add to calendar" @close="emit('close')">
		<form class="tg-event" @submit.prevent="save">
			<label class="tg-field"><span>Title</span><input v-model="form.title" class="tg-input" type="text" required></label>
			<label class="tg-event__check"><input type="checkbox" :checked="form.allDay" @change="toggleAllDay"> All day</label>
			<div class="tg-event__row">
				<label class="tg-field"><span>Starts</span><input v-model="form.start" class="tg-input" :type="form.allDay ? 'date' : 'datetime-local'" required></label>
				<label class="tg-field"><span>Ends</span><input v-model="form.end" class="tg-input" :type="form.allDay ? 'date' : 'datetime-local'" required></label>
			</div>
			<label class="tg-field"><span>Place</span><input v-model="form.location" class="tg-input" type="text"></label>
			<label v-if="calendars.length > 1" class="tg-field"><span>Calendar</span>
				<select v-model="form.calendar" class="tg-input">
					<option v-for="c in calendars" :key="c.uri" :value="c.uri">{{ c.name }}</option>
				</select>
			</label>
			<p v-if="error" class="tg-event__error" role="alert"><CircleAlert :size="14" /> {{ error }}</p>
			<div class="tg-event__actions">
				<button type="button" class="tg-btn tg-btn--ghost" @click="emit('close')">Cancel</button>
				<button type="submit" class="tg-btn tg-btn--primary" :disabled="busy || !form.title.trim()"><LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Save</button>
			</div>
		</form>
	</ModalDialog>
</template>

<style scoped>
.tg-event { display: flex; flex-direction: column; gap: 14px; }
.tg-event__row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.tg-event__check { display: flex; align-items: center; gap: 8px; font-size: 13.5px; }
.tg-event__check input { margin: 0; }
.tg-event__actions { display: flex; justify-content: flex-end; gap: 8px; }
.tg-event__error { display: flex; gap: 6px; margin: 0; font-size: 13px; color: var(--tg-error); }
@media (max-width: 480px) { .tg-event__row { grid-template-columns: 1fr; } }
</style>
