import { createAppConfig } from '@nextcloud/vite-config'

// Each entry becomes js/epistola-<name>.mjs, which PHP loads with Util::addScript.
export default createAppConfig({
	main: 'src/main.ts',
	form: 'src/form.ts',
	return: 'src/return.ts',
	admin: 'src/admin.ts',
	files: 'src/files.ts',
}, {
	// Styles travel inside the scripts, so no page needs a stylesheet of its own.
	// Relative injection gives every entry its own styles: plain inlining put them
	// all into one entry, and the other pages came out unstyled.
	inlineCSS: { relativeCSSInjection: true },
	extractLicenseInformation: false,
})
