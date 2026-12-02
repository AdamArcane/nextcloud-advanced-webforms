/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { formatRelativeTime, n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

// What the Dashboard widgets show (docs/SCHEMA.md section 26). The server says what a row is and where it leads; the
// words and the links are made here, in the person's language and with no new tab, because the Dashboard's own item
// list opens every link in a new one.

/** A response, as the Recent responses widget gets it. It never carries an answer, a respondent, a status or a note. */
export interface RecentRow {
	entryId: number
	formId: number
	title: string
	/** Unix seconds. */
	submittedAt: number
	isNew: boolean
	waiting: boolean
}

export type PinOpens = 'responses' | 'form' | 'builder'
export type PinLabel = 'new' | 'responses' | 'fill_in' | 'draft' | 'closed' | 'opens' | 'full'

/** A pinned form, as the Pinned forms widget gets it. */
export interface PinnedRow {
	formId: number
	title: string
	open: PinOpens
	label: PinLabel
	/** The number that goes with the labels `new` and `responses`. */
	count: number
	/** Unix seconds, with the label `opens`. */
	at: number | null
}

/** The Forms app's own address for a screen, for example `/f/4/responses`. */
function app(hash: string): string {
	return generateUrl('/apps/webforms/') + '#' + hash
}

export function recentLink(row: RecentRow): string {
	return app('/f/' + row.formId + '/responses/' + row.entryId)
}

/** Quick entry opens the form inside the app (docs/SCHEMA.md section 26.7), never the public link. */
export function pinnedLink(row: PinnedRow): string {
	switch (row.open) {
		case 'form': return app('/f/' + row.formId + '/fill')
		case 'builder': return app('/f/' + row.formId)
		default: return app('/f/' + row.formId + '/responses')
	}
}

export function recentSubtitle(row: RecentRow): string {
	const parts: string[] = []
	if (row.isNew) {
		parts.push(t('webforms', 'New'))
	}
	if (row.waiting) {
		parts.push(t('webforms', 'Waiting list'))
	}
	parts.push(formatRelativeTime(row.submittedAt * 1000))
	return parts.join(' · ')
}

export function pinnedSubtitle(row: PinnedRow): string {
	switch (row.label) {
		case 'new': return n('webforms', '%n new response', '%n new responses', row.count)
		case 'responses': return n('webforms', '%n response', '%n responses', row.count)
		case 'fill_in': return t('webforms', 'Fill in')
		case 'draft': return t('webforms', 'Draft')
		case 'closed': return t('webforms', 'Closed')
		case 'full': return t('webforms', 'Full')
		case 'opens': return row.at === null
			? t('webforms', 'Not open yet')
			: t('webforms', 'Opens {date}', { date: new Date(row.at * 1000).toLocaleString(undefined, { dateStyle: 'long', timeStyle: 'short' }) })
		default: return ''
	}
}
