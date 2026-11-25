<!-- The toast stack, bottom centre. -->
<script setup lang="ts">
import { Check, CircleAlert, LoaderCircle, X } from '@lucide/vue'
import { dismiss, toasts, type Toast } from '../util/toast'

function act(t: Toast) {
	dismiss(t.id)
	t.action?.run()
}
</script>

<template>
	<TransitionGroup tag="div" name="tg-fade" class="tg-toasts" aria-live="polite">
		<div v-for="t in toasts" :key="t.id" class="tg-toast" :class="`is-${t.kind}`" :role="t.kind === 'error' ? 'alert' : 'status'">
			<CircleAlert v-if="t.kind === 'error'" :size="16" /><LoaderCircle v-else-if="t.kind === 'info'" :size="16" class="tg-spin" /><Check v-else :size="16" />
			<span class="tg-toast__text">{{ t.text }}</span>
			<button v-if="t.action" type="button" class="tg-toast__action" @click="act(t)">{{ t.action.label }}</button>
			<button type="button" class="tg-toast__x" aria-label="Dismiss" @click="dismiss(t.id)"><X :size="14" /></button>
		</div>
	</TransitionGroup>
</template>

<style scoped>
.tg-toasts { position: absolute; left: 50%; bottom: 20px; transform: translateX(-50%); z-index: 100; display: flex; flex-direction: column; align-items: center; gap: 8px; pointer-events: none; width: min(520px, calc(100% - 32px)); }
.tg-toast { pointer-events: auto; display: flex; align-items: center; gap: 10px; padding: 8px 6px 8px 14px; border-radius: var(--tg-radius); background: var(--color-main-text); color: var(--color-main-background); box-shadow: var(--tg-shadow-lg); font-size: 13.5px; max-width: 100%; }
.tg-toast.is-error svg:first-child { color: #ff8a80; }
.tg-toast.is-success svg:first-child { color: #7ee2a8; }
.tg-toast__text { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.tg-toast__action { margin: 0; min-height: 0; height: 28px; padding: 0 10px; border: 0; border-radius: 6px; background: transparent; color: inherit; font: 600 13px var(--tg-font); cursor: pointer; text-decoration: underline; text-underline-offset: 3px; }
.tg-toast__action:hover { background: rgba(127, 127, 127, .2); }
.tg-toast__x { display: inline-flex; width: 26px; height: 26px; align-items: center; justify-content: center; padding: 0; margin: 0; min-height: 0; border: 0; border-radius: 6px; background: transparent; color: inherit; opacity: .7; cursor: pointer; }
.tg-toast__x:hover { opacity: 1; }
</style>
