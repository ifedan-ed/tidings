<!--
  The shared dialog shell: a centred panel over a dimmed page (a sheet from
  the bottom on a phone), closed by Escape, the close button or a click
  outside. Focus moves into the dialog when it opens.
-->
<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { X } from '@lucide/vue'

defineProps<{ title: string, wide?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const panel = ref<HTMLElement | null>(null)

/**
 * Escape also works when focus has dropped out of the dialog (the focused
 * button was removed, e.g. after saving a sub-page). Only the topmost
 * dialog closes, and only when focus is in no dialog at all; otherwise the
 * dialog's own handler below takes it.
 */
function onWindowKey(e: KeyboardEvent) {
	if (e.key !== 'Escape' || (document.activeElement as HTMLElement | null)?.closest('.tg-dialog')) return
	const dialogs = document.querySelectorAll('.tg-dialog')
	if (dialogs[dialogs.length - 1] === panel.value?.parentElement) emit('close')
}
onBeforeUnmount(() => window.removeEventListener('keydown', onWindowKey))

onMounted(async () => {
	window.addEventListener('keydown', onWindowKey)
	await nextTick()
	const first = panel.value?.querySelector<HTMLElement>('input, select, textarea, [data-autofocus]')
	// No scrolling: the app's container would shift sideways to "show" the
	// focused element while a drawer is still sliding away.
	;(first ?? panel.value)?.focus({ preventScroll: true })
})
</script>

<template>
	<div class="tg-dialog" role="dialog" aria-modal="true" :aria-label="title" @keydown.esc.stop="emit('close')">
		<div class="tg-dialog__scrim" @click="emit('close')" />
		<div ref="panel" class="tg-dialog__panel" :class="{ 'is-wide': wide }" tabindex="-1">
			<header class="tg-dialog__head">
				<h2>{{ title }}</h2>
				<button type="button" class="tg-icon-btn" aria-label="Close" @click="emit('close')"><X :size="17" /></button>
			</header>
			<div class="tg-dialog__body"><slot /></div>
		</div>
	</div>
</template>

<style scoped>
.tg-dialog { position: absolute; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; padding: 16px; }
.tg-dialog__scrim { position: absolute; inset: 0; background: rgba(0, 0, 0, .28); }
.tg-dialog__panel { position: relative; width: min(480px, 100%); max-height: 100%; overflow-y: auto; border-radius: var(--tg-radius-lg); background: var(--tg-bg); box-shadow: var(--tg-shadow-lg); animation: tg-pop .16s var(--tg-ease); outline: none; }
.tg-dialog__panel.is-wide { width: min(600px, 100%); }
@keyframes tg-pop { from { transform: scale(.98); opacity: 0; } }
.tg-dialog__head { position: sticky; top: 0; z-index: 1; display: flex; align-items: center; padding: 12px 10px 8px 20px; background: var(--tg-bg); }
.tg-dialog__head h2 { flex: 1; margin: 0; font-size: 16px; font-weight: 600; }
.tg-dialog__body { padding: 4px 20px 20px; }
@media (max-width: 719px) {
	.tg-dialog { align-items: flex-end; padding: 0; }
	.tg-dialog__panel, .tg-dialog__panel.is-wide { width: 100%; max-height: 92%; border-radius: var(--tg-radius-lg) var(--tg-radius-lg) 0 0; }
}
</style>
