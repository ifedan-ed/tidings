<!-- The Add account dialog (see AccountForm). -->
<script setup lang="ts">
import ModalDialog from './ModalDialog.vue'
import AccountForm from './AccountForm.vue'

const emit = defineEmits<{ close: [] }>()
</script>

<template>
	<ModalDialog title="Add account" @close="emit('close')">
		<AccountForm @done="emit('close')" />
	</ModalDialog>
</template>
