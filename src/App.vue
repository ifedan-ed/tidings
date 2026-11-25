<!--
  The app shell: three panes on desktop (folders, list, reader), two on a
  tablet with folders in a drawer, and one at a time on a phone.
-->
<script setup lang="ts">
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch, watchEffect } from 'vue'
import { showError } from './util/toast'
import { connectedAccounts, onError, state } from './mail/state'
import { closeThread, setAutoAdvance } from './mail/store'
import { inboxUnread, teardown } from './mail/accounts'
import { composer, compose } from './mail/composer'
import { useLayout } from './composables/layout'
import { useShortcuts } from './composables/shortcuts'
import ConnectScreen from './components/ConnectScreen.vue'
import Sidebar from './components/Sidebar.vue'
import MessageList from './components/MessageList.vue'
import ThreadView from './components/ThreadView.vue'
import Toasts from './components/Toasts.vue'
import { SquarePen } from '@lucide/vue'

// Rarely used screens load on first use, keeping the first screen's script small.
const Composer = defineAsyncComponent(() => import('./components/Composer.vue'))
const SettingsDialog = defineAsyncComponent(() => import('./components/SettingsDialog.vue'))
const AccountDialog = defineAsyncComponent(() => import('./components/AccountDialog.vue'))
const ShortcutsDialog = defineAsyncComponent(() => import('./components/ShortcutsDialog.vue'))

const layout = useLayout()
const drawerOpen = ref(false)
const settingsOpen = ref(false)
const addOpen = ref(false)
const helpOpen = ref(false)

onError((message) => showError(message))
onBeforeUnmount(teardown)
useShortcuts({ help: () => { helpOpen.value = true } })

/** No mailbox at all yet: the welcome screen with the sign-in choices. */
const showConnect = computed(() => state.booted && state.accounts.length === 0)
const readerActive = computed(() => state.selectedThread !== null)

// Choosing a folder on a phone or tablet closes the drawer.
watch(() => state.view, () => { drawerOpen.value = false })
// On a phone, archiving goes back to the list rather than opening the next mail.
watchEffect(() => setAutoAdvance(layout.value !== 'phone'))

// Unread inbox mail in the browser tab title, like other mail apps.
const baseTitle = document.title
watchEffect(() => {
	const n = inboxUnread()
	document.title = n > 0 ? `(${n > 999 ? '999+' : n}) ${baseTitle}` : baseTitle
})

function onPopState() {
	if (layout.value === 'phone' && readerActive.value) closeThread()
}
// On a phone the back gesture leaves the reader instead of the app.
watch(readerActive, (active) => {
	if (layout.value === 'phone' && active) history.pushState({ tidingsReader: true }, '')
})
onMounted(() => window.addEventListener('popstate', onPopState))
onBeforeUnmount(() => window.removeEventListener('popstate', onPopState))
</script>

<template>
	<ConnectScreen v-if="showConnect" />
	<div v-else class="tg" :class="[`tg--${layout}`, { 'tg--reading': readerActive, 'tg--drawer': drawerOpen }]"
		:data-live="connectedAccounts().map((a) => a.live).join(' ')">
		<Transition name="tg-scrim">
			<div v-if="layout !== 'desktop' && drawerOpen" class="tg__scrim" @click="drawerOpen = false" />
		</Transition>
		<Sidebar class="tg__sidebar" @settings="drawerOpen = false; settingsOpen = true" @add-account="drawerOpen = false; addOpen = true" />
		<MessageList class="tg__list" :layout="layout" @menu="drawerOpen = true" />
		<ThreadView class="tg__reader" :layout="layout" />
		<button v-if="layout === 'phone' && !readerActive && !drawerOpen" class="tg__fab" type="button" aria-label="New message" @click="compose()">
			<SquarePen :size="22" />
		</button>
		<Composer v-if="composer.open" :key="composer.generation" :layout="layout" />
		<SettingsDialog v-if="settingsOpen" @close="settingsOpen = false" @add-account="settingsOpen = false; addOpen = true" />
		<AccountDialog v-if="addOpen" @close="addOpen = false" />
		<ShortcutsDialog v-if="helpOpen" @close="helpOpen = false" />
		<Toasts />
	</div>
</template>

<style scoped>
.tg {
	position: relative;
	display: grid;
	grid-template-columns: 248px minmax(340px, 420px) minmax(0, 1fr);
	width: 100%;
	height: 100%;
	min-height: 0;
	/* clip, not hidden: a hidden box can still be scrolled by focus and
	   scrollIntoView, which shifted the phone layout sideways towards the
	   off-screen reader. A clipped box cannot scroll at all. */
	overflow: hidden;
	overflow: clip;
	background: var(--tg-bg);
}

.tg__sidebar { grid-column: 1; }
.tg__list { grid-column: 2; }
.tg__reader { grid-column: 3; }

/* Tablet: folders slide in over the list. */
.tg--tablet { grid-template-columns: minmax(320px, 380px) minmax(0, 1fr); }
.tg--tablet .tg__list { grid-column: 1; }
.tg--tablet .tg__reader { grid-column: 2; }

/* Phone: one pane; the reader slides over the list. */
.tg--phone { grid-template-columns: 100%; }
.tg--phone .tg__list, .tg--phone .tg__reader { grid-column: 1; grid-row: 1; }
.tg--phone .tg__reader {
	transform: translateX(100%);
	transition: transform .24s var(--tg-ease), visibility 0s .24s;
	z-index: 2;
	visibility: hidden;
}
.tg--phone.tg--reading .tg__reader { transform: none; visibility: visible; transition: transform .24s var(--tg-ease); }

.tg--tablet .tg__sidebar, .tg--phone .tg__sidebar {
	position: absolute; inset: 0 auto 0 0; width: min(296px, 84vw); z-index: 20;
	transform: translateX(-102%); transition: transform .22s var(--tg-ease);
	box-shadow: var(--tg-shadow-lg);
}
.tg--drawer .tg__sidebar { transform: none; }

.tg__scrim { position: absolute; inset: 0; background: rgba(0, 0, 0, .3); z-index: 19; }
.tg-scrim-enter-active, .tg-scrim-leave-active { transition: opacity .2s; }
.tg-scrim-enter-from, .tg-scrim-leave-to { opacity: 0; }

.tg__fab {
	position: absolute; right: 16px; bottom: 16px; z-index: 5;
	width: 54px; height: 54px; border-radius: 16px; border: 0; margin: 0;
	background: var(--tg-primary); color: var(--tg-on-primary);
	display: flex; align-items: center; justify-content: center; cursor: pointer;
	box-shadow: 0 6px 18px color-mix(in srgb, var(--tg-primary) 35%, transparent), var(--tg-shadow);
}
</style>
