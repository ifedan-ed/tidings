/** Contact details from a sender's signature, checked in Nextcloud Contacts over CardDAV. */
import { expect, test } from '@playwright/test'
import { openApp, row, shot, unique } from './support/app'
import { allContacts, deleteContactsMatching } from './support/dav'
import { env } from './support/env'
import { deliver } from './support/seed.mjs'

test.describe.configure({ mode: 'serial' })

test('add, then update, a contact from the signature', async ({ page }, info) => {
	await deleteContactsMatching(env('MAIL_USER2'))
	const subject = unique('Rollout plan')
	const body = 'Hi,\n\nthe rollout plan is attached.\n\n-- \nTest Two\nHead of Rollout | Contoso GmbH\nUnter den Linden 5\n10117 Berlin\nTel: +49 30 1234 5678\nwww.contoso.example\n'
	await deliver({ fromUser: env('MAIL_USER2'), fromPass: env('MAIL_PASS2'), to: env('MAIL_USER'), subject, body })
	await openApp(page)
	await row(page, subject).click({ timeout: 30_000 })
	await page.locator('.tg-card__details').click()
	const dialog = page.getByRole('dialog', { name: 'Add to Contacts' })
	await expect(dialog.getByLabel('Name')).toHaveValue('Test Two')
	await expect(dialog.getByLabel('Phone')).toHaveValue('+49 30 1234 5678')
	await expect(dialog.getByLabel('Company')).toHaveValue('Contoso GmbH')
	await expect(dialog.getByLabel('Job title')).toHaveValue('Head of Rollout')
	await expect(dialog.getByLabel('Address')).toHaveValue('Unter den Linden 5, 10117 Berlin')
	await shot(page, info, 'contact-from-signature')
	// Nothing is saved before Save.
	expect(await allContacts()).not.toContain(env('MAIL_USER2'))
	await dialog.getByLabel('Name').fill('Two Test')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Saved to Contacts' })).toBeVisible()
	await expect.poll(async () => allContacts()).toContain('ORG:Contoso GmbH')
	let cards = await allContacts()
	expect(cards).toContain('FN:Two Test')
	expect(cards).toContain('+49 30 1234 5678')
	// Now known: the same button updates the one card.
	await page.locator('.tg-card__details', { hasText: 'Update contact' }).click()
	const update = page.getByRole('dialog', { name: 'Update contact' })
	await update.getByLabel('Job title').fill('Director of Rollout')
	await update.getByRole('button', { name: 'Save' }).click()
	await expect(page.locator('.tg-toast', { hasText: 'Contact updated' })).toBeVisible()
	await expect.poll(async () => allContacts()).toContain('TITLE:Director of Rollout')
	cards = await allContacts()
	expect(cards.split(env('MAIL_USER2')).length - 1).toBe(1)
	await deleteContactsMatching(env('MAIL_USER2'))
})
