import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/** The app's own endpoints (lib/Controller). Nothing here reaches Epistola directly. */

export interface TemplateChoice {
	connectionId: string
	connectionLabel: string
	catalog: string
	catalogName: string
	templateKey: string
	templateName: string
	draft: boolean
	environment: string | null
	description: string | null
}

export interface ContactSummary {
	id: string
	name: string
	email: string
	organisation: string
	city: string
}

export type JobState = 'awaiting-input' | 'pending' | 'in-progress' | 'completed' | 'failed' | 'cancelled' | 'unknown'

export interface JobView {
	state: JobState
	formUrl: string | null
	delivered: boolean
	fileId: number | null
	fileName: string | null
	folderPath: string | null
	/** Why it ended without a document, where that says more than the state. */
	problem: 'no-room' | 'expired' | null
	proof: string | null
}

export interface OrganisationDetails {
	name?: string
	address?: string
	postalCode?: string
	city?: string
	country?: string
	signatory?: string
}

export interface CollectorStatus {
	lastRunAt: number | null
	lastContactAt: number | null
	lastDeliveredAt: number | null
	lastError: string | null
	lastErrorAt: number | null
}

export interface ConnectionView {
	id: string
	label: string
	baseUrl: string
	tenant: string
	hasApiKey: boolean
	environment: string | null
	organisation: OrganisationDetails
	deleteAfterDownload: boolean
	formInNextcloud: boolean
	collector: CollectorStatus
}

export interface ConnectionTest {
	ok: boolean
	message?: string
	catalogs?: string[]
	environments?: string[]
	environmentKnown?: boolean
	/** Whether Epistola lets this Nextcloud show its form in a page; null when the connection does not want it. */
	formEmbedding?: 'allowed' | 'not-allowed' | 'not-supported' | 'unknown' | null
	/** This Nextcloud's address, as Epistola has to allow it. */
	origin?: string
}

const url = (path: string, params: Record<string, string> = {}) => generateUrl('/apps/epistola' + path, params)

/** The message the server put in an error response, if any. */
export function errorMessage(error: unknown, fallback: string): string {
	const message = (error as { response?: { data?: { message?: unknown } } })?.response?.data?.message
	return typeof message === 'string' ? message : fallback
}

export function errorStatus(error: unknown): number | undefined {
	return (error as { response?: { status?: number } })?.response?.status
}

export async function fetchTemplates(): Promise<{ templates: TemplateChoice[], unavailable: string[] }> {
	return (await axios.get(url('/api/templates'))).data
}

export async function searchContacts(q: string): Promise<ContactSummary[]> {
	return (await axios.get(url('/api/contacts'), { params: { q } })).data
}

export async function startDocument(body: { connectionId: string, catalog: string, templateKey: string, folderId: number, recipientId: string | null }): Promise<{ requestId: string, nextUrl: string | null }> {
	const started = (await axios.post(url('/api/documents'), body)).data
	rememberProof(started.requestId, started.proof)
	return started
}

/**
 * The proof that a job is this person's, for the tab that started it. With it the
 * return page needs nothing from Epistola; without it, it asks once.
 */
const proofKey = (requestId: string) => 'epistola.proof.' + requestId

function rememberProof(requestId: string, proof: string | null): void {
	try {
		if (proof !== null) {
			sessionStorage.setItem(proofKey(requestId), proof)
		}
	} catch {
		// Storage is off or full: the return page asks instead.
	}
}

export function knownProof(requestId: string): string | null {
	try {
		return sessionStorage.getItem(proofKey(requestId))
	} catch {
		return null
	}
}

/** Has Epistola asked whose job this is and where it stands. For once, not to repeat. */
export async function askJob(connectionId: string, requestId: string): Promise<JobView> {
	const job: JobView = (await axios.post(url('/api/jobs/{connectionId}/{requestId}/ask', { connectionId, requestId }))).data
	rememberProof(requestId, job.proof)
	return job
}

/** Looks in Nextcloud only; this is what a waiting page repeats. */
export async function checkJob(proof: string): Promise<JobView> {
	return (await axios.post(url('/api/jobs/check'), { proof })).data
}

export async function fetchConnections(): Promise<ConnectionView[]> {
	return (await axios.get(url('/api/admin/connections'))).data
}

export async function saveConnection(id: string, body: Omit<ConnectionView, 'id' | 'hasApiKey' | 'collector'> & { apiKey: string }): Promise<ConnectionView> {
	return (await axios.put(url('/api/admin/connections/{id}', { id }), body)).data
}

export async function testConnection(id: string): Promise<ConnectionTest> {
	return (await axios.post(url('/api/admin/connections/{id}/test', { id }))).data
}
