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
							<NcButton v-if="job?.state === 'awaiting-input' && job.formUrl" variant="primary" :href="formPage">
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
import { askJob, checkJob, errorMessage, errorStatus, knownProof } from '../api.ts'

const initial = loadState<{ connectionId: string, requestId: string, reportedStatus: string }>('epistola', 'return')

// Each check may deliver what is ready, for everyone, so a document arrives within
// seconds. The page asks less often as it waits longer, so many of them together
// stay light, and stops when a run of Nextcloud's cron must have passed as well.
const FIRST_MS = 2000
const LAST_MS = 10 * 1000
const QUICK_CHECKS = 5
const GIVE_UP_MS = 6 * 60 * 1000

const job = ref<JobView | null>(null)
const error = ref('')
const gaveUp = ref(false)
const newUrl = generateUrl('/apps/epistola/')
// Not job.formUrl: that page decides whether the form opens inside Nextcloud.
const formPage = generateUrl('/apps/epistola/form/{connectionId}/{requestId}', { connectionId: initial.connectionId, requestId: initial.requestId })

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
		return job.value.problem === 'expired' ? t('epistola', 'The form has expired') : t('epistola', 'The form was cancelled')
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
	if (job.value?.problem === 'no-room') {
		return t('epistola', 'There is not enough storage left in {folder}. Free up space and create the document again.', { folder: job.value.folderPath ?? '/' })
	}
	if (job.value?.state === 'failed') {
		return t('epistola', 'Try again. If it fails again, give your administrator this reference: {reference}', { reference: initial.requestId })
	}
	if (job.value?.state === 'cancelled') {
		return t('epistola', 'No document was created.')
	}
	return job.value?.folderPath ? t('epistola', 'It will be saved in {folder}. If you leave this page, it arrives within a few minutes and you get a notification.', { folder: job.value.folderPath }) : ''
})

function fileUrl(fileId: number): string {
	return generateUrl('/f/{fileId}', { fileId: String(fileId) })
}

function folderUrl(path: string): string {
	return generateUrl('/apps/files/files') + '?dir=' + encodeURIComponent(path)
}

let timer: ReturnType<typeof setTimeout> | undefined
const startedAt = Date.now()
let checks = 0
// Epistola knows of a form that was left; Nextcloud does not. A form that was
// submitted needs no question.
let ask = !['pending', 'in-progress', 'completed'].includes(initial.reportedStatus)

async function look(): Promise<JobView> {
	const proof = knownProof(initial.requestId)
	if (proof !== null && !ask) {
		try {
			return await checkJob(proof)
		} catch (e) {
			if (errorStatus(e) !== 410) {
				throw e
			}
			// The proof has expired: ask, which gives a new one.
		}
	}
	const answer = await askJob(initial.connectionId, initial.requestId)
	ask = knownProof(initial.requestId) === null
	if (initial.reportedStatus === 'expired' && answer.state === 'awaiting-input') {
		// Our page for the form heard so from the form; Epistola ends the job a moment later.
		return { ...answer, state: 'cancelled', problem: 'expired', formUrl: null }
	}
	return answer
}

function nextDelay(): number {
	const delay = Math.min(FIRST_MS * 1.2 ** Math.max(0, checks - QUICK_CHECKS), LAST_MS)
	// Pages opened together do not keep asking together.
	return delay * (0.9 + Math.random() * 0.2)
}

async function poll(): Promise<void> {
	const last = Date.now() - startedAt > GIVE_UP_MS
	// Before giving up, hear it from Epistola: a job cancelled there ends without a trace here.
	ask ||= last
	try {
		job.value = await look()
	} catch (e) {
		if (errorStatus(e) === 404) {
			error.value = errorMessage(e, t('epistola', 'This document could not be found.'))
			return
		}
		// Anything else may pass; the document is on its way regardless.
	}
	if (finished.value) {
		return
	}
	if (last) {
		gaveUp.value = true
		return
	}
	checks++
	timer = setTimeout(poll, nextDelay())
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
