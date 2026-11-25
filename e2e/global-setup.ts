/**
 * Seed the test mailboxes, sign in to Nextcloud, connect the mailbox, and
 * keep the browser state for the tests.
 */
import { chromium, type FullConfig } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { env } from './support/env'
import { connectMailbox, hideFirstRunWizard, loginNextcloud } from './support/nextcloud'

export default async function globalSetup(config: FullConfig) {
	process.env.JMAP_USER = env('MAIL_USER')
	process.env.JMAP_PASS = env('MAIL_PASS')
	if (!process.env.E2E_NO_SEED) {
		const { seed } = await import('./support/seed.mjs')
		const { secondMailbox, thirdMailbox } = await import('./support/corpus.mjs')
		await seed({ wipe: true, fillerN: 280 })
		// The second and third mailboxes have mail of their own for the
		// multi-account tests.
		await seed({ wipe: true, user: env('MAIL_USER2'), pass: env('MAIL_PASS2'), mail: secondMailbox })
		await seed({ wipe: true, user: env('MAIL_USER3'), pass: env('MAIL_PASS3'), mail: thirdMailbox })
	}
	mkdirSync('e2e/.auth', { recursive: true })
	const browser = await chromium.launch()
	const page = await browser.newPage({ baseURL: config.projects[0].use.baseURL })
	await hideFirstRunWizard(page)
	await loginNextcloud(page)
	await connectMailbox(page)
	await page.context().storageState({ path: 'e2e/.auth/state.json' })
	await browser.close()
}
