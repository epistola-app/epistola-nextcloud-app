<template>
	<NcSettingsSection :name="t('epistola', 'Epistola')"
		:description="t('epistola', 'Connect Nextcloud to an application in Epistola. Its API key needs the CATALOG_VIEW, TEMPLATE_VIEW, DOCUMENT_GENERATE and DOCUMENT_VIEW permissions, and Epistola must allow this Nextcloud\'s address as a return URL.')">
		<NcLoadingIcon v-if="loading" />
		<form v-else class="epistola-admin" @submit.prevent="save">
			<NcTextField v-model="form.label" :label="t('epistola', 'Name shown to users')" />
			<NcTextField v-model="form.baseUrl" :label="t('epistola', 'Epistola API URL')" placeholder="https://epistola.example.org/api" />
			<NcTextField v-model="form.tenant" :label="t('epistola', 'Tenant')" />
			<NcPasswordField v-model="form.apiKey"
				:label="t('epistola', 'API key')"
				:helper-text="hasApiKey ? t('epistola', 'A key is saved. Leave empty to keep it.') : ''"
				autocomplete="new-password" />
			<NcTextField v-model="form.environment"
				:label="t('epistola', 'Environment (optional)')"
				:helper-text="t('epistola', 'Which of Epistola\'s environments to render with, such as production. Empty: the latest release.')" />

			<h3>{{ t('epistola', 'Organisation') }}</h3>
			<p class="epistola-admin__hint">
				{{ t('epistola', 'Offered to templates that ask for an organisation, such as in a letterhead.') }}
			</p>
			<NcTextField v-model="form.organisation.name" :label="t('epistola', 'Name')" />
			<NcTextField v-model="form.organisation.address" :label="t('epistola', 'Address')" />
			<div class="epistola-admin__row">
				<NcTextField v-model="form.organisation.postalCode" :label="t('epistola', 'Postal code')" />
				<NcTextField v-model="form.organisation.city" :label="t('epistola', 'City')" />
			</div>
			<NcTextField v-model="form.organisation.country" :label="t('epistola', 'Country')" />
			<NcTextField v-model="form.organisation.signatory" :label="t('epistola', 'Signatory')" />

			<NcCheckboxRadioSwitch v-model="form.deleteAfterDownload" type="switch">
				{{ t('epistola', 'Remove documents from Epistola once they are saved in Nextcloud') }}
			</NcCheckboxRadioSwitch>

			<fieldset class="epistola-admin__choice">
				<legend>{{ t('epistola', 'Where people complete a document') }}</legend>
				<NcCheckboxRadioSwitch v-model="formPlace" type="radio" name="epistola-form" value="nextcloud">
					{{ t('epistola', 'Inside Nextcloud, once Epistola allows this Nextcloud\'s address') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="formPlace" type="radio" name="epistola-form" value="epistola">
					{{ t('epistola', 'On a page of Epistola, which sends them back afterwards') }}
				</NcCheckboxRadioSwitch>
			</fieldset>

			<NcNoteCard v-if="message" :type="messageType">
				{{ message }}
			</NcNoteCard>
			<NcNoteCard v-if="formHint" type="warning">
				{{ formHint }}
			</NcNoteCard>

			<div class="epistola-admin__buttons">
				<NcButton variant="primary" type="submit" :disabled="busy">
					{{ t('epistola', 'Save') }}
				</NcButton>
				<NcButton variant="secondary" :disabled="busy || !saved" @click="test">
					{{ t('epistola', 'Test connection') }}
				</NcButton>
			</div>

			<h3>{{ t('epistola', 'Delivery') }}</h3>
			<p class="epistola-admin__hint">
				{{ t('epistola', 'Whoever waits for a document gets it within seconds. Nextcloud\'s background jobs deliver the others.') }}
			</p>
			<NcNoteCard v-if="!cron" type="info">
				{{ t('epistola', 'Background jobs do not run from cron on this Nextcloud, so a document nobody waits for can arrive late. Cron is recommended: Administration settings, Basic settings.') }}
			</NcNoteCard>
			<p>{{ collectorSummary }}</p>
		</form>
	</NcSettingsSection>
</template>

<script setup lang="ts">
import type { CollectorStatus, ConnectionTest, OrganisationDetails } from '../api.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { confirmPassword, PasswordConfirmationCancelledError } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import { computed, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { errorMessage, fetchConnections, saveConnection, testConnection } from '../api.ts'

// The first release configures one connection (ADR 0005); the server keeps a list.
const CONNECTION_ID = 'default'
const { cron } = loadState<{ cron: boolean }>('epistola', 'admin', { cron: true })

const loading = ref(true)
const busy = ref(false)
const saved = ref(false)
const hasApiKey = ref(false)
const message = ref('')
const formHint = ref('')
const messageType = ref<'success' | 'error' | 'warning'>('success')
const collector = ref<CollectorStatus | null>(null)
const form = reactive({
	label: 'Epistola',
	baseUrl: '',
	tenant: '',
	apiKey: '',
	environment: '',
	organisation: { name: '', address: '', postalCode: '', city: '', country: '', signatory: '' } as Required<OrganisationDetails>,
	deleteAfterDownload: true,
	formInNextcloud: true,
})
const formPlace = computed({
	get: () => form.formInNextcloud ? 'nextcloud' : 'epistola',
	set: (place: string) => {
		form.formInNextcloud = place === 'nextcloud'
	},
})

const collectorSummary = computed(() => {
	const status = collector.value
	if (status === null || status.lastRunAt === null) {
		return t('epistola', 'No delivery has run yet.')
	}
	const when = (seconds: number) => new Date(seconds * 1000).toLocaleString()
	let summary = t('epistola', 'Last run {time}.', { time: when(status.lastRunAt) })
	if (status.lastDeliveredAt !== null) {
		summary += ' ' + t('epistola', 'Last delivered {time}.', { time: when(status.lastDeliveredAt) })
	}
	if (status.lastError !== null && status.lastErrorAt !== null && (status.lastContactAt === null || status.lastErrorAt >= status.lastContactAt)) {
		summary += ' ' + t('epistola', 'Last error: {error}', { error: status.lastError })
	}
	return summary
})

onMounted(async () => {
	try {
		const connection = (await fetchConnections()).find((c) => c.id === CONNECTION_ID)
		if (connection) {
			Object.assign(form, {
				label: connection.label,
				baseUrl: connection.baseUrl,
				tenant: connection.tenant,
				environment: connection.environment ?? '',
				deleteAfterDownload: connection.deleteAfterDownload,
				formInNextcloud: connection.formInNextcloud,
			})
			Object.assign(form.organisation, connection.organisation)
			hasApiKey.value = connection.hasApiKey
			collector.value = connection.collector
			saved.value = true
		}
	} finally {
		loading.value = false
	}
})

/** What is missing before the form opens inside Nextcloud, for whoever can solve it. */
function describeForm(result: ConnectionTest): string {
	switch (result.formEmbedding) {
	case 'not-allowed':
		return t('epistola', 'The form does not open inside Nextcloud yet, but on a page of Epistola: Epistola does not allow it. Add {origin} to the form embedding addresses of the application in Epistola. Nextcloud and Epistola must both be on https.', { origin: result.origin ?? '' }, { escape: false })
	case 'not-supported':
		return t('epistola', 'The form does not open inside Nextcloud, but on a page of Epistola: this version of Epistola cannot do it yet.')
	case 'unknown':
		return t('epistola', 'Epistola did not say whether its form may open inside Nextcloud. Until it does, the form opens on a page of Epistola.')
	default:
		return ''
	}
}

async function save(): Promise<void> {
	busy.value = true
	message.value = ''
	formHint.value = ''
	try {
		// The server asks for it too (#[PasswordConfirmationRequired]): the key
		// lets anyone holding it generate documents in the organisation's name.
		await confirmPassword()
	} catch (e) {
		busy.value = false
		if (!(e instanceof PasswordConfirmationCancelledError)) {
			message.value = t('epistola', 'Your password could not be confirmed.')
			messageType.value = 'error'
		}
		return
	}
	try {
		const connection = await saveConnection(CONNECTION_ID, { ...form, environment: form.environment || null })
		hasApiKey.value = connection.hasApiKey
		form.apiKey = ''
		saved.value = true
		message.value = t('epistola', 'Saved.')
		messageType.value = 'success'
	} catch (e) {
		message.value = errorMessage(e, t('epistola', 'The settings could not be saved.'))
		messageType.value = 'error'
	} finally {
		busy.value = false
	}
}

async function test(): Promise<void> {
	busy.value = true
	formHint.value = ''
	try {
		const result = await testConnection(CONNECTION_ID)
		formHint.value = result.ok ? describeForm(result) : ''
		if (!result.ok) {
			message.value = result.message ?? t('epistola', 'The connection does not work.')
			messageType.value = 'error'
		} else if (result.environmentKnown === false) {
			message.value = t('epistola', 'Connected, but Epistola has no environment {environment}. It has: {environments}', { environment: form.environment, environments: (result.environments ?? []).join(', ') })
			messageType.value = 'warning'
		} else {
			message.value = t('epistola', 'Connected. Catalogs: {catalogs}', { catalogs: (result.catalogs ?? []).join(', ') || t('epistola', 'none') })
			messageType.value = 'success'
		}
	} catch (e) {
		message.value = errorMessage(e, t('epistola', 'The connection could not be tested.'))
		messageType.value = 'error'
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.epistola-admin {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 560px;
}

.epistola-admin__row,
.epistola-admin__buttons {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
}

.epistola-admin__choice {
	margin: 0;
	padding: 0;
	border: 0;
}

.epistola-admin__hint {
	color: var(--color-text-maxcontrast);
}
</style>
