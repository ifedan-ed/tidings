<!--
  The middle pane: the view's title, search, and the conversations, grouped
  by day. More load as the end of the list scrolls into view. New mail
  slides in at the top by itself (see mail/accounts.ts).
-->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Bell, CircleAlert, Inbox, LogIn, Menu, RefreshCw, SearchX, Sparkles, X } from '@lucide/vue'
import { account, connectedAccounts, emails, state, threadRefOf } from '../mail/state'
import { currentRole, hasMore, loadBodies, loadMore, mailboxById, openThread, refreshAll, runSearch } from '../mail/store'
import { mailboxLabel, roleLabel as mailboxLabelForRole } from '../mail/mailboxes'
import { askPermission, dismissOffer, notifications } from '../mail/notifications'
import { bucketOf } from '../mail/groups'
import { editDraft } from '../mail/composer'
import { connectUrl } from '../api/nextcloud'
import type { LayoutMode } from '../composables/layout'
import MessageRow from './MessageRow.vue'
import SearchField from './SearchField.vue'

defineProps<{ layout: LayoutMode }>()
defineEmits<{ menu: [] }>()

const title = computed(() => {
	const view = state.view
	if (!view) return ''
	if (view.kind === 'search') return view.similar ? 'Similar messages' : 'Search'
	if (view.kind === 'unified') return view.role === 'inbox' ? 'All inboxes' : `All ${mailboxLabelForRole(view.role)}`
	const m = mailboxById(view.account, view.mailboxId)
	return m ? mailboxLabel(m) : ''
})
/** The account under the title, when there are several. */
const subtitle = computed(() => {
	const view = state.view
	if (!view) return ''
	if (view.kind === 'search' && view.similar) return view.label || '(no subject)'
	if (state.accounts.length < 2) return ''
	if (view.kind === 'mailbox') return account(view.account)?.username ?? ''
	if (view.kind === 'search') return view.scope === 'all' ? 'All accounts' : account(view.scope)?.username ?? ''
	return ''
})
const unread = computed(() => {
	const view = state.view
	if (view?.kind === 'mailbox') return mailboxById(view.account, view.mailboxId)?.unreadEmails ?? 0
	if (view?.kind === 'unified' && view.role === 'inbox') return connectedAccounts().reduce((n, a) => n + (a.mailboxes.find((m) => m.role === 'inbox')?.unreadEmails ?? 0), 0)
	return 0
})
const searching = computed(() => state.view?.kind === 'search')
const similarView = computed(() => state.view?.kind === 'search' && !!state.view.similar)
const outgoing = computed(() => ['sent', 'drafts'].includes(currentRole() ?? ''))
/** Show which account a row is from when the list mixes accounts. */
const mixed = computed(() => connectedAccounts().length > 1 && (state.view?.kind === 'unified' || (state.view?.kind === 'search' && state.view.scope === 'all')))

/** Every mailbox is signed out (an expired or revoked sign-in): say so, with the way back. */
const signedOut = computed(() => state.booted && connectedAccounts().length === 0 && state.accounts.length > 0)
const firstSignedOut = computed(() => state.accounts.find((a) => a.needsSignIn) ?? null)

/** Rows with a section header whenever the date bucket changes. Search results keep rank order, so no headers there. */
const rows = computed(() => {
	const out: { ref: string, header: string | null }[] = []
	let last = ''
	for (const ref of state.list) {
		const e = emails.get(ref)
		if (!e) continue
		const bucket = searching.value ? '' : bucketOf(e.receivedAt)
		out.push({ ref, header: bucket !== last ? bucket : null })
		last = bucket
	}
	return out
})

async function open(ref: string) {
	const e = emails.get(ref)
	if (!e) return
	if (currentRole() === 'drafts') {
		// A draft opens in the composer, with its body loaded first.
		await loadBodies([ref]).catch(() => undefined)
		editDraft(emails.get(ref) ?? e)
		return
	}
	void openThread(threadRefOf(e))
}

// Infinite scroll: a sentinel at the end of the list.
const sentinel = ref<HTMLElement | null>(null)
const scroller = ref<HTMLElement | null>(null)
let observer: IntersectionObserver | null = null
onMounted(() => {
	observer = new IntersectionObserver((entries) => {
		if (entries.some((e) => e.isIntersecting)) void loadMore()
	}, { root: scroller.value, rootMargin: '600px' })
	if (sentinel.value) observer.observe(sentinel.value)
})
onBeforeUnmount(() => observer?.disconnect())
watch(() => state.view, (next, prev) => {
	// A new folder starts at the top; a search refining itself does not jump.
	if (next?.kind !== prev?.kind || next?.kind !== 'search') scroller.value?.scrollTo({ top: 0 })
})

// Keep the open conversation's row in view when j/k moves past the edge.
watch(() => state.selectedThread, async () => {
	await Promise.resolve()
	scroller.value?.querySelector('.tg-row.is-selected')?.scrollIntoView({ block: 'nearest' })
})

const refreshing = ref(false)
async function doRefresh() {
	refreshing.value = true
	try { await refreshAll() } finally { refreshing.value = false }
}
</script>

<template>
	<section class="tg-list" aria-label="Messages">
		<header class="tg-list__head">
			<div class="tg-list__titlebar">
				<button v-if="layout !== 'desktop'" class="tg-icon-btn tg-list__menu" type="button" aria-label="Folders" @click="$emit('menu')"><Menu :size="20" /></button>
				<div class="tg-list__titles">
					<h2 class="tg-list__title"><span class="tg-list__name">{{ title }}</span><span v-if="unread" class="tg-list__unread">{{ unread }}</span></h2>
					<div v-if="subtitle" class="tg-list__subtitle">{{ subtitle }}</div>
				</div>
				<button v-if="similarView" class="tg-icon-btn" type="button" aria-label="Close" title="Close" @click="runSearch('')"><X :size="16" /></button>
				<button class="tg-icon-btn tg-list__refresh" type="button" aria-label="Refresh" title="Refresh" @click="doRefresh">
					<RefreshCw :size="16" :class="{ 'tg-spin': refreshing }" />
				</button>
			</div>
			<SearchField />
		</header>
		<div v-if="notifications.offer" class="tg-list__offer" role="region" aria-label="Notifications">
			<Bell :size="15" />
			<span class="tg-list__offertext">Desktop notifications</span>
			<button type="button" class="tg-btn tg-btn--primary" @click="askPermission">Turn on</button>
			<button type="button" class="tg-icon-btn" aria-label="Not now" title="Not now" @click="dismissOffer"><X :size="15" /></button>
		</div>
		<div ref="scroller" class="tg-list__scroll" role="listbox" aria-label="Conversations">
			<div v-if="searching && state.search.meaningError" class="tg-list__notice" role="status">
				<Sparkles :size="14" /> {{ state.search.meaningError }}
			</div>
			<div v-if="state.listError" class="tg-list__notice tg-list__notice--error" role="alert">
				<CircleAlert :size="14" /> {{ state.listError }}
			</div>
			<template v-for="row in rows" :key="row.ref">
				<div v-if="row.header" class="tg-list__group">{{ row.header }}</div>
				<MessageRow :email-ref="row.ref" :show-folder="searching" :show-account="mixed" :outgoing="outgoing"
					:selected="emails.get(row.ref) ? threadRefOf(emails.get(row.ref)!) === state.selectedThread : false"
					:fresh="state.fresh.has(row.ref)"
					@open="open(row.ref)" />
			</template>
			<div v-if="(state.listLoading || !state.booted) && rows.length === 0 && !signedOut" class="tg-list__skeleton" aria-hidden="true">
				<div v-for="n in 9" :key="n" class="tg-list__skelrow">
					<span class="tg-skel" style="width: 38%; height: 11px" />
					<span class="tg-skel" style="width: 72%; height: 10px" />
					<span class="tg-skel" style="width: 88%; height: 10px" />
				</div>
			</div>
			<div v-else-if="signedOut" class="tg-empty">
				<LogIn :size="30" />
				<span>{{ firstSignedOut ? 'Signed out' : 'Not reachable' }}</span>
				<a v-if="firstSignedOut && firstSignedOut.auth === 'oauth'" class="tg-btn tg-btn--primary" :href="connectUrl({ account: firstSignedOut.id })">Sign in</a>
			</div>
			<div v-else-if="!state.listLoading && rows.length === 0 && !state.listError" class="tg-empty">
				<SearchX v-if="searching" :size="30" /><Inbox v-else :size="30" />
				<span>{{ searching ? 'No results' : 'No conversations' }}</span>
			</div>
			<div v-if="state.listLoading && rows.length > 0 && hasMore()" class="tg-list__more" aria-hidden="true"><RefreshCw :size="14" class="tg-spin" /></div>
			<div ref="sentinel" class="tg-list__sentinel" />
		</div>
	</section>
</template>

<style scoped>
.tg-list { display: flex; flex-direction: column; min-width: 0; min-height: 0; height: 100%; border-right: 1px solid var(--tg-hairline); background: var(--tg-bg); }
.tg-list__head { padding: 10px 14px 10px 16px; display: flex; flex-direction: column; gap: 10px; border-bottom: 1px solid var(--tg-hairline); }
.tg-list__titlebar { display: flex; align-items: center; gap: 4px; min-height: 36px; }
.tg-list__menu { margin-left: -6px; }
.tg-list__titles { flex: 1; min-width: 0; }
.tg-list__title { display: flex; align-items: baseline; gap: 8px; margin: 0; font-size: 17px; line-height: 1.25; font-weight: 600; letter-spacing: -.01em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-list__name { overflow: hidden; text-overflow: ellipsis; }
.tg-list__unread { font-size: 13px; font-weight: 500; color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-list__subtitle { font-size: 12px; color: var(--tg-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-list__scroll { flex: 1; overflow-y: auto; overscroll-behavior: contain; padding-bottom: 80px; }
/* Date headers scroll with the rows: a sticky header would cover the row
   under it while scrolling, and the selected row when j/k brings it to the top. */
.tg-list__group { padding: 12px 16px 5px 26px; border-bottom: 1px solid var(--tg-hairline); font-size: 12px; font-weight: 600; color: var(--tg-muted); background: var(--tg-bg); }
.tg-list__notice { display: flex; align-items: center; gap: 8px; margin: 10px 12px 2px; padding: 8px 12px; border-radius: var(--tg-radius); font-size: 13px; background: var(--tg-hover); color: var(--tg-muted); }
.tg-list__notice--error { color: var(--tg-error); background: var(--tg-error-bg); }
.tg-list__skelrow { display: flex; flex-direction: column; gap: 9px; padding: 15px 16px 15px 26px; border-bottom: 1px solid var(--tg-hairline); }
.tg-list__offer { display: flex; align-items: center; gap: 8px; padding: 8px 10px 8px 16px; border-bottom: 1px solid var(--tg-hairline); background: var(--tg-selected); font-size: 13px; }
.tg-list__offer > svg { color: var(--tg-primary); flex: none; }
.tg-list__offertext { flex: 1; min-width: 0; }
.tg-root .tg-list__offer .tg-btn { height: 28px; padding: 0 10px; font-size: 12.5px; }
.tg-list__more { display: flex; justify-content: center; padding: 14px; color: var(--tg-muted); }
.tg-list__sentinel { height: 1px; }
</style>
