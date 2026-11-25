<!--
  A recipient field: chips for addresses, typing shows suggestions from
  Nextcloud Contacts. Enter, Tab or a comma turns the text into a chip;
  Backspace on an empty field removes the last one; pasted lists are split.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { X } from '@lucide/vue'
import type { EmailAddress } from '../jmap/types'
import { displayName, isEmail, parseAddressList } from '../mail/address'
import { mergeSuggestions, recentPeople, type Suggestion } from '../mail/suggest'
import { searchContacts } from '../api/nextcloud'
import { state } from '../mail/state'
import Avatar from './Avatar.vue'

const props = defineProps<{ label: string, modelValue: EmailAddress[], autofocus?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [EmailAddress[]] }>()

const text = ref('')
const focused = ref(false)
const active = ref(0)
const contacts = ref<Suggestion[]>([])
const input = ref<HTMLInputElement | null>(null)
let controller: AbortController | null = null
let timer: ReturnType<typeof setTimeout> | null = null

watch(text, (term) => {
	if (timer) clearTimeout(timer)
	controller?.abort()
	active.value = 0
	if (term.trim().length < 1 || !state.contactsAvailable) {
		contacts.value = []
		return
	}
	timer = setTimeout(async () => {
		controller = new AbortController()
		try {
			const hits = await searchContacts(term.trim(), controller.signal)
			contacts.value = hits.map((h) => ({ ...h, source: 'contacts' as const }))
		} catch {
			// Aborted by the next keystroke, or Contacts unavailable: the
			// recent-people suggestions still show.
		}
	}, 120)
})

const suggestions = computed(() => mergeSuggestions(contacts.value, recentPeople(text.value), props.modelValue.map((a) => a.email)))
const open = computed(() => focused.value && text.value.trim().length > 0 && suggestions.value.length > 0)

function add(list: EmailAddress[]) {
	const have = new Set(props.modelValue.map((a) => a.email.toLowerCase()))
	const fresh = list.filter((a) => !have.has(a.email.toLowerCase()))
	if (fresh.length) emit('update:modelValue', [...props.modelValue, ...fresh])
}

function pick(s: Suggestion) {
	add([{ name: s.name || null, email: s.email }])
	text.value = ''
	input.value?.focus()
}

function commitText(): boolean {
	const { addresses, rest } = parseAddressList(text.value)
	if (addresses.length) add(addresses)
	text.value = rest
	return addresses.length > 0
}

function remove(i: number) {
	const next = [...props.modelValue]
	next.splice(i, 1)
	emit('update:modelValue', next)
}

function onKey(e: KeyboardEvent) {
	if (open.value && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
		e.preventDefault()
		const n = suggestions.value.length
		active.value = (active.value + (e.key === 'ArrowDown' ? 1 : n - 1)) % n
		return
	}
	if (e.key === 'Enter' || e.key === 'Tab' || e.key === ',' || e.key === ';') {
		if (open.value && !isEmail(text.value)) {
			e.preventDefault()
			pick(suggestions.value[active.value])
			return
		}
		if (text.value.trim() && commitText()) e.preventDefault()
		else if (e.key === ',' || e.key === ';') e.preventDefault()
		return
	}
	if (e.key === 'Backspace' && text.value === '' && props.modelValue.length) {
		remove(props.modelValue.length - 1)
	}
}

function onPaste(e: ClipboardEvent) {
	const pasted = e.clipboardData?.getData('text') ?? ''
	if (/[,;\n]/.test(pasted) || isEmail(pasted)) {
		e.preventDefault()
		text.value = (text.value + ' ' + pasted).trim()
		commitText()
	}
}

function onBlur() {
	// Delay so a click on a suggestion lands first.
	setTimeout(() => {
		focused.value = false
		if (text.value.trim()) commitText()
	}, 120)
}
</script>

<template>
	<div class="tg-rcpt" @click="input?.focus()">
		<span class="tg-rcpt__label">{{ label }}</span>
		<div class="tg-rcpt__chips">
			<span v-for="(a, i) in modelValue" :key="a.email" class="tg-rcpt__chip" :class="{ 'is-invalid': !isEmail(a.email) }" :title="a.email">
				<Avatar :address="a" :size="20" />
				<span class="tg-rcpt__chiptext">{{ displayName(a) }}</span>
				<button type="button" class="tg-rcpt__x" :aria-label="`Remove ${a.email}`" @click.stop="remove(i)"><X :size="13" /></button>
			</span>
			<input ref="input" v-model="text" class="tg-rcpt__input" type="text" autocomplete="off" spellcheck="false"
				:aria-label="label" :autofocus="autofocus" role="combobox" :aria-expanded="open"
				@keydown="onKey" @paste="onPaste" @focus="focused = true" @blur="onBlur">
		</div>
		<ul v-if="open" class="tg-rcpt__menu" role="listbox">
			<li v-for="(s, i) in suggestions" :key="s.email" role="option" :aria-selected="i === active"
				:class="{ 'is-active': i === active }" @mousedown.prevent="pick(s)" @mouseenter="active = i">
				<Avatar :address="{ name: s.name, email: s.email }" :size="28" />
				<span class="tg-rcpt__opt">
					<span class="tg-rcpt__optname">{{ s.name || s.email }}</span>
					<span v-if="s.name" class="tg-rcpt__optmail">{{ s.email }}</span>
				</span>
			</li>
		</ul>
	</div>
</template>

<style scoped>
.tg-rcpt { position: relative; display: flex; align-items: flex-start; gap: 8px; padding: 4px 0; min-height: 40px; border-bottom: 1px solid var(--tg-hairline); cursor: text; }
.tg-rcpt__label { flex: none; width: 44px; padding-top: 8px; font-size: 13.5px; color: var(--tg-muted); }
.tg-rcpt__chips { flex: 1; display: flex; flex-wrap: wrap; align-items: center; gap: 4px; min-width: 0; padding-right: 56px; }
.tg-rcpt__chip { display: inline-flex; align-items: center; gap: 5px; height: 26px; padding: 0 2px 0 3px; border-radius: 13px; background: var(--tg-hover); font-size: 13px; max-width: 100%; }
.tg-rcpt__chip.is-invalid { background: var(--tg-error-bg); color: var(--tg-error); }
.tg-rcpt__chiptext { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-rcpt__x { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; padding: 0; margin: 0; min-height: 0; border: 0; border-radius: 50%; background: transparent; color: var(--tg-muted); cursor: pointer; }
.tg-rcpt__x:hover { background: var(--tg-soft); color: var(--tg-text); }
.tg-rcpt__input { flex: 1; min-width: 120px; height: 30px; min-height: 0; margin: 0; padding: 0 2px; border: 0 !important; background: transparent !important; box-shadow: none !important; color: var(--tg-text); font: 14px var(--tg-font); outline: none; }
.tg-rcpt__menu { position: absolute; left: 44px; right: 0; top: 100%; z-index: 40; margin: 4px 0 0; padding: 4px; list-style: none; border-radius: var(--tg-radius-lg); background: var(--tg-bg); border: 1px solid var(--tg-border); box-shadow: var(--tg-shadow-lg); max-height: 300px; overflow-y: auto; }
.tg-rcpt__menu li { display: flex; align-items: center; gap: 10px; padding: 5px 8px; border-radius: 6px; cursor: pointer; }
.tg-rcpt__menu li.is-active { background: var(--tg-selected); }
.tg-rcpt__opt { display: flex; flex-direction: column; min-width: 0; }
.tg-rcpt__optname { font-size: 13.5px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-rcpt__optmail { font-size: 12px; color: var(--tg-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
