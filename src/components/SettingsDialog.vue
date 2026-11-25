<!-- Accounts, out of office and rules per account, search by meaning, notifications. -->
<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { showError } from '../util/toast'
import { ArrowLeft, Bell, CircleAlert, Filter, Keyboard, LoaderCircle, LogIn, Mail, Palmtree, Plus, Radio, Sparkles, Trash2 } from '@lucide/vue'
import { generateUrl } from '@nextcloud/router'
import { notifications, setEnabled as setNotifications } from '../mail/notifications'
import { canRegisterHandler, handlerRequested, registerHandler } from '../mail/mailto'
import * as nc from '../api/nextcloud'
import { account, state, type MailAccount } from '../mail/state'
import { removeAccount } from '../mail/accounts'
import { canFilter, canVacation } from '../mail/filters'
import { describeIndex } from '../search/indexStatus'
import ModalDialog from './ModalDialog.vue'
import RulesPanel from './RulesPanel.vue'
import VacationPanel from './VacationPanel.vue'
import Avatar from './Avatar.vue'

const emit = defineEmits<{ close: [], 'add-account': [] }>()
/** A sub-page for one account, or the main page. */
const page = ref<{ kind: 'vacation' | 'rules', acct: string } | null>(null)
const pageTitle = computed(() => {
	if (!page.value) return 'Settings'
	const what = page.value.kind === 'vacation' ? 'Out of office' : 'Rules'
	return state.accounts.length > 1 ? `${what} · ${account(page.value.acct)?.username ?? ''}` : what
})
// The button that was pressed is gone after a page switch; keep focus in
// the dialog so Escape and Tab still work.
watch(page, async () => {
	await nextTick()
	document.querySelector<HTMLElement>('.tg-dialog__panel')?.focus({ preventScroll: true })
})
const mailTools = computed(() => state.accounts.filter((a) => a.connected).map((a) => ({ a, vacation: canVacation(a.id), rules: canFilter(a.id) })).filter((x) => x.vacation || x.rules))
const status = ref<nc.SemanticStatus | null>(null)
const busy = ref(false)
/** The account whose Remove button was pressed once; a second press removes it. */
const confirming = ref<string | null>(null)
let poll: ReturnType<typeof setInterval> | null = null

async function load() {
	if (!state.semanticAvailable) return
	try {
		status.value = await nc.semanticStatus()
		state.semanticEnabled = status.value.enabled
	} catch (e) {
		showError(nc.messageOf(e))
	}
}
onMounted(() => {
	void load()
	// While the dialog is open, show indexing progress as it happens.
	poll = setInterval(() => { if (status.value?.enabled) void load() }, 4000)
})
onBeforeUnmount(() => { if (poll) clearInterval(poll) })

async function toggleMeaning() {
	if (!status.value) return
	busy.value = true
	try {
		status.value = await nc.setSemantic(!status.value.enabled)
		state.semanticEnabled = status.value.enabled
	} catch (e) {
		showError(nc.messageOf(e))
		await load()
	} finally {
		busy.value = false
	}
}

async function remove(a: MailAccount) {
	if (confirming.value !== a.id) {
		confirming.value = a.id
		return
	}
	busy.value = true
	try {
		await removeAccount(a.id)
		confirming.value = null
		await load()
	} catch (e) {
		showError(nc.messageOf(e))
	} finally {
		busy.value = false
	}
}

function hostOf(url: string): string {
	try { return new URL(url).host } catch { return url }
}

function liveLabel(a: MailAccount): string {
	if (!a.connected) return a.needsSignIn ? 'Signed out' : 'Not reachable'
	return a.live === 'push' ? 'Live' : a.live === 'poll' ? 'Checks every 30 s' : 'Connecting'
}

const notifyLabel = computed(() => {
	if (!notifications.supported) return 'Not available in this browser'
	if (notifications.permission === 'denied') return 'Blocked in the browser'
	return ''
})

const canHandle = canRegisterHandler()
const handlerSet = ref(handlerRequested())
function useForLinks() {
	handlerSet.value = registerHandler(window.location.origin + generateUrl('/apps/tidings/'))
}

const problem = computed(() => status.value?.error ?? status.value?.indexer?.error ?? null)
/** Progress per account, in the order of the account list. */
const order = (id: string) => state.accounts.findIndex((a) => a.id === id)
const progress = computed(() => [...(status.value?.indexer?.accounts ?? [])].sort((x, y) => order(x.account) - order(y.account)).map((s) => {
	const a = account(s.account)
	const fraction = s.total ? Math.min(1, s.indexed / s.total) : null
	return { ...s, name: a?.username ?? s.account, fraction, summary: describeIndex(s, problem.value) }
}))
</script>

<template>
	<ModalDialog :title="pageTitle" wide @close="emit('close')">
		<template v-if="page">
			<button type="button" class="tg-btn tg-btn--ghost tg-set__back" @click="page = null"><ArrowLeft :size="15" /> Settings</button>
			<VacationPanel v-if="page.kind === 'vacation'" :acct="page.acct" @done="page = null" />
			<RulesPanel v-else :acct="page.acct" @done="page = null" />
		</template>
		<template v-else>
		<section class="tg-set">
			<h3 class="tg-set__h">Accounts</h3>
			<ul class="tg-set__accounts">
				<li v-for="a in state.accounts" :key="a.id" class="tg-set__account">
					<Avatar :address="{ name: null, email: a.username || a.server }" :size="32" />
					<div class="tg-set__text">
						<div class="tg-set__title">{{ a.username || hostOf(a.server) }}</div>
						<div class="tg-set__sub">
							<span>{{ hostOf(a.server) }}</span>
							<span class="tg-set__live" :class="`is-${a.connected ? a.live : 'off'}`"><Radio :size="11" /> {{ liveLabel(a) }}</span>
						</div>
					</div>
					<a v-if="a.needsSignIn && a.auth === 'oauth'" class="tg-btn" :href="nc.connectUrl({ account: a.id })"><LogIn :size="14" /> Sign in</a>
					<button type="button" class="tg-btn tg-btn--danger" :disabled="busy" @click="remove(a)">
						<Trash2 :size="14" /> {{ confirming === a.id ? 'Remove?' : 'Remove' }}
					</button>
				</li>
			</ul>
			<button type="button" class="tg-btn tg-btn--ghost tg-set__add" @click="emit('add-account')"><Plus :size="15" /> Add account</button>
		</section>

		<section v-if="mailTools.length" class="tg-set">
			<h3 class="tg-set__h">Out of office and rules</h3>
			<div v-for="{ a, vacation, rules } in mailTools" :key="a.id" class="tg-set__tools">
				<span v-if="mailTools.length > 1" class="tg-set__toolname">{{ a.username }}</span>
				<button v-if="vacation" type="button" class="tg-btn" @click="page = { kind: 'vacation', acct: a.id }"><Palmtree :size="15" /> Out of office</button>
				<button v-if="rules" type="button" class="tg-btn" @click="page = { kind: 'rules', acct: a.id }"><Filter :size="15" /> Rules</button>
			</div>
		</section>

		<section v-if="state.semanticAvailable && status" class="tg-set">
			<div class="tg-set__row">
				<span class="tg-set__badge"><Sparkles :size="17" /></span>
				<div class="tg-set__text"><div class="tg-set__title">Search by meaning</div></div>
				<button type="button" role="switch" class="tg-switch" :aria-checked="status.enabled" :disabled="busy || state.accounts.length === 0" aria-label="Search by meaning" @click="toggleMeaning">
					<LoaderCircle v-if="busy" :size="13" class="tg-spin tg-switch__busy" />
					<span class="tg-switch__knob" />
				</button>
			</div>
			<ul v-if="status.enabled && progress.length" class="tg-set__progress">
				<li v-for="p in progress" :key="p.account">
					<div class="tg-set__progline"><span class="tg-set__progname">{{ p.name }}</span><span class="tg-set__count" :class="`is-${p.summary.tone}`">{{ p.summary.tone === 'error' ? 'Not indexing' : p.summary.label }}</span></div>
					<div class="tg-set__progdetail">{{ p.summary.detail }}</div>
					<div v-if="p.fraction !== null && p.fraction < 1" class="tg-set__bar"><span :style="{ width: `${p.fraction * 100}%` }" /></div>
					<p v-if="p.error" class="tg-set__error"><CircleAlert :size="13" /> {{ p.error }}</p>
				</li>
			</ul>
			<p v-if="status.enabled && problem" class="tg-set__error" role="alert"><CircleAlert :size="14" /> {{ problem }}</p>
		</section>

		<section class="tg-set">
			<div class="tg-set__row">
				<span class="tg-set__badge"><Bell :size="17" /></span>
				<div class="tg-set__text">
					<div class="tg-set__title">Desktop notifications</div>
					<div v-if="notifyLabel" class="tg-set__sub">{{ notifyLabel }}</div>
				</div>
				<button type="button" role="switch" class="tg-switch" aria-label="Desktop notifications"
					:aria-checked="notifications.enabled && notifications.permission === 'granted'"
					:disabled="!notifications.supported || notifications.permission === 'denied'"
					@click="setNotifications(!(notifications.enabled && notifications.permission === 'granted'))">
					<span class="tg-switch__knob" />
				</button>
			</div>
			<div class="tg-set__row tg-set__row--gap">
				<span class="tg-set__badge"><Mail :size="17" /></span>
				<div class="tg-set__text">
					<div class="tg-set__title">Email links</div>
					<div class="tg-set__sub">{{ !canHandle ? 'Not available in this browser' : handlerSet ? 'Asked the browser' : '' }}</div>
				</div>
				<button v-if="canHandle" type="button" class="tg-btn" @click="useForLinks">Use Tidings</button>
			</div>
		</section>

		<section class="tg-set tg-set--plain">
			<div class="tg-set__row"><Keyboard :size="16" class="tg-set__icon" /><span class="tg-set__title tg-set__keys">Keyboard shortcuts</span><kbd class="tg-kbd">?</kbd></div>
		</section>
		</template>
	</ModalDialog>
</template>

<style scoped>
.tg-set { padding: 14px 0; border-top: 1px solid var(--tg-hairline); }
.tg-set:first-child { border-top: 0; padding-top: 4px; }
.tg-set__h { margin: 0 0 8px; font-size: 12px; font-weight: 600; color: var(--tg-muted); }
.tg-set__accounts { list-style: none; margin: 0; padding: 0; }
.tg-set__account { display: flex; align-items: center; gap: 12px; padding: 8px 0; }
.tg-set__row { display: flex; align-items: center; gap: 12px; }
.tg-set__row--gap { margin-top: 14px; }
.tg-root .tg-set__row > .tg-btn { height: 30px; padding: 0 12px; font-size: 12.5px; }
.tg-set__text { flex: 1; min-width: 0; }
.tg-set__title { font-weight: 500; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-set__sub { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 12px; color: var(--tg-muted); margin-top: 1px; }
.tg-set__live { display: inline-flex; align-items: center; gap: 4px; }
.tg-set__live.is-push { color: var(--tg-success); }
.tg-set__live.is-off { color: var(--tg-error); }
.tg-root .tg-set__account .tg-btn { height: 30px; padding: 0 10px; font-size: 12.5px; text-decoration: none; }
.tg-root .tg-set__add { margin-top: 4px; padding: 0 8px; height: 30px; color: var(--tg-muted); font-weight: 400; }
.tg-set__badge { width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; background: var(--tg-primary-soft); color: var(--tg-on-primary-soft); flex: none; }
.tg-set__progress { list-style: none; margin: 12px 0 0 44px; padding: 0; display: flex; flex-direction: column; gap: 10px; }
.tg-set__progline { display: flex; gap: 12px; font-size: 12.5px; }
.tg-set__progdetail { margin-top: 2px; font-size: 12px; color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-set__count.is-working { color: var(--tg-primary); }
.tg-set__count.is-error { color: var(--tg-error); }
.tg-set__progname { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-set__count { color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-set__bar { height: 4px; margin-top: 6px; border-radius: 2px; background: var(--tg-hover); overflow: hidden; }
.tg-set__bar span { display: block; height: 100%; background: var(--tg-primary); border-radius: 2px; transition: width .4s var(--tg-ease); }
.tg-set__error { display: flex; gap: 6px; align-items: flex-start; margin: 8px 0 0; font-size: 12.5px; color: var(--tg-error); }
.tg-set__tools { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 4px 0; }
.tg-set__toolname { flex: 1 1 100%; font-size: 12.5px; color: var(--tg-muted); }
.tg-root .tg-set__tools .tg-btn { height: 32px; padding: 0 12px; gap: 6px; }
.tg-root .tg-set__back { align-self: flex-start; height: 30px; padding: 0 8px; margin: -4px 0 8px -8px; color: var(--tg-muted); font-weight: 400; gap: 6px; }
.tg-set__icon { color: var(--tg-muted); margin: 0 8px; }
.tg-set__keys { flex: 1; font-weight: 400; }
</style>
