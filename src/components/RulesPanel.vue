<!--
  Rules that sort new mail into folders, and blocked senders, for one
  account. Run by the mail server (Sieve), so they work with Tidings closed.
-->
<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ArrowRight, CircleAlert, LoaderCircle, Plus, Trash2 } from '@lucide/vue'
import { applyToInbox, readFilters, saveFilters } from '../mail/filters'
import { mailboxLabel, orderMailboxes } from '../mail/mailboxes'
import type { Filters, Rule, RuleField } from '../mail/sieve'
import { account, errorText } from '../mail/state'
import { showSuccess } from '../util/toast'

const props = defineProps<{ acct: string }>()
const emit = defineEmits<{ done: [] }>()

const FIELDS: { value: RuleField, label: string }[] = [
	{ value: 'from', label: 'From' }, { value: 'to', label: 'To or Cc' }, { value: 'subject', label: 'Subject' }, { value: 'list', label: 'Mailing list' },
]
const fieldLabel = (f: RuleField) => FIELDS.find((x) => x.value === f)?.label ?? f

const loading = ref(true)
const busy = ref(false)
const error = ref('')
const filters = ref<Filters | null>(null)
const folders = computed(() => orderMailboxes(account(props.acct)?.mailboxes ?? [])
	.filter(({ mailbox }) => !['drafts', 'sent', 'scheduled', 'snoozed'].includes(mailbox.role ?? '')))
const adding = ref(false)
const form = reactive({ field: 'from' as RuleField, value: '', folderId: '', markRead: false, existing: true })

onMounted(async () => {
	try {
		filters.value = (await readFilters(props.acct)).filters
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})

async function change(fn: (f: Filters) => Filters, done: string) {
	busy.value = true
	error.value = ''
	try {
		await saveFilters(props.acct, fn)
		filters.value = (await readFilters(props.acct)).filters
		showSuccess(done)
		return true
	} catch (e) {
		error.value = errorText(e)
		return false
	} finally {
		busy.value = false
	}
}

async function add() {
	const folder = folders.value.find(({ mailbox }) => mailbox.id === form.folderId)?.mailbox
	if (!folder || !form.value.trim()) return
	const rule: Rule = { field: form.field, value: form.value.trim(), folderId: folder.id, folderName: folder.name, markRead: form.markRead }
	if (!await change((f) => ({ ...f, rules: [...f.rules, rule] }), 'Rule added')) return
	if (form.existing) {
		const moved = await applyToInbox(props.acct, rule).catch(() => 0)
		if (moved) showSuccess(`${moved} moved to ${folder.name}`)
	}
	adding.value = false
	form.value = ''
}

const removeRule = (i: number) => change((f) => ({ ...f, rules: f.rules.filter((_, j) => j !== i) }), 'Rule removed')
const unblock = (address: string) => change((f) => ({ ...f, blocked: f.blocked.filter((a) => a !== address) }), `${address} unblocked`)
const folderName = (r: Rule) => {
	const m = account(props.acct)?.mailboxes.find((x) => x.id === r.folderId)
	return m ? mailboxLabel(m) : r.folderName
}
</script>

<template>
	<div v-if="loading" class="tg-panel__loading"><LoaderCircle :size="18" class="tg-spin" /></div>
	<div v-else-if="filters" class="tg-panel">
		<ul v-if="filters.rules.length" class="tg-rules">
			<li v-for="(r, i) in filters.rules" :key="i" class="tg-rules__item">
				<span class="tg-rules__text">
					<span class="tg-rules__field">{{ fieldLabel(r.field) }}</span> {{ r.value }}
					<ArrowRight :size="13" class="tg-rules__arrow" /> {{ folderName(r) }}<template v-if="r.markRead"> · read</template>
				</span>
				<button type="button" class="tg-icon-btn" :aria-label="`Remove rule ${r.value}`" :disabled="busy" @click="removeRule(i)"><Trash2 :size="15" /></button>
			</li>
		</ul>
		<form v-if="adding" class="tg-rules__form" @submit.prevent="add">
			<div class="tg-panel__row">
				<label class="tg-field tg-rules__narrow"><span>When</span>
					<select v-model="form.field" class="tg-input"><option v-for="f in FIELDS" :key="f.value" :value="f.value">{{ f.label }}</option></select>
				</label>
				<label class="tg-field"><span>contains</span><input v-model="form.value" class="tg-input" type="text" required></label>
			</div>
			<label class="tg-field"><span>Move to</span>
				<select v-model="form.folderId" class="tg-input" required>
					<option value="" disabled />
					<option v-for="{ mailbox, depth } in folders" :key="mailbox.id" :value="mailbox.id">{{ ' '.repeat(depth) }}{{ mailboxLabel(mailbox) }}</option>
				</select>
			</label>
			<label class="tg-check"><input v-model="form.markRead" type="checkbox"> Mark as read</label>
			<label class="tg-check"><input v-model="form.existing" type="checkbox"> Also move matching mail in the Inbox</label>
			<div class="tg-panel__actions">
				<button type="button" class="tg-btn tg-btn--ghost" @click="adding = false">Cancel</button>
				<button type="submit" class="tg-btn tg-btn--primary" :disabled="busy || !form.value.trim() || !form.folderId"><LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Add rule</button>
			</div>
		</form>
		<button v-else type="button" class="tg-btn tg-btn--ghost tg-rules__add" @click="adding = true"><Plus :size="15" /> Add rule</button>

		<h3 class="tg-panel__h">Blocked senders</h3>
		<ul v-if="filters.blocked.length" class="tg-rules">
			<li v-for="a in filters.blocked" :key="a" class="tg-rules__item">
				<span class="tg-rules__text">{{ a }}</span>
				<button type="button" class="tg-btn tg-btn--ghost" :disabled="busy" @click="unblock(a)">Unblock</button>
			</li>
		</ul>
		<p v-else class="tg-panel__none">None</p>
		<p v-if="error" class="tg-panel__error" role="alert"><CircleAlert :size="14" /> {{ error }}</p>
		<div class="tg-panel__actions"><button type="button" class="tg-btn" @click="emit('done')">Done</button></div>
	</div>
	<p v-else-if="error" class="tg-panel__error" role="alert"><CircleAlert :size="14" /> {{ error }}</p>
</template>

<style scoped>
.tg-rules { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; }
.tg-rules__item { display: flex; align-items: center; gap: 8px; min-height: 40px; border-bottom: 1px solid var(--tg-hairline); }
.tg-rules__text { flex: 1; min-width: 0; font-size: 13.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-rules__field { color: var(--tg-muted); }
.tg-rules__arrow { vertical-align: -2px; color: var(--tg-muted); margin: 0 2px; }
.tg-rules__form { display: flex; flex-direction: column; gap: 10px; padding: 12px; border-radius: var(--tg-radius); background: var(--tg-soft); }
.tg-panel__row > .tg-rules__narrow { flex: none; width: 150px; }
@media (max-width: 480px) { .tg-panel__row > .tg-rules__narrow { width: auto; } }
.tg-root .tg-rules__add { align-self: flex-start; padding: 0 8px; height: 30px; color: var(--tg-muted); font-weight: 400; }
.tg-root .tg-rules__item .tg-btn { height: 28px; padding: 0 10px; font-size: 12.5px; }
</style>
