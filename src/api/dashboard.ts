/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PinnedRow, RecentRow } from '../dashboard/rows.ts'

import axios from '@nextcloud/axios'
import { url } from './http.ts'

// What the Dashboard widgets list (docs/SCHEMA.md section 26). The person's own forms only, and no answers.

export async function fetchRecentResponses(limit: number): Promise<RecentRow[]> {
	return (await axios.get<{ rows: RecentRow[] }>(url('/dashboard/recent-responses'), { params: { limit } })).data.rows
}

export async function fetchPinnedForms(limit: number): Promise<PinnedRow[]> {
	return (await axios.get<{ rows: PinnedRow[] }>(url('/dashboard/pinned-forms'), { params: { limit } })).data.rows
}
