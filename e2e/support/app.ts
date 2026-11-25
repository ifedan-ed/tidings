/** Page helpers shared by the specs. */
import { expect, type Page, type TestInfo } from '@playwright/test'
import { mkdirSync } from 'node:fs'

/** Save a named screenshot under e2e/screenshots for review. */
export async function shot(page: Page, info: TestInfo, name: string) {
	mkdirSync('e2e/screenshots', { recursive: true })
	// Let transitions finish so the picture shows the settled screen.
	await page.waitForTimeout(400)
	await page.screenshot({ path: `e2e/screenshots/${info.project.name}-${name}.png` })
}

export async function hideWizard(page: Page) {
	await page.addInitScript(() => {
		document.addEventListener('DOMContentLoaded', () => {
			const style = document.createElement('style')
			style.textContent = '#firstrunwizard{display:none!important}'
			document.head.appendChild(style)
		})
	})
}

export async function openApp(page: Page) {
	await hideWizard(page)
	await page.goto('/apps/tidings/')
	await expect(page.locator('.tg-row').first()).toBeVisible()
}

export function row(page: Page, subject: string | RegExp) {
	return page.locator('.tg-row', { has: page.locator('.tg-row__subject', { hasText: subject }) })
}

/** The text inside the open message's frame(s). */
export async function frameText(page: Page): Promise<string> {
	const frames = page.locator('.tg-frame__iframe')
	await expect(frames.first()).toBeVisible()
	const texts = await frames.evaluateAll((els) => els.map((f) => (f as HTMLIFrameElement).contentDocument?.body?.innerText ?? ''))
	return texts.join('\n')
}

export function unique(label: string): string {
	return `${label} ${Date.now().toString(36)}`
}

/**
 * Date headers and rows of the list must never cover each other: at the
 * top, and after scrolling part of the way down.
 */
export async function expectNoListOverlap(page: Page) {
	const scroller = page.locator('.tg-list__scroll')
	for (const fraction of [0, 0.37]) {
		await scroller.evaluate((el, f) => el.scrollTo(0, el.scrollHeight * f), fraction)
		await page.waitForTimeout(150)
		const overlaps = await scroller.evaluate((el) => {
			const view = el.getBoundingClientRect()
			const boxes = [...el.querySelectorAll('.tg-list__group, .tg-row')]
				.map((n) => ({ name: (n.textContent ?? '').trim().slice(0, 30), r: n.getBoundingClientRect() }))
				.filter(({ r }) => r.bottom > view.top && r.top < view.bottom)
			const out: string[] = []
			for (let i = 0; i < boxes.length; i++) {
				for (let j = i + 1; j < boxes.length; j++) {
					const a = boxes[i].r, b = boxes[j].r
					if (Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 0.5) out.push(`${boxes[i].name} / ${boxes[j].name}`)
				}
			}
			return out
		})
		expect(overlaps).toEqual([])
	}
	await scroller.evaluate((el) => el.scrollTo(0, 0))
}
