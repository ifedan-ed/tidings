/**
 * Entry point: read the page's initial state, mount the app, start mail.
 */
// Shared styles first, so component styles that refine them come later in
// the bundled stylesheet and win ties.
import './styles/main.css'
import { createApp } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import App from './App.vue'
import { boot, type Boot } from './mail/accounts'

const initial = loadState<Boot>('tidings', 'boot')
createApp(App).mount('#tidings-app')
void boot(initial)
