<!--
  Adding a mailbox. First choice: the main mail server's own sign-in page.
  Otherwise an address (email or server): the server is looked up, and the
  user signs in with OAuth where the server offers it, or with a password
  or API token. Used by the Add account dialog and the welcome screen.
-->
<script setup lang="ts">
import { computed, ref } from 'vue'
import { ArrowLeft, CircleAlert, KeyRound, LoaderCircle, LogIn, Server } from '@lucide/vue'
import * as nc from '../api/nextcloud'
import { state } from '../mail/state'
import { adoptAccount } from '../mail/accounts'

const emit = defineEmits<{ done: [] }>()

type Step = 'choose' | 'address' | 'method'
const step = ref<Step>(state.configured ? 'choose' : 'address')
const address = ref('')
const probe = ref<nc.Probe | null>(null)
const usePassword = ref(false)
const kind = ref<'password' | 'token'>('password')
const username = ref('')
const secret = ref('')
const busy = ref(false)
const error = ref('')

const mainHost = computed(() => hostOf(state.mainServer))
const probeHost = computed(() => (probe.value ? hostOf(probe.value.server) : ''))

function hostOf(url: string): string {
	try { return new URL(url).host } catch { return url }
}

async function lookUp() {
	error.value = ''
	busy.value = true
	try {
		probe.value = await nc.probeServer(address.value.trim())
		username.value = probe.value.loginHint
		usePassword.value = !probe.value.oauth
		step.value = 'method'
	} catch (e) {
		error.value = nc.messageOf(e)
	} finally {
		busy.value = false
	}
}

async function addWithSecret() {
	error.value = ''
	busy.value = true
	try {
		const info = await nc.addAccount({ address: probe.value?.server ?? address.value, kind: kind.value, username: username.value.trim(), secret: secret.value })
		secret.value = ''
		await adoptAccount(info)
		emit('done')
	} catch (e) {
		error.value = nc.messageOf(e)
	} finally {
		busy.value = false
	}
}

function back() {
	error.value = ''
	step.value = step.value === 'method' ? 'address' : 'choose'
}
</script>

<template>
	<div class="tg-addacct">
		<template v-if="step === 'choose'">
			<a class="tg-btn tg-btn--primary tg-addacct__big" :href="nc.connectUrl()"><LogIn :size="16" /> {{ mainHost }}</a>
			<button type="button" class="tg-btn tg-addacct__big" @click="step = 'address'"><Server :size="16" /> Other server</button>
		</template>

		<form v-else-if="step === 'address'" class="tg-addacct__form" @submit.prevent="lookUp">
			<label class="tg-field">
				<span>Email or server</span>
				<input v-model="address" class="tg-input" type="text" inputmode="email" autocomplete="email" spellcheck="false" required placeholder="name@example.com">
			</label>
			<div class="tg-addacct__row">
				<button v-if="state.configured" type="button" class="tg-btn tg-btn--ghost" @click="back"><ArrowLeft :size="15" /> Back</button>
				<button type="submit" class="tg-btn tg-btn--primary tg-addacct__go" :disabled="busy || !address.trim()">
					<LoaderCircle v-if="busy" :size="15" class="tg-spin" /> Continue
				</button>
			</div>
		</form>

		<template v-else-if="probe">
			<div class="tg-addacct__server"><Server :size="15" /> {{ probeHost }}</div>
			<template v-if="probe.oauth && !usePassword">
				<a class="tg-btn tg-btn--primary tg-addacct__big" :href="nc.connectUrl({ address: address.trim() })"><LogIn :size="16" /> Sign in</a>
				<button type="button" class="tg-btn tg-addacct__big" @click="usePassword = true"><KeyRound :size="16" /> Password or token</button>
				<div class="tg-addacct__row"><button type="button" class="tg-btn tg-btn--ghost" @click="back"><ArrowLeft :size="15" /> Back</button></div>
			</template>
			<form v-else class="tg-addacct__form" @submit.prevent="addWithSecret">
				<div class="tg-seg" role="radiogroup" aria-label="Sign in with">
					<button type="button" role="radio" :aria-checked="kind === 'password'" @click="kind = 'password'">Password</button>
					<button type="button" role="radio" :aria-checked="kind === 'token'" @click="kind = 'token'">API token</button>
				</div>
				<label v-if="kind === 'password'" class="tg-field">
					<span>Username</span>
					<input v-model="username" class="tg-input" type="text" autocomplete="username" spellcheck="false" required>
				</label>
				<label class="tg-field">
					<span>{{ kind === 'password' ? 'Password' : 'Token' }}</span>
					<input v-model="secret" class="tg-input" type="password" autocomplete="current-password" required>
				</label>
				<div class="tg-addacct__row">
					<button type="button" class="tg-btn tg-btn--ghost" @click="probe.oauth ? (usePassword = false) : back()"><ArrowLeft :size="15" /> Back</button>
					<button type="submit" class="tg-btn tg-btn--primary tg-addacct__go" :disabled="busy || !secret">
						<LoaderCircle v-if="busy" :size="15" class="tg-spin" /> Add
					</button>
				</div>
			</form>
		</template>

		<p v-if="error" class="tg-addacct__error" role="alert"><CircleAlert :size="15" /> {{ error }}</p>
	</div>
</template>

<style scoped>
.tg-addacct { display: flex; flex-direction: column; gap: 10px; }
.tg-root .tg-addacct__big { width: 100%; height: 40px; font-size: 14px; text-decoration: none; }
.tg-addacct__form { display: flex; flex-direction: column; gap: 14px; }
.tg-addacct__row { display: flex; align-items: center; gap: 8px; }
.tg-root .tg-addacct__go { margin-left: auto; min-width: 104px; }
.tg-addacct__server { display: flex; align-items: center; gap: 8px; padding: 2px 2px 6px; font-size: 13px; color: var(--tg-muted); }
.tg-addacct__error { display: flex; gap: 8px; align-items: flex-start; margin: 4px 0 0; padding: 8px 10px; border-radius: var(--tg-radius); font-size: 13px; color: var(--tg-error); background: var(--tg-error-bg); }
.tg-seg { display: flex; padding: 2px; border-radius: var(--tg-radius); background: var(--tg-hover); }
.tg-root .tg-seg button { flex: 1; height: 30px; min-height: 0; margin: 0; border: 0; border-radius: 6px; background: transparent; color: var(--tg-muted); font: 500 13px var(--tg-font); cursor: pointer; }
.tg-root .tg-seg button[aria-checked="true"] { background: var(--tg-bg); color: var(--tg-text); box-shadow: var(--tg-shadow); }
</style>
