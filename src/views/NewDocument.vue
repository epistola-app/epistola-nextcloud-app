<template>
	<NcContent app-name="epistola">
		<NcAppContent>
			<div class="new-document">
				<h2>{{ t('epistola', 'New document from template') }}</h2>
				<p class="new-document__intro">
					{{ t('epistola', 'Choose a template, who it is for and where it goes. Epistola opens a form, filled in with what Nextcloud knows, for you to complete. The finished PDF is saved in the folder.') }}
				</p>

				<NcNoteCard v-if="unavailable.length > 0" type="warning">
					{{ t('epistola', 'Templates from {connections} could not be loaded.', { connections: unavailable.join(', ') }) }}
				</NcNoteCard>

				<NcEmptyContent v-if="!loading && templates.length === 0 && unavailable.length === 0"
					:name="t('epistola', 'No templates yet')"
					:description="t('epistola', 'Ask your administrator to connect Nextcloud to Epistola.')" />

				<form v-else class="new-document__form" @submit.prevent="start">
					<NcSelect v-model="template"
						:input-label="t('epistola', 'Template')"
						:options="templateOptions"
						:loading="loading"
						:placeholder="t('epistola', 'Choose a template')"
						:clearable="false" />

					<NcSelect v-model="recipient"
						:input-label="t('epistola', 'Recipient (optional)')"
						:options="contactOptions"
						:loading="searching"
						:filterable="false"
						:placeholder="t('epistola', 'Search your contacts')"
						@search="search" />

					<div class="new-document__folder">
						<span class="new-document__label">{{ t('epistola', 'Save in') }}</span>
						<span class="new-document__path">{{ folder?.path ?? t('epistola', 'No folder chosen') }}</span>
						<NcButton variant="secondary" @click="chooseFolder">
							{{ t('epistola', 'Choose folder') }}
						</NcButton>
					</div>

					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>

					<NcButton variant="primary" type="submit" :disabled="!canStart">
						<template v-if="starting" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('epistola', 'Open the form') }}
					</NcButton>
				</form>
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import type { ContactSummary, TemplateChoice } from '../api.ts'

import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { errorMessage, fetchTemplates, searchContacts, startDocument } from '../api.ts'

const initial = loadState<{ folderId: number | null, folderPath: string | null }>('epistola', 'start')

const templates = ref<TemplateChoice[]>([])
const unavailable = ref<string[]>([])
const loading = ref(true)
// NcSelect shows an option's `label` and does not pass a label function on.
type Labelled<T> = T & { label: string }
const template = ref<Labelled<TemplateChoice> | null>(null)
const contacts = ref<ContactSummary[]>([])
const searching = ref(false)
const recipient = ref<Labelled<ContactSummary> | null>(null)
const folder = ref<{ id: number, path: string } | null>(initial.folderId !== null && initial.folderPath !== null ? { id: initial.folderId, path: initial.folderPath } : null)
const starting = ref(false)
const error = ref('')

const canStart = computed(() => template.value !== null && folder.value !== null && !starting.value)
const severalConnections = computed(() => new Set(templates.value.map((c) => c.connectionId)).size > 1)
const templateOptions = computed(() => templates.value.map((choice) => ({ ...choice, label: templateLabel(choice) })))
const contactOptions = computed(() => contacts.value.map((contact) => ({ ...contact, label: contactLabel(contact) })))

function templateLabel(choice: TemplateChoice): string {
	const where = severalConnections.value ? `${choice.connectionLabel}: ${choice.catalogName}` : choice.catalogName
	return `${choice.templateName} (${where})` + (choice.draft ? ' · ' + t('epistola', 'draft') : '')
}

function contactLabel(contact: ContactSummary): string {
	return [contact.name, contact.organisation || contact.email].filter(Boolean).join(' · ')
}

onMounted(async () => {
	try {
		const result = await fetchTemplates()
		templates.value = result.templates
		unavailable.value = result.unavailable
	} catch (e) {
		error.value = errorMessage(e, t('epistola', 'The templates could not be loaded.'))
	} finally {
		loading.value = false
	}
})

let searchTimer: ReturnType<typeof setTimeout> | undefined
function search(query: string): void {
	clearTimeout(searchTimer)
	if (query.trim().length < 2) {
		return
	}
	searchTimer = setTimeout(async () => {
		searching.value = true
		try {
			contacts.value = await searchContacts(query)
		} finally {
			searching.value = false
		}
	}, 300)
}

async function chooseFolder(): Promise<void> {
	await getFilePickerBuilder(t('epistola', 'Where should the document be saved?'))
		.setMultiSelect(false)
		.allowDirectories(true)
		.setMimeTypeFilter(['httpd/unix-directory'])
		.startAt(folder.value?.path ?? '/')
		.addButton({
			label: t('epistola', 'Save here'),
			variant: 'primary',
			callback: (nodes) => {
				const chosen = nodes[0]
				if (chosen?.fileid !== undefined) {
					folder.value = { id: chosen.fileid, path: chosen.path }
				}
			},
		})
		.build()
		.pick()
		.catch(() => undefined)
}

async function start(): Promise<void> {
	if (!canStart.value || template.value === null || folder.value === null) {
		return
	}
	starting.value = true
	error.value = ''
	try {
		const started = await startDocument({
			connectionId: template.value.connectionId,
			catalog: template.value.catalog,
			templateKey: template.value.templateKey,
			folderId: folder.value.id,
			recipientId: recipient.value?.id ?? null,
		})
		if (started.nextUrl !== null) {
			window.location.href = started.nextUrl
		}
	} catch (e) {
		error.value = errorMessage(e, t('epistola', 'The document could not be started.'))
		starting.value = false
	}
}
</script>

<style scoped>
.new-document {
	max-width: 640px;
	margin: 0 auto;
	padding: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 4);
}

.new-document__intro {
	color: var(--color-text-maxcontrast);
	margin-bottom: calc(var(--default-grid-baseline) * 4);
}

.new-document__form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
}

.new-document__folder {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.new-document__label {
	font-weight: bold;
}

.new-document__path {
	flex: 1;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
</style>
