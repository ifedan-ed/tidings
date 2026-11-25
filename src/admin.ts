/** The admin settings form (Administration > Groupware). */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const form = document.querySelector<HTMLFormElement>('#tidings-admin form')
const status = document.querySelector<HTMLElement>('#tidings-admin .tidings-admin__status')

form?.addEventListener('submit', async (e) => {
	e.preventDefault()
	const data = new FormData(form)
	const body: Record<string, string | number> = {
		jmapUrl: String(data.get('jmapUrl') ?? ''),
		oauthClientId: String(data.get('oauthClientId') ?? ''),
		indexerUrl: String(data.get('indexerUrl') ?? ''),
		linkThresholdMb: Number(data.get('linkThresholdMb') ?? 10),
	}
	const secret = String(data.get('indexerSecret') ?? '')
	if (secret) body.indexerSecret = secret
	if (status) status.textContent = '…'
	try {
		await axios.put(generateUrl('/apps/tidings/api/admin/settings'), body)
		if (status) status.textContent = 'Saved'
	} catch (err) {
		const message = (err as { response?: { data?: { error?: string } } }).response?.data?.error
		if (status) status.textContent = message ?? 'Not saved'
	}
})
