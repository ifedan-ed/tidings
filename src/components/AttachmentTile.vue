<!-- A downloadable attachment. The file is fetched with the account's credentials. -->
<script setup lang="ts">
import { computed, ref } from 'vue'
import { Download, File, FileText, Image, LoaderCircle } from '@lucide/vue'
import type { EmailBodyPart } from '../jmap/types'
import { fileSize } from '../util/format'
import { client, handleError } from '../mail/state'

const props = defineProps<{ part: EmailBodyPart, acct: string }>()
const busy = ref(false)
const icon = computed(() => (props.part.type.startsWith('image/') ? Image : /pdf|text|document|word|sheet/.test(props.part.type) ? FileText : File))
const name = computed(() => props.part.name || 'attachment')

async function download() {
	if (!props.part.blobId) return
	busy.value = true
	try {
		const url = await client(props.acct).blobObjectUrl(props.part.blobId, name.value, props.part.type)
		const a = document.createElement('a')
		a.href = url
		a.download = name.value
		a.click()
	} catch (e) {
		handleError(e, props.acct)
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<button type="button" class="tg-att" :title="name" @click="download">
		<span class="tg-att__icon"><component :is="icon" :size="16" /></span>
		<span class="tg-att__text">
			<span class="tg-att__name">{{ name }}</span>
			<span class="tg-att__size">{{ fileSize(part.size) }}</span>
		</span>
		<LoaderCircle v-if="busy" :size="15" class="tg-spin" />
		<Download v-else :size="15" class="tg-att__dl" />
	</button>
</template>

<style scoped>
.tg-att {
	display: inline-flex; align-items: center; gap: 10px; max-width: 280px; height: 46px; margin: 0; min-height: 0;
	padding: 0 12px 0 7px; border-radius: var(--tg-radius); border: 1px solid var(--tg-border); background: var(--tg-bg);
	color: var(--tg-text); cursor: pointer; text-align: left; transition: border-color .12s, background .12s;
}
.tg-att:hover { border-color: var(--tg-border-strong); background: var(--tg-hover); }
.tg-att__icon { width: 32px; height: 32px; border-radius: 6px; display: flex; align-items: center; justify-content: center; background: var(--tg-soft); color: var(--tg-muted); flex: none; }
.tg-att__text { display: flex; flex-direction: column; min-width: 0; }
.tg-att__name { font-size: 13px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tg-att__size { font-size: 11.5px; color: var(--tg-muted); }
.tg-att__dl { color: var(--tg-muted); flex: none; }
</style>
