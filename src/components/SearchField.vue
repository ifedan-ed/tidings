<!-- The search box. Searches as you type, after a short pause; Escape clears it. -->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { Search, Sparkles, X } from '@lucide/vue'
import { state } from '../mail/state'
import { runSearch } from '../mail/store'

const query = ref(state.view?.kind === 'search' ? state.view.query : '')
const input = ref<HTMLInputElement | null>(null)
let timer: ReturnType<typeof setTimeout> | null = null

watch(query, (q) => {
	if (timer) clearTimeout(timer)
	timer = setTimeout(() => void runSearch(q), q.trim() ? 300 : 0)
})
// Leaving search by picking a folder clears the box.
watch(() => state.view?.kind, (kind) => { if (kind !== 'search') query.value = '' })

function submit() {
	if (timer) clearTimeout(timer)
	void runSearch(query.value)
}

function onEscape() {
	if (query.value) query.value = ''
	else input.value?.blur()
}
</script>

<template>
	<form class="tg-search" role="search" @submit.prevent="submit">
		<Search :size="15" class="tg-search__icon" />
		<input ref="input" v-model="query" type="search" placeholder="Search" aria-label="Search mail" enterkeyhint="search" autocomplete="off" @keydown.esc.prevent="onEscape">
		<Sparkles v-if="state.semanticEnabled && !query" :size="14" class="tg-search__ai" aria-label="Search by meaning is on" />
		<button v-if="query" type="button" class="tg-icon-btn tg-search__clear" aria-label="Clear search" @click="query = ''"><X :size="14" /></button>
		<kbd v-else-if="!state.semanticEnabled" class="tg-kbd tg-search__key" aria-hidden="true">/</kbd>
	</form>
</template>

<style scoped>
.tg-search {
	position: relative; display: flex; align-items: center; height: 34px; margin: 0;
	border-radius: var(--tg-radius); background: var(--tg-hover); border: 1px solid transparent;
	transition: background .12s, border-color .12s;
}
.tg-search:focus-within { background: var(--tg-bg); border-color: var(--tg-primary); }
.tg-search__icon { position: absolute; left: 10px; color: var(--tg-muted); pointer-events: none; }
.tg-search input {
	flex: 1; height: 100%; min-height: 0; margin: 0; padding: 0 34px 0 32px; border: 0 !important; border-radius: var(--tg-radius);
	background: transparent !important; color: var(--tg-text); font: 14px var(--tg-font); box-shadow: none !important; outline: none;
}
.tg-search input::-webkit-search-cancel-button { display: none; }
.tg-search__ai { position: absolute; right: 11px; color: var(--tg-primary); opacity: .8; }
.tg-search__clear { position: absolute; right: 3px; width: 28px; height: 28px; }
.tg-search__key { position: absolute; right: 8px; height: 20px; min-width: 20px; color: var(--tg-muted); border-color: var(--tg-border); }
.tg-search:focus-within .tg-search__key { display: none; }
@media (max-width: 719px) { .tg-search { height: 38px; } .tg-search__key { display: none; } }
</style>
