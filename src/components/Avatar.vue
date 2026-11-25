<!-- A round avatar with initials, coloured by a hash of the address. -->
<script setup lang="ts">
import { computed } from 'vue'
import type { EmailAddress } from '../jmap/types'
import { hueOf, initials } from '../mail/address'

const props = withDefaults(defineProps<{ address: EmailAddress | null | undefined, size?: number }>(), { size: 36 })
const hue = computed(() => hueOf(props.address?.email ?? ''))
const text = computed(() => initials(props.address))
</script>

<template>
	<span class="tg-avatar" aria-hidden="true"
		:style="{ '--h': hue, width: `${size}px`, height: `${size}px`, fontSize: `${Math.round(size * 0.38)}px` }">
		{{ text }}
	</span>
</template>

<style scoped>
.tg-avatar {
	display: inline-flex; align-items: center; justify-content: center; flex: none;
	border-radius: 50%; font-weight: 650; letter-spacing: .02em; user-select: none;
	background: hsl(var(--h) var(--tg-av-sat) var(--tg-av-bg));
	color: hsl(var(--h) var(--tg-av-sat) var(--tg-av-fg));
}
</style>
