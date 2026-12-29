<template>
	<NcContent app-name="epistola">
		<NcAppContent>
			<div class="return-page">
				<NcEmptyContent :name="heading" :description="description">
					<template #icon>
						<NcLoadingIcon v-if="waiting" :size="64" />
					</template>
					<template #action>
						<div class="return-page__actions">
							<NcButton v-if="job?.delivered && job.fileId !== null" variant="primary" :href="fileUrl(job.fileId)">
								{{ t('epistola', 'Open document') }}
							</NcButton>
							<NcButton v-if="job?.state === 'awaiting-input' && job.formUrl" variant="primary" :href="job.formUrl">
								{{ t('epistola', 'Back to the form') }}
							</NcButton>
							<NcButton v-if="job?.folderPath" variant="secondary" :href="folderUrl(job.folderPath)">
								{{ t('epistola', 'Open folder') }}
							</NcButton>
							<NcButton variant="tertiary" :href="newUrl">
								{{ t('epistola', 'New document') }}
							</NcButton>
						</div>
					</template>
				</NcEmptyContent>
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import type { JobView } from '../api.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { errorMessage, fetchJob } from '../api.ts'

const initial = loadState<{ connectionId: string, requestId: string, reportedStatus: string }>('epistola', 'return')

// Nextcloud's background jobs deliver within seconds when they are listening,
// and otherwise at their next run, up to five minutes away. The page asks often
// at first, then less, and stops after a run must have passed.
const POLL_MS = 2000
const SLOW_POLL_MS = 5000
const SLOW_AFTER_MS = 60 * 1000
const GIVE_UP_MS = 6 * 60 * 1000

const job = ref<JobView | null>(null)
const error = ref('')
const gaveUp = ref(false)
const newUrl = generateUrl('/apps/epistola/')

const finished = computed(() => job.value !== null && (job.value.delivered || job.value.state === 'failed' || job.value.state === 'cancelled' || job.value.state === 'awaiting-input'))
const waiting = computed(() => error.value === '' && !finished.value && !gaveUp.value)

const heading = computed(() => {
	if (error.value) {
		return error.value
	}
	switch (job.value?.state) {
	case 'completed':
		return job.value.delivered ? t('epistola', 'Your document is ready') : t('epistola', 'Saving your document')
	case 'failed':
		return t('epistola', 'The document could not be created')
	case 'cancelled':
		return t('epistola', 'The form was cancelled')
	case 'awaiting-input':
		return t('epistola', 'The form is not finished yet')
	default:
		return t('epistola', 'Creating your document')
	}
})

const description = computed(() => {
	if (job.value?.delivered && job.value.fileName) {
		return t('epistola', '{file} was saved in {folder}.', { file: job.value.fileName, folder: job.value.folderPath ?? '/' })
	}
	if (gaveUp.value) {
		return t('epistola', 'It is taking longer than usual. The document will appear in {folder}, and you will get a notification.', { folder: job.value?.folderPath ?? '/' })
	}
	if (job.value?.state === 'failed') {
		return t('epistola', 'Try again. If it fails again, give your administrator this reference: {reference}', { reference: initial.requestId })
	}
	if (job.value?.state === 'cancelled') {
		return t('epistola', 'No document was created.')
	}
	return job.value?.folderPath ? t('epistola', 'It will be saved in {folder}, usually within a few minutes. You can leave this page: you will get a notification.', { folder: job.value.folderPath }) : ''
})

function fileUrl(fileId: number): string {
	return generateUrl('/f/{fileId}', { fileId: String(fileId) })
}

function folderUrl(path: string): string {
	return generateUrl('/apps/files/files') + '?dir=' + encodeURIComponent(path)
}

let timer: ReturnType<typeof setTimeout> | undefined
const startedAt = Date.now()

async function poll(): Promise<void> {
	try {
		job.value = await fetchJob(initial.connectionId, initial.requestId)
	} catch (e) {
		error.value = errorMessage(e, t('epistola', 'This document could not be found.'))
		return
	}
	if (finished.value) {
		return
	}
	if (Date.now() - startedAt > GIVE_UP_MS) {
		gaveUp.value = true
		return
	}
	timer = setTimeout(poll, Date.now() - startedAt > SLOW_AFTER_MS ? SLOW_POLL_MS : POLL_MS)
}

onMounted(() => {
	if (initial.requestId === '') {
		error.value = t('epistola', 'This document could not be found.')
		return
	}
	poll()
})
onUnmounted(() => clearTimeout(timer))
</script>

<style scoped>
.return-page {
	padding-top: 10vh;
}

.return-page__actions {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	flex-wrap: wrap;
	justify-content: center;
}
</style>
