<!--
  Pick a time: a few ready-made choices and a date-and-time field. Used by
  Send later, Snooze and Remind if no reply.
-->
<script setup lang="ts">
import { computed, ref } from 'vue'
import { localInput, presets, whenText, type WhenKind } from '../mail/when'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ title: string, kind: WhenKind, action: string, maxSeconds?: number }>()
const emit = defineEmits<{ close: [], pick: [at: Date] }>()

const now = new Date()
const latest = computed(() => props.maxSeconds ? new Date(now.getTime() + props.maxSeconds * 1000) : null)
const choices = computed(() => presets(props.kind, now).filter((c) => !latest.value || c.at <= latest.value))
const custom = ref(localInput(choices.value[0]?.at ?? new Date(now.getTime() + 3600_000)))
const customAt = computed(() => new Date(custom.value))
const customOk = computed(() => !Number.isNaN(customAt.value.getTime()) && customAt.value.getTime() > Date.now() + 60_000 && (!latest.value || customAt.value <= latest.value))

function pick(at: Date) {
	emit('pick', at)
}
</script>

<template>
	<ModalDialog :title="title" @close="emit('close')">
		<ul class="tg-when">
			<li v-for="(c, i) in choices" :key="c.label">
				<button type="button" class="tg-when__choice" :data-autofocus="i === 0 ? '' : undefined" @click="pick(c.at)">
					<span>{{ c.label }}</span><span class="tg-when__at">{{ whenText(c.at, now) }}</span>
				</button>
			</li>
		</ul>
		<form class="tg-when__custom" @submit.prevent="customOk && pick(customAt)">
			<label class="tg-field"><span>Date and time</span>
				<input v-model="custom" class="tg-input" type="datetime-local" :min="localInput(now)" :max="latest ? localInput(latest) : undefined">
			</label>
			<button type="submit" class="tg-btn tg-btn--primary" :disabled="!customOk">{{ action }}</button>
		</form>
	</ModalDialog>
</template>

<style scoped>
.tg-when { list-style: none; margin: 0 0 14px; padding: 0; display: flex; flex-direction: column; gap: 2px; }
.tg-when__choice { display: flex; justify-content: space-between; align-items: center; gap: 12px; width: 100%; height: 40px; margin: 0; padding: 0 12px; min-height: 0; border: 0; border-radius: var(--tg-radius); background: transparent; color: var(--tg-text); font: 500 14px var(--tg-font); cursor: pointer; text-align: left; }
.tg-when__choice:hover, .tg-when__choice:focus-visible { background: var(--tg-hover); }
.tg-when__at { color: var(--tg-muted); font-weight: 400; font-size: 13px; }
.tg-when__custom { display: flex; align-items: flex-end; gap: 8px; padding-top: 14px; border-top: 1px solid var(--tg-hairline); }
.tg-when__custom .tg-field { flex: 1; min-width: 0; }
.tg-root .tg-when__custom .tg-btn { height: 36px; }
</style>
