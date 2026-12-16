import { addNewFileMenuEntry, Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import epistolaIcon from './assets/epistola-icon.svg?raw'

// The folder the person is in becomes the document's destination; the app's own
// page asks for the template and the recipient.
addNewFileMenuEntry({
	id: 'epistola-document',
	displayName: t('epistola', 'Document from template'),
	iconSvgInline: epistolaIcon,
	order: 50,
	enabled: (folder) => (folder.permissions & Permission.CREATE) !== 0,
	handler: (folder) => {
		window.location.href = generateUrl('/apps/epistola/?folderId={folderId}', { folderId: String(folder.fileid ?? '') })
	},
})
