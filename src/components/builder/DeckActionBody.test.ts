// @vitest-environment happy-dom
/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { DeckBoardDetails, DeckBoardList } from '../../api/deck.ts'
import type { DeckAction, DraftDefinition } from '../../types.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addField, emptyDefinition } from '../../builder/definition.ts'
import DeckActionBody from './DeckActionBody.vue'

let boards: DeckBoardList = { available: true, boards: [{ id: 13, title: 'Leads', color: '0082c9' }, { id: 14, title: 'Other', color: 'ff0000' }] }
let details: DeckBoardDetails = {
	stacks: [{ id: 58, title: 'New' }, { id: 59, title: 'Contacted' }],
	labels: [{ id: 4, title: 'Hot', color: 'ff0000' }, { id: 5, title: 'Cold', color: '0000ff' }],
}
let boardsFail = false
const boardCalls: number[] = []

vi.mock('../../api/deck.ts', () => ({
	fetchDeckBoards: () => (boardsFail ? Promise.reject(new Error('network')) : Promise.resolve(boards)),
	fetchDeckBoard: (id: number) => {
		boardCalls.push(id)
		return Promise.resolve(details)
	},
}))

function form(): DraftDefinition {
	let def = emptyDefinition('T')
	def = addField(def, 'text', { kind: 'row', index: 0 }).definition
	def = addField(def, 'date', { kind: 'row', index: 1 }).definition
	return def
}

function mountBody(action: Partial<DeckAction>, definition: DraftDefinition = form()) {
	return mount(DeckActionBody, {
		props: { action: { id: 'act_deck', type: 'deck', boardId: 0, stackId: 0, title: 'New response', ...action }, definition },
	})
}

describe('DeckActionBody', () => {
	beforeEach(() => {
		boards = { available: true, boards: [{ id: 13, title: 'Leads', color: '0082c9' }, { id: 14, title: 'Other', color: 'ff0000' }] }
		boardsFail = false
		boardCalls.length = 0
	})

	it('asks for a board first and shows no list until one is picked', async () => {
		const wrapper = mountBody({})
		await flushPromises()
		expect(wrapper.text()).toContain('Board')
		expect(wrapper.text()).not.toContain('Pick the list new cards go in')
		expect(boardCalls).toEqual([])
	})

	it('loads the lists and labels of the board the action points at', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58 })
		await flushPromises()
		expect(boardCalls).toEqual([13])
		expect(wrapper.text()).toContain('New')
		expect(wrapper.text()).toContain('Labels (optional)')
	})

	it('starts a new board with no list and no labels', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58, labels: [4] })
		await flushPromises()
		const select = wrapper.findAllComponents({ name: 'NcSelect' })[0]
		select.vm.$emit('update:model-value', { id: 14, title: 'Other', color: 'ff0000' })
		expect(wrapper.emitted('patch')?.[0]).toEqual([{ boardId: 14, stackId: 0, labels: undefined }])
	})

	it('writes the title as typed', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58 })
		await flushPromises()
		const title = wrapper.findAllComponents({ name: 'NcTextField' }).find((field) => field.props('label') === 'Card title')
		title?.vm.$emit('update:model-value', 'Lead: {f_x}')
		expect(wrapper.emitted('patch')?.[0]).toEqual([{ title: 'Lead: {f_x}' }])
	})

	it('keeps the description out of the action while it is empty', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58 })
		await flushPromises()
		const area = wrapper.findComponent({ name: 'NcTextArea' })
		area.vm.$emit('update:model-value', '   ')
		area.vm.$emit('update:model-value', 'Needs: {all_fields}')
		expect(wrapper.emitted('patch')).toEqual([[{ description: undefined }], [{ description: 'Needs: {all_fields}' }]])
	})

	it('adds the response link to the description once, after what is there', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58, description: 'Needs: {all_fields}' })
		await flushPromises()
		const button = wrapper.findAllComponents({ name: 'NcButton' }).find((b) => b.text() === 'Add link to response')
		expect(button?.props('disabled')).toBe(false)
		await button?.trigger('click')
		expect(wrapper.emitted('patch')?.[0]).toEqual([{ description: 'Needs: {all_fields}\n\n{response_link}' }])
		const already = mountBody({ boardId: 13, stackId: 58, description: 'Open {response_link}' })
		await flushPromises()
		const again = already.findAllComponents({ name: 'NcButton' }).find((b) => b.text() === 'Add link to response')
		expect(again?.props('disabled')).toBe(true)
	})

	it('only offers a due date when the form has a date question', async () => {
		const withDate = mountBody({ boardId: 13, stackId: 58 })
		await flushPromises()
		expect(withDate.text()).toContain('Due date (optional)')
		const without = mountBody({ boardId: 13, stackId: 58 }, addField(emptyDefinition('T'), 'text', { kind: 'row', index: 0 }).definition)
		await flushPromises()
		expect(without.text()).not.toContain('Due date (optional)')
	})

	it('allows at most ten labels', async () => {
		const wrapper = mountBody({ boardId: 13, stackId: 58 })
		await flushPromises()
		const labels = wrapper.findAllComponents({ name: 'NcSelect' }).find((select) => select.props('multiple') === true)
		labels?.vm.$emit('update:model-value', Array.from({ length: 12 }, (_, i) => ({ id: i + 1 })))
		expect(wrapper.emitted('patch')?.[0]).toEqual([{ labels: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] }])
	})

	it('says so when the board can no longer take cards', async () => {
		const wrapper = mountBody({ boardId: 99, stackId: 58 })
		await flushPromises()
		expect(wrapper.text()).toContain('You cannot add cards to the board')
		expect(boardCalls).toEqual([])
	})

	it('says so when Deck is off or cannot be reached', async () => {
		boards = { available: false, boards: [] }
		const off = mountBody({})
		await flushPromises()
		expect(off.text()).toContain('The Deck app is not installed')

		boardsFail = true
		const down = mountBody({})
		await flushPromises()
		expect(down.text()).toContain('Could not load your Deck boards')
	})
})
