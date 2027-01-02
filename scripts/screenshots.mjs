// Takes the App Store screenshots from the running app: `mise run screenshots`.
//
// It drives the real thing, so it also proves the whole flow works: it chooses a
// template, opens Epistola's form, submits it, and waits until the letter is in
// the folder. A step that breaks fails the run.
//
// Needs the local setup running (local/setup.sh) and an Epistola Suite with the
// demo data. The images go to screenshots/, which appinfo/info.xml points the
// App Store at; commit them with the release.
//
// Everything that depends on the demo data is here, at the top. Each value can
// be overridden from the environment.

import { chromium } from 'playwright'
import { mkdir, rm } from 'node:fs/promises'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const config = {
	baseUrl: process.env.NEXTCLOUD_URL ?? 'http://localhost:8080',
	user: process.env.SCREENSHOT_USER ?? 'alice',
	password: process.env.SCREENSHOT_PASSWORD ?? 'alice-password',
	// Emptied and created again on every run, so the Files screenshot shows this run only.
	folder: process.env.SCREENSHOT_FOLDER ?? 'Correspondentie',
	catalog: process.env.SCREENSHOT_CATALOG ?? 'Epistola Demo Catalog',
	template: process.env.SCREENSHOT_TEMPLATE ?? 'Simple Letter',
	recipient: process.env.SCREENSHOT_RECIPIENT ?? 'Bob',
	// What the person types on Epistola's form for that template, by field label;
	// the first field with the label is filled.
	form: {
		Subject: 'Uw aanvraag parkeervergunning',
		Body: 'Wij hebben uw aanvraag ontvangen en in behandeling genomen.',
		City: 'Utrecht',
	},
}

const out = process.env.SCREENSHOT_DIR ?? join(dirname(fileURLToPath(import.meta.url)), '..', 'screenshots')
const viewport = { width: 1440, height: 900 }

const dav = `${config.baseUrl}/remote.php/dav/files/${encodeURIComponent(config.user)}/${encodeURIComponent(config.folder)}`
const auth = { Authorization: 'Basic ' + Buffer.from(`${config.user}:${config.password}`).toString('base64') }

async function freshFolder() {
	await fetch(dav, { method: 'DELETE', headers: auth })
	const made = await fetch(dav, { method: 'MKCOL', headers: auth })
	if (!made.ok) {
		throw new Error(`Could not create /${config.folder} for ${config.user}: ${made.status}. Is the local setup running?`)
	}
	const found = await fetch(dav, {
		method: 'PROPFIND',
		headers: { ...auth, Depth: '0', 'Content-Type': 'application/xml' },
		body: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const id = (await found.text()).match(/<oc:fileid>(\d+)<\/oc:fileid>/)?.[1]
	if (id === undefined) {
		throw new Error(`No file id for /${config.folder}`)
	}
	return id
}

async function main() {
	await mkdir(out, { recursive: true })
	await rm(join(out, 'failed.png'), { force: true })
	const folderId = await freshFolder()

	// The full browser, not the headless shell: only it draws the PDF in the form's preview.
	const browser = await chromium.launch({ channel: 'chromium' })
	const page = await browser.newPage({ viewport })
	const shot = async (name) => {
		await page.mouse.move(viewport.width - 4, viewport.height - 4)
		await page.waitForTimeout(600)
		await page.screenshot({ path: join(out, `${name}.png`) })
		console.log(`screenshots/${name}.png`)
	}

	try {
		await page.goto(`${config.baseUrl}/login`)
		await page.fill('input[name=user]', config.user)
		await page.fill('input[name=password]', config.password)
		await page.click('button[type=submit]')
		await page.waitForURL((url) => !url.pathname.startsWith('/login'))

		// 1. Choosing a template, a recipient and the folder.
		await page.goto(`${config.baseUrl}/apps/epistola/?folderId=${folderId}`)
		await page.locator('.app-navigation').getByText(config.catalog, { exact: true }).click()
		await page.locator('.template', { hasText: config.template }).first().click()
		const recipient = page.locator('.start input[role=combobox]')
		await recipient.waitFor()
		await recipient.click()
		const searched = page.waitForResponse((r) => r.url().includes('/apps/epistola/api/contacts'))
		await recipient.pressSequentially(config.recipient, { delay: 80 })
		await searched
		await page.locator('.vs__dropdown-option', { hasText: config.recipient }).first().click()
		await shot('1-choose-a-template')

		// 2. Epistola's form, prefilled, with its preview.
		await page.locator('.start button[type=submit]').click()
		await page.waitForURL((url) => !url.href.startsWith(config.baseUrl) || url.pathname.includes('/apps/epistola/form/'))
		// Inside Nextcloud when this Epistola allows it, else a page of its own (ADR 0007).
		const form = page.url().startsWith(config.baseUrl) ? page.frameLocator('iframe.form-page__frame') : page
		await form.getByRole('button', { name: 'Submit' }).waitFor()
		await page.waitForLoadState('networkidle')
		for (const [label, value] of Object.entries(config.form)) {
			// A required field's label ends in an asterisk, so match on how it starts.
			await form.getByLabel(new RegExp(`^\\s*${label}\\b`)).first().fill(value)
		}
		await form.getByRole('button', { name: 'Refresh' }).click()
		await form.locator('[data-form-preview-frame]:not([hidden])').waitFor({ timeout: 30000 })
		await page.waitForTimeout(3000)
		await shot('2-complete-the-form')

		// 3. Back in Nextcloud, once the collector has delivered it.
		await form.getByRole('button', { name: 'Submit' }).click()
		await page.waitForURL((url) => url.href.startsWith(`${config.baseUrl}/apps/epistola/return`), { timeout: 30000 })
		await page.getByText('Your document is ready').waitFor({ timeout: 180000 })
		await shot('3-the-document-is-ready')

		// 4. The letter in the folder, tagged.
		await page.goto(`${config.baseUrl}/apps/files/files?dir=/${encodeURIComponent(config.folder)}`)
		await page.locator('[data-cy-files-list-row]', { hasText: config.template }).first().waitFor()
		await page.waitForLoadState('networkidle')
		await shot('4-in-your-files')

		// 5. Starting from the Files app's New menu.
		await page.getByRole('button', { name: 'New', exact: true }).first().click()
		await page.getByRole('menuitem', { name: 'Document from template' }).waitFor()
		await shot('5-from-the-new-menu')
	} catch (e) {
		await page.screenshot({ path: join(out, 'failed.png') }).catch(() => undefined)
		throw new Error(`${e.message}\nThe page at the time is in screenshots/failed.png (not committed).`)
	} finally {
		await browser.close()
	}
}

main().catch((e) => {
	console.error(e.message)
	process.exit(1)
})
