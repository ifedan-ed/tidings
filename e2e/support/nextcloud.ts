/** Signing in to Nextcloud and connecting the mailbox through OAuth. */
import type { Page } from '@playwright/test'
import { env } from './env'

export async function loginNextcloud(page: Page, user = env('NC_USER'), pass = env('NC_PASS')) {
	// direct=1 shows the local login form even when single sign-on is set up.
	await page.goto('/login?direct=1')
	await page.locator('#user').fill(user)
	await page.locator('#password').fill(pass)
	await page.locator('#password').press('Enter')
	await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 90_000 })
}

/** Nextcloud's first-run wizard covers the page for new accounts; hide it. */
export async function hideFirstRunWizard(page: Page) {
	await page.context().addInitScript(() => {
		document.addEventListener('DOMContentLoaded', () => {
			const style = document.createElement('style')
			style.textContent = '#firstrunwizard{display:none!important}'
			document.head.appendChild(style)
		})
	})
}

/** The host the "sign in" button for the main mail server is labelled with. */
export const mainHost = () => new URL(env('JMAP_URL')).host

/**
 * On the mail server's own pages: sign in and allow access (in whichever
 * order the server shows them), until the browser is back in the app.
 */
export async function signInAtMailServer(page: Page, user: string, pass: string) {
	await page.waitForURL((u) => !u.pathname.startsWith('/apps/tidings') || u.pathname.includes('/oauth/'), { timeout: 30_000 })
	for (let step = 0; step < 6 && !/\/apps\/tidings\/?(\?.*)?$/.test(page.url()); step++) {
		const allow = page.locator('#allow-btn')
		const username = page.locator('#username')
		await Promise.race([
			allow.waitFor({ state: 'visible', timeout: 10_000 }),
			username.waitFor({ state: 'visible', timeout: 10_000 }),
			page.waitForURL(/\/apps\/tidings\/?(\?.*)?$/, { timeout: 10_000 }),
		]).catch(() => undefined)
		if (await allow.isVisible().catch(() => false)) {
			await allow.click()
		} else if (await username.isVisible().catch(() => false)) {
			await username.fill(user)
			await page.locator('#password').fill(pass)
			await page.locator('#submit-btn').click()
		}
		await page.waitForTimeout(500)
	}
	await page.waitForURL(/\/apps\/tidings\/?(\?.*)?$/, { timeout: 30_000 })
}

/** From the welcome screen, connect the first mailbox on the main server. */
export async function connectMailbox(page: Page, user = env('MAIL_USER'), pass = env('MAIL_PASS')) {
	await page.goto('/apps/tidings/')
	const connect = page.getByRole('link', { name: mainHost() })
	if (!(await connect.isVisible().catch(() => false))) return
	await connect.click()
	await signInAtMailServer(page, user, pass)
}
