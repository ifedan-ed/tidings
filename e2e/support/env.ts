/** Required settings for the e2e run; a missing one stops the run early. */
export function env(name: string): string {
	const value = process.env[name]
	if (!value) throw new Error(`Set ${name} for the e2e tests.`)
	return value
}
