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
	collector: CollectorStatus
}

export interface ConnectionTest {
	ok: boolean
	message?: string
	catalogs?: string[]
	environments?: string[]
	environmentKnown?: boolean
}

const url = (path: string, params: Record<string, string> = {}) => generateUrl('/apps/epistola' + path, params)

/** The message the server put in an error response, if any. */
export function errorMessage(error: unknown, fallback: string): string {
	const message = (error as { response?: { data?: { message?: unknown } } })?.response?.data?.message
	return typeof message === 'string' ? message : fallback
}

export async function fetchTemplates(): Promise<{ templates: TemplateChoice[], unavailable: string[] }> {
	return (await axios.get(url('/api/templates'))).data
}

export async function searchContacts(q: string): Promise<ContactSummary[]> {
	return (await axios.get(url('/api/contacts'), { params: { q } })).data
}

export async function startDocument(body: { connectionId: string, catalog: string, templateKey: string, folderId: number, recipientId: string | null }): Promise<{ requestId: string, nextUrl: string | null }> {
	return (await axios.post(url('/api/documents'), body)).data
}

export async function fetchJob(connectionId: string, requestId: string): Promise<JobView> {
	return (await axios.get(url('/api/jobs/{connectionId}/{requestId}', { connectionId, requestId }))).data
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
