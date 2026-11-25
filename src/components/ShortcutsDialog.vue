<!-- The keyboard shortcuts, from the same list the key handler uses. -->
<script setup lang="ts">
import { SHORTCUTS } from '../composables/shortcuts'
import ModalDialog from './ModalDialog.vue'

const emit = defineEmits<{ close: [] }>()
</script>

<template>
	<ModalDialog title="Keyboard shortcuts" wide @close="emit('close')">
		<dl class="tg-keys">
			<div v-for="s in SHORTCUTS" :key="s.label" class="tg-keys__row">
				<dt><kbd v-for="k in s.keys" :key="k" class="tg-kbd">{{ k }}</kbd></dt>
				<dd>{{ s.label }}</dd>
			</div>
		</dl>
	</ModalDialog>
</template>

<style scoped>
.tg-keys { display: grid; grid-template-columns: 1fr 1fr; gap: 2px 28px; margin: 0; }
.tg-keys__row { display: flex; align-items: center; gap: 12px; padding: 7px 0; border-bottom: 1px solid var(--tg-hairline); }
.tg-keys__row dt { display: flex; gap: 4px; min-width: 92px; }
.tg-keys__row dd { margin: 0; font-size: 13.5px; }
@media (max-width: 719px) { .tg-keys { grid-template-columns: 1fr; } }
</style>
