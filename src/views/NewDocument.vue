<template>
	<NcContent app-name="epistola">
		<NcAppNavigation :aria-label="t('epistola', 'Catalogs')">
			<template #list>
				<NcAppNavigationCaption :name="t('epistola', 'Catalogs')" />
				<NcAppNavigationItem v-for="option in catalogOptions"
					:key="option.key"
					:name="option.label"
					:active="catalog?.key === option.key"
					@click="catalog = option">
					<template #icon>
						<NcIconSvgWrapper :path="mdiBookOpenPageVariantOutline" />
					</template>
					<template #counter>
						<NcCounterBubble :count="option.count" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>

		<NcAppContent :page-heading="t('epistola', 'New document')">
			<div class="new-document">
				<header class="new-document__header">
					<img class="new-document__logo" :src="logoUrl" alt="">
					<div class="new-document__heading">
						<h2>{{ catalog?.label ?? t('epistola', 'New document') }}</h2>
						<p>{{ t('epistola', 'Choose a template. Epistola opens its form, filled in with what Nextcloud knows, and the finished PDF is saved in your folder.') }}</p>
					</div>
				</header>

				<NcNoteCard v-if="unavailable.length > 0" type="warning">
					{{ t('epistola', 'Templates from {connections} could not be loaded.', { connections: unavailable.join(', ') }) }}
				</NcNoteCard>
				<NcNoteCard v-if="error && template === null" type="error">
					{{ error }}
				</NcNoteCard>

				<NcEmptyContent v-if="loading" :name="t('epistola', 'Loading templates')">
					<template #icon>
						<NcLoadingIcon />
					</template>
				</NcEmptyContent>

				<NcEmptyContent v-else-if="templates.length === 0 && unavailable.length === 0"
					:name="t('epistola', 'No templates yet')"
					:description="t('epistola', 'Ask your administrator to connect Nextcloud to Epistola.')">
					<template #icon>
						<img :src="logoUrl" alt="">
					</template>
				</NcEmptyContent>

				<template v-else-if="catalog !== null">
					<NcTextField v-model="query"
						class="new-document__search"
						type="search"
						:label="t('epistola', 'Search templates')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMagnify" :size="20" />
						</template>
					</NcTextField>

					<ul v-if="visibleTemplates.length > 0" class="templates" :aria-label="t('epistola', 'Templates')">
						<li v-for="choice in visibleTemplates" :key="choice.templateKey">
							<button type="button"
								class="template"
								:class="{ 'template--selected': template?.templateKey === choice.templateKey }"
								:aria-pressed="template?.templateKey === choice.templateKey"
								@click="choose(choice)">
								<span class="template__title">
									<span class="template__icon">
										<NcIconSvgWrapper :path="mdiFileDocumentOutline" :size="20" />
									</span>
									<span class="template__name">{{ choice.templateName }}</span>
								</span>
								<span v-if="choice.description" class="template__description">{{ choice.description }}</span>
								<span v-if="choice.draft" class="template__badge">{{ t('epistola', 'Draft') }}</span>
							</button>
						</li>
					</ul>
					<NcEmptyContent v-else
						:name="t('epistola', 'No template matches “{query}”', { query })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMagnify" />
						</template>
					</NcEmptyContent>
				</template>
			</div>
		</NcAppContent>

		<NcAppSidebar v-if="template !== null"
			:name="template.templateName"
			:subname="catalog?.label ?? ''"
			@close="template = null">
			<form class="start" @submit.prevent="start">
				<p v-if="template.description" class="start__description">
					{{ template.description }}
				</p>

				<section class="start__section">
					<h3>{{ t('epistola', 'For') }}</h3>
					<NcSelect v-model="recipient"
						:aria-label-combobox="t('epistola', 'Recipient')"
						:options="contactOptions"
						:loading="searching"
						:filterable="false"
						:placeholder="t('epistola', 'Search your contacts (optional)')"
						@search="search">
						<template #option="option">
							<NcListItemIcon :name="option.name" :subname="option.organisation || option.email" is-no-user />
						</template>
						<template #selected-option="option">
							<NcListItemIcon :name="option.name"
								:subname="option.organisation || option.email"
								is-no-user
								:avatar-size="24"
								no-margin />
						</template>
					</NcSelect>
				</section>

				<section class="start__section">
					<h3>{{ t('epistola', 'Save in') }}</h3>
					<div class="start__folder">
						<NcIconSvgWrapper :path="mdiFolderOutline" :size="20" />
						<span class="start__path" :class="{ 'start__path--empty': folder === null }">
							{{ folder?.path ?? t('epistola', 'No folder chosen') }}
						</span>
						<NcButton variant="tertiary" @click="chooseFolder">
							{{ folder === null ? t('epistola', 'Choose') : t('epistola', 'Change') }}
						</NcButton>
					</div>
				</section>

				<section class="start__section">
					<h3>{{ t('epistola', 'Filled in from Nextcloud') }}</h3>
					<ul class="start__prefill">
						<li v-for="line in prefill" :key="line">
							<NcIconSvgWrapper :path="mdiCheck" :size="16" />
							{{ line }}
						</li>
					</ul>
				</section>

				<NcNoteCard v-if="error" type="error">
					{{ error }}
				</NcNoteCard>

				<NcButton variant="primary" type="submit" wide :disabled="!canStart">
					<template #icon>
						<NcLoadingIcon v-if="starting" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiOpenInNew" :size="20" />
					</template>
					{{ t('epistola', 'Open the form') }}
				</NcButton>
				<p class="start__next">
					{{ t('epistola', 'You complete the document in Epistola. The PDF arrives in the folder, and you are notified.') }}
				</p>
			</form>
		</NcAppSidebar>
	</NcContent>
</template>

<script setup lang="ts">
import type { ContactSummary, TemplateChoice } from '../api.ts'

import { mdiBookOpenPageVariantOutline, mdiCheck, mdiFileDocumentOutline, mdiFolderOutline, mdiMagnify, mdiOpenInNew } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { imagePath } from '@nextcloud/router'
import { computed, onMounted, ref, watch } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItemIcon from '@nextcloud/vue/components/NcListItemIcon'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { errorMessage, fetchTemplates, searchContacts, startDocument } from '../api.ts'

const initial = loadState<{ folderId: number | null, folderPath: string | null }>('epistola', 'start')
const logoUrl = imagePath('epistola', 'epistola-logo.svg')

const templates = ref<TemplateChoice[]>([])
const unavailable = ref<string[]>([])
const loading = ref(true)
// NcSelect shows an option's `label` and does not pass a label function on.
type Labelled<T> = T & { label: string }
interface CatalogOption {
	key: string
	connectionId: string
	catalog: string
	label: string
	count: number
}
const catalog = ref<CatalogOption | null>(null)
const query = ref('')
const template = ref<TemplateChoice | null>(null)
const contacts = ref<ContactSummary[]>([])
const searching = ref(false)
const recipient = ref<Labelled<ContactSummary> | null>(null)
const folder = ref<{ id: number, path: string } | null>(initial.folderId !== null && initial.folderPath !== null ? { id: initial.folderId, path: initial.folderPath } : null)
const starting = ref(false)
const error = ref('')

const canStart = computed(() => template.value !== null && folder.value !== null && !starting.value)
const severalConnections = computed(() => new Set(templates.value.map((c) => c.connectionId)).size > 1)

// A catalog is one catalog of one connection: two connections may serve a
// catalog of the same name with different templates.
const catalogKey = (choice: { connectionId: string, catalog: string }) => `${choice.connectionId} ${choice.catalog}`
const catalogOptions = computed<CatalogOption[]>(() => {
	const seen = new Map<string, CatalogOption>()
	for (const choice of templates.value) {
		const key = catalogKey(choice)
		const known = seen.get(key)
		if (known !== undefined) {
			known.count++
			continue
		}
		seen.set(key, {
			key,
			connectionId: choice.connectionId,
			catalog: choice.catalog,
			label: severalConnections.value ? `${choice.catalogName} (${choice.connectionLabel})` : choice.catalogName,
			count: 1,
		})
	}
	return [...seen.values()].sort((a, b) => a.label.localeCompare(b.label))
})
const visibleTemplates = computed(() => {
	const needle = query.value.trim().toLocaleLowerCase()
	return templates.value
		.filter((choice) => catalog.value !== null && catalogKey(choice) === catalog.value.key)
		.filter((choice) => needle === '' || `${choice.templateName} ${choice.description ?? ''}`.toLocaleLowerCase().includes(needle))
		.sort((a, b) => a.templateName.localeCompare(b.templateName))
})

// The catalog chosen last time, kept in this browser only. Without one, the first.
const LAST_CATALOG = 'epistola.lastCatalog'
watch(catalogOptions, (options) => {
	if (catalog.value === null && options.length > 0) {
		const last = localStorage.getItem(LAST_CATALOG)
		catalog.value = options.find((o) => o.key === last) ?? options[0]!
	}
})
watch(catalog, (chosen) => {
	if (chosen !== null) {
		localStorage.setItem(LAST_CATALOG, chosen.key)
	}
	query.value = ''
	if (template.value !== null && (chosen === null || catalogKey(template.value) !== chosen.key)) {
		template.value = null
	}
})
const contactOptions = computed(() => contacts.value.map((contact) => ({ ...contact, label: contactLabel(contact) })))

// What the app sends along, as NextcloudContextBuilder builds it. The template's
// data contract decides which of it Epistola uses.
const prefill = computed(() => [
	t('epistola', 'Your name and contact details'),
	...(recipient.value !== null ? [t('epistola', 'The name and address of {name}', { name: recipient.value.name })] : []),
	t('epistola', 'Your organisation'),
	t('epistola', 'Today’s date'),
])

function choose(choice: TemplateChoice): void {
	template.value = choice
	error.value = ''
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
function search(text: string): void {
	clearTimeout(searchTimer)
	if (text.trim().length < 2) {
		return
	}
	searchTimer = setTimeout(async () => {
		searching.value = true
		try {
			contacts.value = await searchContacts(text)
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
	max-width: 1100px;
	padding: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 8);
}

.new-document__header {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 4);
	margin-bottom: calc(var(--default-grid-baseline) * 6);
}

.new-document__logo {
	width: 64px;
	height: 64px;
	flex: none;
}

.new-document__heading h2 {
	margin: 0;
}

.new-document__heading p {
	margin: 0;
	color: var(--color-text-maxcontrast);
	max-width: 60ch;
}

.new-document__search {
	max-width: 420px;
	margin-bottom: calc(var(--default-grid-baseline) * 5);
}

.templates {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
	gap: calc(var(--default-grid-baseline) * 4);
}

.template {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
	width: 100%;
	height: 100%;
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 4);
	text-align: start;
	font-weight: normal;
	white-space: normal;
	color: var(--color-main-text);
	background: var(--color-main-background);
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	cursor: pointer;
}

.template:hover {
	background: var(--color-background-hover);
	border-color: var(--color-border-dark);
}

.template:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}

.template--selected,
.template--selected:hover {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
}

.template__icon {
	display: flex;
	align-items: center;
	justify-content: center;
	flex: none;
	width: 36px;
	height: 36px;
	border-radius: var(--border-radius-large);
	color: var(--color-primary-element-light-text);
	background: var(--color-primary-element-light);
}

.template--selected .template__icon {
	color: var(--color-primary-element-text);
	background: var(--color-primary-element);
}

.template__title {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 3);
}

.template__name {
	font-weight: bold;
}

.template__description {
	color: var(--color-text-maxcontrast);
	display: -webkit-box;
	-webkit-line-clamp: 3;
	-webkit-box-orient: vertical;
	overflow: hidden;
}

.template__badge {
	margin-top: auto;
	padding: 0 calc(var(--default-grid-baseline) * 2);
	border-radius: var(--border-radius-pill);
	font-size: var(--font-size-small, 13px);
	color: var(--color-warning-text);
	background: var(--color-warning-hover, var(--color-background-dark));
}

.start {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 5);
	padding: calc(var(--default-grid-baseline) * 4);
}

.start__description {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.start__section h3 {
	margin: 0 0 calc(var(--default-grid-baseline) * 2);
	font-size: var(--default-font-size);
	font-weight: bold;
}

.start__section :deep(.v-select) {
	width: 100%;
}

.start__folder {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	padding-inline-start: calc(var(--default-grid-baseline) * 2);
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-element, var(--border-radius-large));
}

.start__path {
	flex: 1;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.start__path--empty {
	color: var(--color-text-maxcontrast);
}

.start__prefill {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	margin: 0;
	padding: 0;
	list-style: none;
}

.start__prefill li {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.start__prefill :deep(.icon-vue) {
	min-width: 0;
	min-height: 0;
	color: var(--color-success-text);
}

.start__next {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}
</style>
