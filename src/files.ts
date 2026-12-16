import { addNewFileMenuEntry, Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const documentIcon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm-1 7V3.5L18.5 9zM8 13h8v2H8zm0 4h5v2H8z"/></svg>'

// The folder the person is in becomes the document's destination; the app's own
// page asks for the template and the recipient.
addNewFileMenuEntry({
	id: 'epistola-document',
	displayName: t('epistola', 'Document from template'),
	iconSvgInline: documentIcon,
	order: 50,
	enabled: (folder) => (folder.permissions & Permission.CREATE) !== 0,
	handler: (folder) => {
		window.location.href = generateUrl('/apps/epistola/?folderId={folderId}', { folderId: String(folder.fileid ?? '') })
	},
})
