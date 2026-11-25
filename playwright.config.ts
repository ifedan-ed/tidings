/**
 * End-to-end tests against a real Nextcloud with the app installed and a
 * real JMAP server. Configure with environment variables (see README):
 * NC_URL, NC_USER, NC_PASS, MAIL_USER, MAIL_PASS, MAIL_USER2, MAIL_PASS2,
 * JMAP_URL. The global setup signs in to Nextcloud, connects the mailbox
 * through the mail server's OAuth page and seeds the mailbox.
 */
import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
	testDir: 'e2e',
	testMatch: /.*\.spec\.ts/,
	globalSetup: './e2e/global-setup.ts',
	timeout: 60_000,
	expect: { timeout: 15_000 },
	fullyParallel: false,
	workers: 1,
	retries: 0,
	reporter: [['list']],
	outputDir: 'test-results',
	use: {
		baseURL: process.env.NC_URL,
		storageState: 'e2e/.auth/state.json',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1600, height: 1000 } }, testIgnore: /(phone|perf)\.spec\.ts/ },
		// Speed comparison with Nextcloud Mail; run on demand: --project perf
		{ name: 'perf', use: { ...devices['Desktop Chrome'], viewport: { width: 1600, height: 1000 } }, testMatch: /perf\.spec\.ts/ },
		{ name: 'phone', use: { ...devices['Pixel 7'], viewport: { width: 390, height: 844 } }, testMatch: /phone\.spec\.ts/ },
	],
})
