/** Run the app's background job now, instead of waiting for cron. */
import { execFileSync } from 'node:child_process'

const occ = (...args: string[]) => execFileSync('docker', ['exec', '-u', 'www-data', 'nextcloud-aio-nextcloud', 'php', 'occ', ...args], { encoding: 'utf8' })

export function runMailJobs() {
	const list = occ('background-job:list', '--class=OCA\\Tidings\\BackgroundJob\\RunMailJobs', '--output=json')
	const id = (JSON.parse(list) as { id: number | string }[])[0]?.id
	if (!id) throw new Error('The mail job is not registered.')
	occ('background-job:execute', String(id), '--force-execute')
}
