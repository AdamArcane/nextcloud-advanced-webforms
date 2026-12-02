// @vitest-environment happy-dom
/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PinnedRow, RecentRow } from '../../dashboard/rows.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchPinnedForms, fetchRecentResponses } from '../../api/dashboard.ts'
import DashboardWidget from './DashboardWidget.vue'

vi.mock('../../api/dashboard.ts', () => ({
	fetchRecentResponses: vi.fn(),
	fetchPinnedForms: vi.fn(),
}))

const recentRow = (entryId: number): RecentRow => ({ entryId, formId: 4, title: 'Lead ' + entryId, submittedAt: Math.floor(Date.now() / 1000) - 60, isNew: true, waiting: false })
const pinnedRow = (formId: number, over: Partial<PinnedRow> = {}): PinnedRow => ({ formId, title: 'Form ' + formId, open: 'form', label: 'fill_in', count: 0, at: null, ...over })

beforeEach(() => {
	vi.useFakeTimers()
	vi.mocked(fetchRecentResponses).mockReset()
	vi.mocked(fetchPinnedForms).mockReset()
})

afterEach(() => {
	vi.useRealTimers()
})

describe('a Forms widget on the Dashboard (docs/SCHEMA.md section 26)', () => {
	it('lists responses as plain links that open in the same tab', async () => {
		vi.mocked(fetchRecentResponses).mockResolvedValue([recentRow(2), recentRow(1)])
		const wrapper = mount(DashboardWidget, { props: { kind: 'recent' } })
		await flushPromises()
		const links = wrapper.findAll('a')
		expect(links).toHaveLength(2)
		expect(links[0]!.text()).toContain('Lead 2')
		expect(links[0]!.text()).toContain('New')
		expect(links[0]!.attributes('href')).toMatch(/#\/f\/4\/responses\/2$/)
		for (const link of links) {
			expect(link.attributes('target')).toBeUndefined()
		}
		wrapper.unmount()
	})

	it('lists pinned forms, quick entry going to the fill-in view in the same tab', async () => {
		vi.mocked(fetchPinnedForms).mockResolvedValue([pinnedRow(7), pinnedRow(8, { open: 'responses', label: 'new', count: 2 })])
		const wrapper = mount(DashboardWidget, { props: { kind: 'pinned' } })
		await flushPromises()
		const links = wrapper.findAll('a')
		expect(links[0]!.attributes('href')).toMatch(/#\/f\/7\/fill$/)
		expect(links[0]!.text()).toContain('Fill in')
		expect(links[1]!.attributes('href')).toMatch(/#\/f\/8\/responses$/)
		expect(links[1]!.text()).toContain('2 new responses')
		expect(wrapper.findAll('a').every((link) => link.attributes('target') === undefined)).toBe(true)
		wrapper.unmount()
	})

	it('says so when there is nothing to list', async () => {
		vi.mocked(fetchRecentResponses).mockResolvedValue([])
		vi.mocked(fetchPinnedForms).mockResolvedValue([])
		const recent = mount(DashboardWidget, { props: { kind: 'recent' } })
		const pinned = mount(DashboardWidget, { props: { kind: 'pinned' } })
		await flushPromises()
		expect(recent.text()).toContain('No responses yet')
		expect(pinned.text()).toContain('Nothing pinned yet')
		recent.unmount()
		pinned.unmount()
	})

	it('says it could not load, and tries again after a minute', async () => {
		vi.mocked(fetchRecentResponses).mockRejectedValueOnce(new Error('offline')).mockResolvedValue([recentRow(1)])
		const wrapper = mount(DashboardWidget, { props: { kind: 'recent' } })
		await flushPromises()
		expect(wrapper.text()).toContain('Could not load')
		await vi.advanceTimersByTimeAsync(60_000)
		await flushPromises()
		expect(wrapper.findAll('a')).toHaveLength(1)
		wrapper.unmount()
	})

	it('keeps the rows it has when a refresh fails', async () => {
		vi.mocked(fetchRecentResponses).mockResolvedValueOnce([recentRow(1)]).mockRejectedValue(new Error('offline'))
		const wrapper = mount(DashboardWidget, { props: { kind: 'recent' } })
		await flushPromises()
		await vi.advanceTimersByTimeAsync(60_000)
		await flushPromises()
		expect(wrapper.findAll('a')).toHaveLength(1)
		wrapper.unmount()
	})
})
