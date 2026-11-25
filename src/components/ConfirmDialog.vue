<!-- A short yes/no question with the action as the button. -->
<script setup lang="ts">
import { ref } from 'vue'
import { LoaderCircle } from '@lucide/vue'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ title: string, text: string, action: string, run: () => Promise<void> }>()
const emit = defineEmits<{ close: [] }>()
const busy = ref(false)

async function confirm() {
	busy.value = true
	try {
		await props.run()
		emit('close')
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<ModalDialog :title="title" @close="emit('close')">
		<p class="tg-confirm__text">{{ text }}</p>
		<div class="tg-panel__actions">
			<button type="button" class="tg-btn tg-btn--ghost" @click="emit('close')">Cancel</button>
			<button type="button" class="tg-btn tg-btn--primary" data-autofocus :disabled="busy" @click="confirm"><LoaderCircle v-if="busy" :size="14" class="tg-spin" /> {{ action }}</button>
		</div>
	</ModalDialog>
</template>

<style scoped>
.tg-confirm__text { margin: 0 0 18px; font-size: 14px; overflow-wrap: anywhere; }
</style>
