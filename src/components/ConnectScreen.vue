<!-- Shown while the user has no mailbox yet: the ways to add one. -->
<script setup lang="ts">
import { CircleAlert, Mails } from '@lucide/vue'
import { state } from '../mail/state'
import AccountForm from './AccountForm.vue'
</script>

<template>
	<div class="tg-connect">
		<div class="tg-connect__card">
			<div class="tg-connect__mark"><Mails :size="26" /></div>
			<h2 class="tg-connect__title">Connect a mailbox</h2>
			<p v-if="state.error" class="tg-connect__error" role="alert"><CircleAlert :size="15" /> {{ state.error }}</p>
			<AccountForm @done="() => undefined" />
		</div>
	</div>
</template>

<style scoped>
.tg-connect { flex: 1; display: flex; align-items: center; justify-content: center; padding: 24px 16px; background: var(--tg-pane); }
.tg-connect__card { width: min(380px, 100%); padding: 32px 28px 28px; border-radius: var(--tg-radius-lg); background: var(--tg-bg); border: 1px solid var(--tg-hairline); box-shadow: var(--tg-shadow); }
.tg-connect__mark { width: 48px; height: 48px; margin: 0 0 16px; border-radius: 12px; display: flex; align-items: center; justify-content: center; background: var(--tg-primary); color: var(--tg-on-primary); }
.tg-connect__title { margin: 0 0 20px; font-size: 19px; font-weight: 600; letter-spacing: -.01em; }
.tg-connect__error { display: flex; gap: 8px; align-items: flex-start; margin: -6px 0 16px; padding: 8px 10px; border-radius: var(--tg-radius); font-size: 13px; color: var(--tg-error); background: var(--tg-error-bg); }
</style>
