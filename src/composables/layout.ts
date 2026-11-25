/**
 * Screen-size modes. Phone: one pane at a time. Tablet: list and reader,
 * folders in a drawer. Desktop: all three panes.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue'

export type LayoutMode = 'phone' | 'tablet' | 'desktop'

function modeFor(width: number): LayoutMode {
	if (width < 720) return 'phone'
	if (width < 1180) return 'tablet'
	return 'desktop'
}

export function useLayout() {
	const mode = ref<LayoutMode>(modeFor(window.innerWidth))
	const update = () => { mode.value = modeFor(window.innerWidth) }
	onMounted(() => window.addEventListener('resize', update, { passive: true }))
	onBeforeUnmount(() => window.removeEventListener('resize', update))
	return mode
}
