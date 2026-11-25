<!--
  Folders of every account, the unified inbox when there are several
  accounts, the compose button, and the way to add an account or open
  settings. Each account is its own section and can be folded away.
-->
<script setup lang="ts">
import { describeIndex, indexStatus, type IndexSummary } from '../search/indexStatus'
import { computed, ref } from 'vue'
import { AlarmClock, Sparkles, Archive, ChevronDown, Clock, File, Folder, Inbox, Inbox as Inboxes, LogIn, OctagonAlert, Plus, Send, Settings, SquarePen, Trash2, TriangleAlert } from '@lucide/vue'
import { connectedAccounts, state, type MailAccount } from '../mail/state'
import { openMailbox, openUnified, roleMailbox } from '../mail/store'
import { mailboxLabel, orderMailboxes } from '../mail/mailboxes'
import { compose } from '../mail/composer'
import { connectUrl } from '../api/nextcloud'

defineEmits<{ settings: [], 'add-account': [] }>()

/** The search-by-meaning state of an account, when it is on. */
function indexOf(acct: string): IndexSummary | null {
	const s = indexStatus.byAccount[acct]
	return state.semanticEnabled && s ? describeIndex(s, indexStatus.problem) : null
}

const icons: Record<string, unknown> = { inbox: Inbox, snoozed: AlarmClock, scheduled: Clock, drafts: File, sent: Send, archive: Archive, junk: OctagonAlert, trash: Trash2 }
/** Unread counts in these folders are noise; Drafts shows how many drafts there are. */
const quiet = new Set(['sent', 'trash', 'archive', 'junk', 'snoozed'])

const multi = computed(() => state.accounts.length > 1)
/** The combined folders: every role that at least one account has, inbox first. */
const COMBINED: { role: string, label: string }[] = [
	{ role: 'inbox', label: 'All inboxes' }, { role: 'sent', label: 'All Sent' }, { role: 'drafts', label: 'All Drafts' },
	{ role: 'archive', label: 'All Archive' }, { role: 'junk', label: 'All Junk' }, { role: 'trash', label: 'All Trash' },
]
const combined = computed(() => COMBINED.filter(({ role }) => connectedAccounts().some((a) => roleMailbox(a.id, role))))
/** Unread across inboxes; how many drafts across Drafts; nothing elsewhere. */
function combinedCount(role: string): number {
	if (role !== 'inbox' && role !== 'drafts') return 0
	return connectedAccounts().reduce((n, a) => {
		const m = roleMailbox(a.id, role)
		return n + (m ? (role === 'drafts' ? m.totalEmails : m.unreadEmails) : 0)
	}, 0)
}
const isCombined = (role: string) => state.view?.kind === 'unified' && state.view.role === role

function current(a: MailAccount, mailboxId: string): boolean {
	return state.view?.kind === 'mailbox' && state.view.account === a.id && state.view.mailboxId === mailboxId
}

function countFor(role: string | null, unread: number, total: number): number {
	if (role === 'drafts' || role === 'scheduled') return total
	return quiet.has(role ?? '') ? 0 : unread
}

// Folded accounts are remembered in this browser only.
const FOLD_KEY = 'tidings:folded'
function readFolded(): Set<string> {
	try { return new Set(JSON.parse(localStorage.getItem(FOLD_KEY) ?? '[]')) } catch { return new Set() }
}
const folded = ref(readFolded())
function toggleFold(id: string) {
	const next = new Set(folded.value)
	if (next.has(id)) next.delete(id)
	else next.add(id)
	folded.value = next
	try { localStorage.setItem(FOLD_KEY, JSON.stringify([...next])) } catch { /* private mode */ }
}
</script>

<template>
	<nav class="tg-side" aria-label="Folders">
		<div class="tg-side__top">
			<button class="tg-btn tg-btn--primary tg-side__compose" type="button" title="New message (c)" :disabled="connectedAccounts().length === 0" @click="compose()">
				<SquarePen :size="16" /> New message
			</button>
		</div>
		<div class="tg-side__scroll">
			<ul v-if="multi" class="tg-side__folders tg-side__combined">
				<li v-for="c in combined" :key="c.role">
					<button type="button" class="tg-side__item" :class="{ 'is-active': isCombined(c.role), 'tg-side__unified': c.role === 'inbox' }"
						:aria-current="isCombined(c.role) ? 'page' : undefined" @click="openUnified(c.role)">
						<component :is="c.role === 'inbox' ? Inboxes : icons[c.role]" :size="16" class="tg-side__icon" />
						<span class="tg-side__label">{{ c.label }}</span>
						<span v-if="combinedCount(c.role)" class="tg-side__count" :class="{ 'is-strong': c.role === 'inbox' }">
							{{ combinedCount(c.role) > 9999 ? '9999+' : combinedCount(c.role) }}
						</span>
					</button>
				</li>
			</ul>
			<section v-for="a in state.accounts" :key="a.id" class="tg-side__account" :data-account="a.username">
				<button type="button" class="tg-side__acct" :aria-expanded="!folded.has(a.id)" :title="a.username" @click="toggleFold(a.id)">
					<span class="tg-acct-dot" :style="{ '--h': a.hue }" />
					<span class="tg-side__acctname">{{ a.username || a.server }}</span>
					<span v-if="indexOf(a.id)" class="tg-side__index" :class="`is-${indexOf(a.id)!.tone}`" role="img"
						:aria-label="`Search by meaning: ${indexOf(a.id)!.label}`" :title="`Search by meaning: ${indexOf(a.id)!.label}\n${indexOf(a.id)!.detail}`">
						<Sparkles :size="12" />
					</span>
					<ChevronDown :size="14" class="tg-side__chev" :class="{ 'is-folded': folded.has(a.id) }" />
				</button>
				<template v-if="!folded.has(a.id)">
					<div v-if="!a.connected" class="tg-side__problem">
						<span class="tg-side__problemtext" :title="a.error"><TriangleAlert :size="14" /> {{ a.needsSignIn ? 'Signed out' : 'Not reachable' }}</span>
						<a v-if="a.needsSignIn && a.auth === 'oauth'" class="tg-btn tg-side__signin" :href="connectUrl({ account: a.id })"><LogIn :size="14" /> Sign in</a>
						<button v-else-if="a.needsSignIn" type="button" class="tg-btn tg-side__signin" @click="$emit('add-account')"><LogIn :size="14" /> Sign in</button>
					</div>
					<ul v-else class="tg-side__folders">
						<template v-if="a.mailboxes.length">
							<li v-for="{ mailbox, depth } in orderMailboxes(a.mailboxes)" :key="mailbox.id">
								<button type="button" class="tg-side__item"
									:class="{ 'is-active': current(a, mailbox.id) }"
									:style="{ paddingLeft: `${10 + depth * 14}px` }"
									:aria-current="current(a, mailbox.id) ? 'page' : undefined"
									@click="openMailbox(a.id, mailbox.id)">
									<component :is="icons[mailbox.role ?? ''] ?? Folder" :size="16" class="tg-side__icon" />
									<span class="tg-side__label">{{ mailboxLabel(mailbox) }}</span>
									<span v-if="countFor(mailbox.role, mailbox.unreadEmails, mailbox.totalEmails)" class="tg-side__count" :class="{ 'is-strong': mailbox.role === 'inbox' }">
										{{ countFor(mailbox.role, mailbox.unreadEmails, mailbox.totalEmails) }}
									</span>
								</button>
							</li>
						</template>
						<li v-else v-for="n in 5" :key="n" class="tg-side__skel"><span class="tg-skel" /></li>
					</ul>
				</template>
			</section>
		</div>
		<footer class="tg-side__foot">
			<button class="tg-btn tg-btn--ghost tg-side__add" type="button" @click="$emit('add-account')"><Plus :size="16" /> Add account</button>
			<button class="tg-icon-btn" type="button" aria-label="Settings" title="Settings" @click="$emit('settings')"><Settings :size="17" /></button>
		</footer>
	</nav>
</template>

<style scoped>
.tg-side {
	display: flex; flex-direction: column; min-height: 0; height: 100%;
	background: var(--tg-pane);
	border-right: 1px solid var(--tg-hairline);
}
.tg-side__top { padding: 12px 12px 8px; }
.tg-side__compose { width: 100%; height: 36px; justify-content: flex-start; padding: 0 12px; font-size: 14px; }
.tg-side__scroll { flex: 1; overflow-y: auto; padding: 2px 8px 12px; }
.tg-side__account { margin-top: 10px; }
.tg-side__acct {
	display: flex; align-items: center; gap: 8px; width: 100%; height: 28px; margin: 0; padding: 0 8px; min-height: 0;
	border: 0; border-radius: 6px; background: transparent; color: var(--tg-muted);
	font: 600 12px var(--tg-font); text-align: left; cursor: pointer;
}
.tg-side__acct:hover { color: var(--tg-text); }
.tg-side__index { display: inline-flex; flex: none; color: var(--tg-muted); opacity: .7; }
.tg-side__index.is-working { color: var(--tg-primary); opacity: 1; animation: tg-index-pulse 1.6s ease-in-out infinite; }
.tg-side__index.is-error { color: var(--tg-error); opacity: 1; }
@keyframes tg-index-pulse { 50% { opacity: .35; } }
@media (prefers-reduced-motion: reduce) { .tg-side__index.is-working { animation: none; } }
.tg-side__acctname { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-side__chev { opacity: 0; transition: transform .15s, opacity .12s; flex: none; }
.tg-side__acct:hover .tg-side__chev, .tg-side__acct:focus-visible .tg-side__chev, .tg-side__chev.is-folded { opacity: 1; }
.tg-side__chev.is-folded { transform: rotate(-90deg); }
.tg-side__folders { list-style: none; margin: 2px 0 0; padding: 0; }
.tg-side__item {
	display: flex; align-items: center; gap: 10px; width: 100%; height: 32px; margin: 1px 0; min-height: 0;
	padding-right: 10px; border: 0; border-radius: 6px; background: transparent; color: var(--tg-text);
	font: 400 14px var(--tg-font); text-align: left; cursor: pointer;
}
.tg-side__combined .tg-side__item { padding-left: 10px; }
.tg-side__item:hover { background: var(--tg-hover); }
.tg-side__item.is-active { background: var(--tg-selected); font-weight: 500; }
.tg-side__icon { flex: none; color: var(--tg-muted); }
.tg-side__item.is-active .tg-side__icon { color: var(--tg-primary); }
.tg-side__label { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-side__count { font-size: 12px; color: var(--tg-muted); font-variant-numeric: tabular-nums; }
.tg-side__count.is-strong { color: var(--tg-primary); font-weight: 600; }
.tg-side__skel { padding: 8px 10px; }
.tg-side__skel span { height: 14px; }
.tg-side__problem { display: flex; align-items: center; gap: 8px; padding: 6px 8px 6px 10px; font-size: 13px; color: var(--tg-muted); }
.tg-side__problemtext { flex: 1; display: inline-flex; align-items: center; gap: 6px; min-width: 0; }
.tg-root .tg-side__signin { height: 28px; padding: 0 10px; font-size: 12.5px; text-decoration: none; }
.tg-side__foot { display: flex; align-items: center; gap: 4px; padding: 8px 8px 10px; border-top: 1px solid var(--tg-hairline); }
.tg-root .tg-side__add { flex: 1; justify-content: flex-start; height: 32px; padding: 0 10px; color: var(--tg-muted); font-weight: 400; }
.tg-root .tg-side__add:hover { color: var(--tg-text); }
</style>
