<!--
  Contact details found in a sender's signature, to check and edit before
  they go to Nextcloud Contacts. Saving fills in the existing contact with
  this address, or creates one.
-->
<script setup lang="ts">
import { reactive, ref } from 'vue'
import { CircleAlert, LoaderCircle } from '@lucide/vue'
import * as nc from '../api/nextcloud'
import type { SignatureDetails } from '../mail/signature'
import { known } from '../mail/contacts'
import { showSuccess } from '../util/toast'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ email: string, details: SignatureDetails, exists: boolean }>()
const emit = defineEmits<{ close: [] }>()
const form = reactive({ ...props.details })
const busy = ref(false)
const error = ref('')

async function save() {
	busy.value = true
	error.value = ''
	try {
		const result = await nc.upsertContact({ ...form, email: props.email })
		known.set(props.email.toLowerCase(), true)
		showSuccess(result === 'updated' ? 'Contact updated' : 'Saved to Contacts')
		emit('close')
	} catch (e) {
		error.value = nc.messageOf(e)
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<ModalDialog :title="exists ? 'Update contact' : 'Add to Contacts'" @close="emit('close')">
		<form class="tg-contact" @submit.prevent="save">
			<label class="tg-field"><span>Name</span><input v-model="form.name" class="tg-input" type="text"></label>
			<label class="tg-field"><span>Email</span><input class="tg-input" type="email" :value="email" readonly></label>
			<label class="tg-field"><span>Phone</span><input v-model="form.phone" class="tg-input" type="tel"></label>
			<div class="tg-contact__row">
				<label class="tg-field"><span>Job title</span><input v-model="form.title" class="tg-input" type="text"></label>
				<label class="tg-field"><span>Company</span><input v-model="form.org" class="tg-input" type="text"></label>
			</div>
			<label class="tg-field"><span>Address</span><input v-model="form.address" class="tg-input" type="text"></label>
			<label class="tg-field"><span>Website</span><input v-model="form.url" class="tg-input" type="text"></label>
			<p v-if="error" class="tg-contact__error" role="alert"><CircleAlert :size="14" /> {{ error }}</p>
			<div class="tg-contact__actions">
				<button type="button" class="tg-btn tg-btn--ghost" @click="emit('close')">Cancel</button>
				<button type="submit" class="tg-btn tg-btn--primary" :disabled="busy"><LoaderCircle v-if="busy" :size="14" class="tg-spin" /> Save</button>
			</div>
		</form>
	</ModalDialog>
</template>

<style scoped>
.tg-contact { display: flex; flex-direction: column; gap: 12px; }
.tg-contact__row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.tg-contact__actions { display: flex; justify-content: flex-end; gap: 8px; }
.tg-contact__error { display: flex; gap: 6px; margin: 0; font-size: 13px; color: var(--tg-error); }
.tg-root .tg-contact input[readonly] { background: var(--tg-hover); color: var(--tg-muted); }
@media (max-width: 480px) { .tg-contact__row { grid-template-columns: 1fr; } }
</style>
