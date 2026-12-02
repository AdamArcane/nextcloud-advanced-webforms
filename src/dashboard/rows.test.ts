// @vitest-environment happy-dom
/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PinnedRow, RecentRow } from './rows.ts'

import { describe, expect, it } from 'vitest'
import { pinnedLink, pinnedSubtitle, recentLink, recentSubtitle } from './rows.ts'

const pinned = (over: Partial<PinnedRow>): PinnedRow => ({ formId: 4, title: 'Lead', open: 'responses', label: 'responses', count: 0, at: null, ...over })
const recent = (over: Partial<RecentRow>): RecentRow => ({ entryId: 9, formId: 4, title: 'Lead', submittedAt: Math.floor(Date.now() / 1000) - 120, isNew: false, waiting: false, ...over })

describe('where a Dashboard row leads (docs/SCHEMA.md section 26)', () => {
	it('opens a response inside the app', () => {
		expect(recentLink(recent({}))).toMatch(/\/apps\/webforms\/#\/f\/4\/responses\/9$/)
	})

	it('opens the responses, the fill-in view or the builder, by what the row says', () => {
		expect(pinnedLink(pinned({ open: 'responses' }))).toMatch(/#\/f\/4\/responses$/)
		expect(pinnedLink(pinned({ open: 'form' }))).toMatch(/#\/f\/4\/fill$/)
		expect(pinnedLink(pinned({ open: 'builder' }))).toMatch(/#\/f\/4$/)
	})

	it('never leads to the public link, which has no Nextcloud header', () => {
		for (const open of ['responses', 'form', 'builder'] as const) {
			// Always the app's own page with a hash route, never `/apps/webforms/f/<token>`.
			expect(pinnedLink(pinned({ open }))).toContain('/apps/webforms/#/f/')
			expect(pinnedLink(pinned({ open }))).not.toMatch(/\/apps\/webforms\/f\//)
		}
	})
})

describe('what a Dashboard row says', () => {
	it('marks a response new and on the waiting list, with how long ago', () => {
		const text = recentSubtitle(recent({ isNew: true, waiting: true }))
		expect(text.startsWith('New · Waiting list · ')).toBe(true)
		expect(recentSubtitle(recent({})).startsWith('New')).toBe(false)
	})

	it('words each label of a pinned form', () => {
		expect(pinnedSubtitle(pinned({ label: 'new', count: 3 }))).toBe('3 new responses')
		expect(pinnedSubtitle(pinned({ label: 'new', count: 1 }))).toBe('1 new response')
		expect(pinnedSubtitle(pinned({ label: 'responses', count: 12 }))).toBe('12 responses')
		expect(pinnedSubtitle(pinned({ label: 'fill_in' }))).toBe('Fill in')
		expect(pinnedSubtitle(pinned({ label: 'draft' }))).toBe('Draft')
		expect(pinnedSubtitle(pinned({ label: 'closed' }))).toBe('Closed')
		expect(pinnedSubtitle(pinned({ label: 'full' }))).toBe('Full')
	})

	it('says when a scheduled form opens, or that it is not open yet', () => {
		expect(pinnedSubtitle(pinned({ label: 'opens', at: 1_800_000_000 }))).toContain('Opens ')
		expect(pinnedSubtitle(pinned({ label: 'opens', at: null }))).toBe('Not open yet')
	})
})
