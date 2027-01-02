<template>
	<NcContent app-name="epistola">
		<NcAppContent :page-heading="t('epistola', 'Complete the document')">
			<NcEmptyContent v-if="sessionEnded"
				class="form-page__ended"
				:name="t('epistola', 'The form was closed because you were away')"
				:description="t('epistola', 'What you typed was not submitted. You can open the form again.')">
				<template #action>
					<NcButton variant="primary" @click="reload">
						{{ t('epistola', 'Back to the form') }}
					</NcButton>
				</template>
			</NcEmptyContent>

			<div v-else class="form-page">
				<NcNoteCard v-if="slow" class="form-page__slow" type="warning">
					<p>{{ t('epistola', 'The form does not open here yet. If your browser asks for permission, give it. You can also open the form as a page of its own.') }}</p>
					<NcButton variant="secondary" :disabled="leaving" @click="openAsPage">
						{{ t('epistola', 'Open as a page') }}
					</NcButton>
					<p v-if="error" role="alert">
						{{ error }}
					</p>
				</NcNoteCard>
				<div class="form-page__room">
					<NcLoadingIcon v-if="!opened && !slow" class="form-page__loading" :size="64" />
					<iframe ref="frame"
						class="form-page__frame"
						:src="initial.formUrl"
						:title="t('epistola', 'Complete the document')" />
				</div>
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { onMounted, onUnmounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { askJob, errorMessage } from '../api.ts'

const initial = loadState<{ connectionId: string, requestId: string, formUrl: string }>('epistola', 'form')

// A form that cannot be shown here says nothing, whatever the reason (contract ADR
// 0011). The person decides: the browser may be asking for permission just then.
const PATIENCE_MS = 8000

const frame = ref<HTMLIFrameElement | null>(null)
const opened = ref(false)
const slow = ref(false)
const sessionEnded = ref(false)
const leaving = ref(false)
const error = ref('')
const formOrigin = new URL(initial.formUrl).origin

/** To the page that follows the document. Going back does not open the finished form again. */
function toReturnPage(status: string): void {
	const query = new URLSearchParams({ epistolaRequestId: initial.requestId, epistolaRequestStatus: status })
	window.location.replace(generateUrl('/apps/epistola/return/{connectionId}', { connectionId: initial.connectionId }) + '?' + query)
}

// Only Epistola's form in this very frame may say how it goes.
function hear({ source, origin, data }: MessageEvent): void {
	if (source === null || source !== frame.value?.contentWindow || origin !== formOrigin || data?.source !== 'epistola-form' || data.requestId !== initial.requestId) {
		return
	}
	if (data.type === 'opened') {
		clearTimeout(timer)
		slow.value = false
		if (!opened.value) {
			frame.value.focus()
		}
		opened.value = true
	} else if (data.type === 'closed') {
		clearTimeout(timer)
		if (data.outcome === 'session-ended') {
			sessionEnded.value = true
		} else {
			// What the person did, not that the document exists: the return page finds out.
			toReturnPage(data.outcome === 'submitted' ? 'pending' : data.outcome === 'expired' ? 'expired' : 'cancelled')
		}
	}
}

/** The link in the frame is used by now, so this takes a fresh one. */
async function openAsPage(): Promise<void> {
	leaving.value = true
	error.value = ''
	try {
		const job = await askJob(initial.connectionId, initial.requestId)
		if (job.formUrl !== null) {
			window.location.href = job.formUrl
		} else {
			toReturnPage(job.state)
		}
	} catch (e) {
		error.value = errorMessage(e, t('epistola', 'The form could not be opened. Try again later.'))
		leaving.value = false
	}
}

/** Nextcloud's page gets a fresh link each time it loads. */
function reload(): void {
	window.location.reload()
}

let timer: ReturnType<typeof setTimeout> | undefined
window.addEventListener('message', hear)
onMounted(() => {
	timer = setTimeout(() => {
		slow.value = true
	}, PATIENCE_MS)
})
onUnmounted(() => {
	clearTimeout(timer)
	window.removeEventListener('message', hear)
})
</script>

<style scoped>
.form-page {
	display: flex;
	flex-direction: column;
	height: 100%;
}

.form-page__slow {
	flex: none;
	margin: calc(var(--default-grid-baseline) * 2);
}

.form-page__room {
	position: relative;
	flex: 1;
	min-height: 0;
}

.form-page__loading {
	position: absolute;
	inset: 0;
}

.form-page__frame {
	position: relative;
	display: block;
	width: 100%;
	height: 100%;
	border: 0;
}

.form-page__ended {
	padding-top: 10vh;
}
</style>
